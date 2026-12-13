<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-signing-protocol.php';

/** Admission for the five directory REST callbacks, after WordPress REST authentication. */
final class Morawp_Signing_Runtime {
    const VERIFIED_NONCE_PREFIX = Morawp_Signing_Connection::NONCE_PREFIX . 'verified_';
    const NONCE_TTL = 601;
    const NONCE_BUDGET = 2048;
    const MAX_BODY_BYTES = 39321600; // 37.5 MiB, the Gateway MCP ingress limit.

    private static $no_store_routes = array();

    public static function no_store_response( $response, $server, $request ) {
        if ( isset( self::$no_store_routes[ strtolower( $request->get_route() ) ] ) ) {
            $response->header( 'Cache-Control', 'private, no-store' );
        }
        return $response;
    }

    public static function register_routes() {
        $owner_mode = Morawp_Connection_Mode::current();
        $routes = array(
            '/health' => array( 'GET', array( 'Morawp_REST_Controller', 'health' ) ),
            '/capabilities' => array( 'GET', array( 'Morawp_REST_Controller', 'capabilities' ) ),
            '/status' => array( 'GET', array( 'Morawp_REST_Controller', 'status' ) ),
            '/disconnect' => array( 'POST', array( $owner_mode, 'disconnect_signed_binding' ) ),
            '/mcp' => array( 'POST', array( 'Morawp_MCP_Runtime', 'handle_json_rpc' ) ),
        );
        foreach ( $routes as $path => $endpoint ) {
            register_rest_route( 'morawp/v1', $path, self::endpoint( '/morawp/v1' . $path, $endpoint[0], $endpoint[1] ) );
        }
    }

    private static function endpoint( $route, $method, $callback ) {
        if ( ! self::$no_store_routes ) {
            // Core has converted permission and callback errors to REST responses at this point.
            add_filter( 'rest_post_dispatch', array( __CLASS__, 'no_store_response' ), 10, 3 );
        }
        self::$no_store_routes[ strtolower( $route ) ] = true;

        $admissions = new SplObjectStorage();
        return array(
            'methods' => $method,
            'allow_batch' => array( 'v1' => false ),
            'permission_callback' => static function ( WP_REST_Request $request ) use ( $route, $method, $admissions ) {
                // Core checks permissions again for Allow after dispatch.
                if ( isset( $admissions[ $request ] ) ) {
                    return true;
                }
                $settings = self::verify( $request, $route, $method );
                if ( is_wp_error( $settings ) ) {
                    return $settings;
                }
                $admissions[ $request ] = array(
                    'body' => $request->get_body(),
                    'blog' => get_current_blog_id(),
                    'settings' => $settings,
                    'dispatched' => false,
                );
                return true;
            },
            'callback' => static function ( WP_REST_Request $request ) use ( $route, $method, $callback, $admissions ) {
                $ticket = isset( $admissions[ $request ] ) ? $admissions[ $request ] : null;
                if ( null === $ticket || $ticket['dispatched'] || $ticket['body'] !== $request->get_body()
                    || $ticket['blog'] !== get_current_blog_id() || $route !== $request->get_route() || $method !== $request->get_method() ) {
                    return self::invalid_signature();
                }
                $admissions[ $request ] = array( 'dispatched' => true );
                $key_id = $ticket['settings']['signing_request_key_id'];
                $current = self::binding( $route, $key_id );
                if ( is_wp_error( $current ) ) {
                    return $current;
                }
                if ( Morawp_Signing_Protocol::generation( $current ) !== Morawp_Signing_Protocol::generation( $ticket['settings'] ) ) {
                    return self::binding_unavailable();
                }
                if ( get_transient( Morawp_Signing_Connection::DIAGNOSTIC_TRANSIENT ) ) {
                    delete_transient( Morawp_Signing_Connection::DIAGNOSTIC_TRANSIENT );
                }
                return self::as_owner( $request, $callback, $current );
            },
        );
    }

    private static function as_owner( $request, $callback, $settings ) {
        $previous_user = get_current_user_id();
        $previous_stack = is_multisite() ? ( $GLOBALS['_wp_switched_stack'] ?? array() ) : array();
        $previous_blog = get_current_blog_id();
        try {
            $owner = Morawp_Signing_Protocol::owner( $settings['signing_user_id'] ?? null );
            if ( ! $owner ) {
                return Morawp_Signing_Protocol::ineligible_owner();
            }
            // Core can cache parsed parameters before permissions run. Decode
            // from the verified bytes at dispatch, independent of that cache.
            $request->set_body( $request->get_body() );
            wp_set_current_user( $owner->ID );
            if ( ! current_user_can( 'manage_options' ) ) {
                return Morawp_Signing_Protocol::ineligible_owner();
            }
            if ( $previous_blog !== get_current_blog_id() ) {
                return self::invalid_signature();
            }
            require_once __DIR__ . '/class-runtime-fatal.php';
            Morawp_Runtime_Fatal::init();
            return $callback( $request, $settings );
        } finally {
            try {
                if ( is_multisite() ) {
                    self::restore_blog_context( $previous_blog, $previous_stack );
                }
            } finally {
                wp_set_current_user( $previous_user );
            }
        }
    }

    private static function restore_blog_context( $blog, $stack ) {
        $current = $GLOBALS['_wp_switched_stack'] ?? array();
        $shared = 0;
        while ( isset( $stack[ $shared ], $current[ $shared ] ) && $stack[ $shared ] === $current[ $shared ] ) {
            ++$shared;
        }
        if ( $shared && count( $stack ) === $shared && count( $current ) === $shared && $blog !== get_current_blog_id() ) {
            --$shared;
        }
        for ( $remaining = count( $current ); $remaining > $shared; --$remaining ) {
            restore_current_blog();
        }
        if ( count( $stack ) > $shared ) {
            foreach ( array_merge( array_slice( $stack, $shared + 1 ), array( $blog ) ) as $target ) {
                switch_to_blog( $target );
            }
        }
        if ( $blog !== get_current_blog_id() ) {
            switch_to_blog( $blog );
        }
        if ( ( $GLOBALS['_wp_switched_stack'] ?? array() ) !== $stack ) {
            // A callback can unwind an inherited switch and leave a different stack on the same blog.
            $GLOBALS['_wp_switched_stack'] = $stack;
            $GLOBALS['switched'] = ! empty( $stack );
        }
    }

    private static function verify( $request, $route, $method ) {
        if ( ! is_ssl() ) {
            return Morawp_Signing_Protocol::https_not_detected();
        }
        $site = $request->get_header( 'x-morawp-site-id' );
        $key = $request->get_header( 'x-morawp-key-id' );
        $nonce = $request->get_header( 'x-morawp-nonce' );
        $created = $request->get_header( 'x-morawp-timestamp' );
        $digest = $request->get_header( 'x-morawp-content-sha256' );
        $signature_header = $request->get_header( 'x-morawp-signature' );
        // Inherited Gateway bindings can still send the legacy HMAC envelope.
        if ( is_string( $signature_header ) && preg_match( '/\A[a-f0-9]{64}\z/', $signature_header ) ) {
            $known = self::binding( $route, $key );
            return is_wp_error( $known ) && 'morawp_runtime_reconnect_required' === $known->get_error_code()
                ? $known : self::invalid_signature();
        }
        $signature = Morawp_Signing_Protocol::decode( $signature_header, 64 );
        if ( ! Morawp_Signing_Protocol::uuid( $site ) || ! Morawp_Signing_Protocol::uuid_v4( $key )
            || ! Morawp_Signing_Protocol::uuid_v4( $nonce ) || false === $signature
            || ! is_string( $created ) || ! preg_match( '/\A[1-9][0-9]{0,10}\z/', $created )
            || ! is_string( $digest ) || ! preg_match( '/\A[0-9a-f]{64}\z/', $digest ) ) {
            return self::invalid_signature();
        }
        if ( abs( time() - (float) $created ) > Morawp_Signing_Protocol::CLOCK_WINDOW ) {
            return self::clock_skew();
        }
        $known = self::binding( $route, $key );
        if ( is_wp_error( $known ) ) {
            return $known;
        }
        if ( $site !== ( $known['site_id'] ?? null ) ) {
            return self::invalid_signature();
        }
        $public = Morawp_Signing_Protocol::decode( $known['signing_request_public_key'] ?? null, 32 );
        $owner = $known['signing_user_id'] ?? null;
        $base = $known['signing_rest_base'] ?? null;
        $prefix = $known['signing_rest_prefix'] ?? rest_get_url_prefix();
        if ( false === $public || ! is_int( $owner ) || $owner < 1 || ! is_string( $base ) || ! is_string( $prefix ) ) {
            return self::binding_unavailable();
        }
        $body = $request->get_body();
        $key_id = $key;
        $fields = compact( 'method', 'route', 'digest', 'created', 'nonce', 'site', 'key_id', 'owner', 'base' );
        $pinned_transport = self::matches_transport( $request, $route, $method, $base, $prefix );
        $observed = empty( $known['signing_address_proposal'] ) ? null : Morawp_Signing_Protocol::observed_address();
        $proposed_transport = self::proposal_matches( $known, $observed )
            && self::matches_transport( $request, $route, $method, $observed['restBase'], $observed['restPrefix'] );
        if ( ! $pinned_transport && ! $proposed_transport ) {
            return new WP_Error( 'morawp_signing_transport_refused', __( 'Mora AI refused the signed request route, method or transport.', 'mora-ai' ), array( 'status' => 403 ) );
        }

        if ( ! hash_equals( $digest, hash( 'sha256', $body ) ) ) {
            return self::invalid_signature();
        }

        $promote = null;
        $verified = $pinned_transport ? self::verify_pinned( $fields, $known, $prefix, $signature, $public ) : false;
        if ( false === $verified && $proposed_transport ) {
            $fields['base'] = $observed['restBase'];
            $verified = self::verify_address( $fields, hash( 'sha256', $observed['siteUrl'] ), $observed['restPrefix'], $signature, $public );
            if ( true === $verified ) {
                $promote = $observed;
            }
        }
        if ( true !== $verified ) {
            return is_wp_error( $verified ) ? $verified : self::invalid_signature();
        }

        $claimed = self::claim_verified_request( $route, $site, $key, $nonce, $created, $known, $body, $promote );
        if ( is_wp_error( $claimed ) ) {
            // Only authenticated requests can record a local database warning.
            if ( 'morawp_runtime_nonce_unavailable' === $claimed->get_error_code()
                && ! get_transient( Morawp_Signing_Connection::DIAGNOSTIC_TRANSIENT ) ) {
                set_transient( Morawp_Signing_Connection::DIAGNOSTIC_TRANSIENT, array( 'key' => $key, 'code' => $claimed->get_error_code() ), 300 );
            }
            return $claimed;
        }
        if ( $promote && class_exists( 'Morawp_Background_Sync' ) ) {
            Morawp_Background_Sync::schedule_connection_sync();
        }
        return $claimed;
    }

    private static function verify_pinned( $fields, $settings, $prefix, $signature, $public ) {
        if ( empty( $settings['signing_address_v2'] ) ) {
            $legacy = $fields + array( 'domain' => Morawp_Signing_Protocol::REQUEST_DOMAIN );
            $verified = Morawp_Signing_Protocol::verify( $signature, Morawp_Signing_Protocol::message( $legacy ), $public );
            if ( false !== $verified ) {
                return $verified;
            }
        }
        // Routing can change and revert before the first inbound request arrives.
        return self::verify_address( $fields, $settings['signing_site_audience'] ?? '', $prefix, $signature, $public );
    }

    private static function verify_address( $fields, $site_audience, $prefix, $signature, $public ) {
        if ( ! is_string( $site_audience ) || ! preg_match( '/\A[0-9a-f]{64}\z/', $site_audience ) ) {
            return false;
        }
        $fields += array(
            'domain' => Morawp_Signing_Protocol::ADDRESS_REQUEST_DOMAIN,
            'site_audience' => $site_audience,
            'rest_prefix' => $prefix,
        );
        return Morawp_Signing_Protocol::verify( $signature, Morawp_Signing_Protocol::message( $fields ), $public );
    }

    private static function proposal_matches( $settings, $address ) {
        return $address && ( $settings['signing_address_proposal'] ?? null ) === Morawp_Signing_Protocol::address_proposal( $settings, $address );
    }

    private static function claim_verified_request( $route, $site, $key, $nonce, $created, $known, $body, $promote ) {
        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            if ( 'morawp_lock_busy' === $lock->get_error_code() ) {
                return self::state_busy();
            }
            if ( 'morawp_lock_token_failed' === $lock->get_error_code() ) {
                return new WP_Error( 'morawp_runtime_lock_unavailable', $lock->get_error_message(), array( 'status' => 503 ) );
            }
            return self::nonce_storage_error();
        }
        try {
            $settings = self::binding( $route, $key );
            if ( is_wp_error( $settings ) ) {
                return $settings;
            }
            if ( Morawp_Signing_Protocol::generation( $settings ) !== Morawp_Signing_Protocol::generation( $known ) ) {
                if ( ! $promote || ! Morawp_Signing_Protocol::same_binding( $known, $settings )
                    || empty( $settings['signing_address_v2'] ) || ! Morawp_Signing_Protocol::address_is_pinned( $settings, $promote ) ) {
                    return self::binding_unavailable();
                }
                // Another verified request already promoted this exact address.
                $promote = null;
            }
            if ( $promote && ! self::proposal_matches( $settings, $promote ) ) {
                return self::binding_unavailable();
            }
            if ( abs( time() - (float) $created ) > Morawp_Signing_Protocol::CLOCK_WINDOW ) {
                return self::clock_skew();
            }
            $scope = hash( 'sha256', $site . ':' . $key ) . '_';
            $claim = self::claim_signing_nonce( $scope, $nonce, $lock );
            if ( is_wp_error( $claim ) ) {
                return $claim;
            }
            if ( ! $promote && ( $settings['signing_rest_audience'] ?? null ) !== hash( 'sha256', $settings['signing_rest_base'] ) ) {
                return Morawp_Signing_Protocol::address_mismatch();
            }
            if ( is_wp_error( Morawp_Signing_Protocol::lifecycle_key( $settings ) ) ) {
                return self::binding_unavailable();
            }
            if ( '' !== $body && '{' !== substr( ltrim( $body, " \t\r\n" ), 0, 1 ) ) {
                return new WP_Error( 'morawp_signing_body_refused', __( 'Mora AI requires a single JSON request object.', 'mora-ai' ), array( 'status' => 400 ) );
            }
            if ( ! Morawp_Signing_Protocol::owner( $settings['signing_user_id'] ) ) {
                return Morawp_Signing_Protocol::ineligible_owner();
            }
            return $promote ? self::promote_address( $settings, $promote, $lock ) : $settings;
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    private static function promote_address( $settings, $address, $lock ) {
        $snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
        if ( is_wp_error( $snapshot ) ) {
            return self::nonce_storage_error();
        }
        $current = $snapshot['value'];
        // Recovery settings may authorize an old request during handoff, but
        // only the current active binding can promote an address.
        if ( 'active' !== ( $current['remote_credential_state'] ?? null )
            || Morawp_Signing_Protocol::generation( $current ) !== Morawp_Signing_Protocol::generation( $settings )
            || ! self::proposal_matches( $current, $address )
            || $address !== Morawp_Signing_Protocol::observed_address() ) {
            return self::binding_unavailable();
        }

        $current['signing_rest_base'] = $address['restBase'];
        $current['signing_rest_prefix'] = $address['restPrefix'];
        $current['signing_rest_audience'] = hash( 'sha256', $address['restBase'] );
        $current['signing_site_audience'] = hash( 'sha256', $address['siteUrl'] );
        $current['signing_address_v2'] = true;
        unset( $current['signing_address_proposal'] );
        $stored = Morawp_Persistence::update_option_owned( $snapshot, $current, Morawp_Connection_State::STATE_LOCK, $lock );
        return true === $stored ? $current : self::state_busy();
    }

    private static function binding( $route, $key ) {
        // Admission reads the binding without touching shared storage or
        // opening any inherited direct runtime secret.
        $settings = Morawp_Persistence::read_stored_option( 'morawp_settings', array() );
        if ( is_wp_error( $settings ) ) {
            return self::nonce_storage_error();
        }
        if ( ! Morawp_Signing_Connection::is_binding( $settings ) ) {
            return ! empty( $settings['connected'] )
                ? new WP_Error( 'morawp_runtime_reconnect_required', __( 'Reconnect this website in Mora AI to replace its legacy connection with a signing connection.', 'mora-ai' ), array( 'status' => 403 ) )
                : Morawp_Signing_Protocol::missing_key();
        }

        if ( 'staged' === ( $settings['remote_credential_state'] ?? null ) ) {
            if ( $key === ( $settings['signing_request_key_id'] ?? null ) ) {
                return new WP_Error( 'morawp_signing_binding_pending', __( 'Mora AI is still confirming this signing connection. Try again shortly.', 'mora-ai' ), array(
                    'status' => 409, 'may_have_executed' => false, 'outcome_known' => true, 'retry_safe' => true,
                ) );
            }
            $recovery = Morawp_Persistence::read_stored_option( Morawp_Connection_Service::RECOVERY_OPTION, array() );
            if ( is_wp_error( $recovery ) ) {
                return self::nonce_storage_error();
            }
            if ( ( $recovery['connection_request_id'] ?? null ) !== ( $settings['connection_request_id'] ?? null ) ) {
                return self::binding_unavailable();
            }
            $settings = $recovery['previous_settings'] ?? array();
            // Only the current confirmed binding can authorize a permanent disconnect.
            if ( $key === ( $settings['signing_request_key_id'] ?? null ) && '/morawp/v1/disconnect' === $route ) {
                return self::binding_unavailable();
            }
        }

        if ( ! Morawp_Signing_Connection::is_binding( $settings ) || $key !== ( $settings['signing_request_key_id'] ?? null ) ) {
            return Morawp_Signing_Protocol::missing_key();
        }
        // Mora AI has no admin-access sessions to revoke.
        if ( empty( $settings['connected'] ) || 'revoked' === ( $settings['remote_status'] ?? null )
            || ! empty( $settings['identity_replacement_pending'] )
            || 'active' !== ( $settings['remote_credential_state'] ?? null ) ) {
            return self::binding_unavailable();
        }
        return $settings;
    }

    private static function binding_unavailable() {
        return new WP_Error( 'morawp_signing_binding_unavailable', __( 'The Mora AI signing connection cannot accept this request while its state is changing.', 'mora-ai' ), array( 'status' => 409 ) );
    }

    private static function matches_transport( $request, $route, $method, $base, $rest_prefix ) {
        if ( '' === $base || $route !== $request->get_route() || $method !== $request->get_method()
            || $method !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) )
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Reject form submissions before signature verification.
            || ! empty( $_POST ) || ! empty( $_COOKIE ) ) {
            return false;
        }
        foreach ( array( 'HTTP_X_HTTP_METHOD_OVERRIDE', 'HTTP_X_METHOD_OVERRIDE', 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'PHP_AUTH_USER', 'HTTP_X_MORAWP_AUTHORIZATION', 'HTTP_COOKIE' ) as $variable ) {
            // Any other credential or method override, even "0", refuses the signed request; Apache's empty placeholders do not.
            if ( isset( $_SERVER[ $variable ] ) && '' !== $_SERVER[ $variable ] ) {
                return false;
            }
        }
        foreach ( array( 'authorization', 'x-morawp-authorization', 'cookie', 'x-http-method-override', 'x-method-override' ) as $header ) {
            if ( self::value_is_present( $request->get_header( $header ) ) ) {
                return false;
            }
        }
        $host = sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ) );
        $authority_parts = explode( ':', $host, 2 );
        $authority = Morawp_Signing_Protocol::ascii_host( $authority_parts[0] );
        if ( isset( $authority_parts[1] ) && '443' !== $authority_parts[1] ) {
            $authority .= ':' . $authority_parts[1];
        }
        $base_parts = wp_parse_url( $base );
        if ( ! isset( $base_parts['host'], $base_parts['path'] ) ) {
            return false;
        }
        $approved_authority = $base_parts['host'] . ( isset( $base_parts['port'] ) ? ':' . $base_parts['port'] : '' );
        if ( $authority !== $approved_authority ) {
            return false;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare the exact bytes against the sanitized URI before routing.
        $uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
        if ( strlen( $uri ) > 8192 || '/' !== substr( $uri, 0, 1 ) || $uri !== sanitize_url( $uri ) ) {
            return false;
        }
        $body = $request->get_body();
        if ( ( 'GET' === $method && '' !== $body ) || strlen( $body ) > ( '/morawp/v1/mcp' === $route ? self::MAX_BODY_BYTES : 1048576 )
            || ( '' !== $body && ! $request->is_json_content_type() ) || ( '/morawp/v1/mcp' === $route && '' === $body ) ) {
            return false;
        }

        $path = $base_parts['path'];
        $query = $request->get_query_params();
        if ( array() === $query ) {
            return $uri === $path . $rest_prefix . $route || $uri === $path . 'index.php/' . $rest_prefix . $route;
        }

        if ( array( 'rest_route' => $route ) !== $query ) {
            return false;
        }
        $target = explode( '?', $uri, 2 );
        return in_array( $target[0], array( $path, $path . 'index.php' ), true ) && isset( $target[1] )
            && 1 === preg_match( '~\Arest_route=(?:/|%2[Ff]|[a-z0-9-])+\z~', $target[1] )
            && 'rest_route=' . $route === rawurldecode( $target[1] );
    }

    private static function value_is_present( $value ) {
        return null !== $value && ( ! is_string( $value ) || '' !== trim( $value ) );
    }

    private static function claim_signing_nonce( $scope, $nonce, $lock ) {
        $prefix = self::VERIFIED_NONCE_PREFIX . $scope;
        $name = $prefix . $nonce;
        $verified = Morawp_Persistence::read_option_snapshot( $name );
        // Preserve live replay protection for verified requests from the shared ledger.
        $legacy = Morawp_Persistence::read_option_snapshot( Morawp_Signing_Connection::NONCE_PREFIX . $scope . $nonce );
        if ( is_wp_error( $verified ) || is_wp_error( $legacy ) ) {
            return self::nonce_storage_error();
        }
        $now = time();
        $cutoff = $now - self::NONCE_TTL;
        if ( ( $verified['exists'] && (int) $verified['value'] >= $cutoff )
            || ( $legacy['exists'] && (int) $legacy['value'] >= $cutoff ) ) {
            return new WP_Error( 'morawp_runtime_replay', __( 'MoraWP runtime signature was already used.', 'mora-ai' ), array( 'status' => 403 ) );
        }

        $pruned = self::prune_expired_nonces( $cutoff );
        if ( is_wp_error( $pruned ) ) {
            return $pruned;
        }
        if ( $verified['exists'] ) {
            $verified = Morawp_Persistence::read_option_snapshot( $name );
            if ( is_wp_error( $verified ) ) {
                return self::nonce_storage_error();
            }
        }
        $stored = Morawp_Persistence::insert_option_owned( $verified, $now, Morawp_Connection_State::STATE_LOCK, $lock );
        if ( is_wp_error( $stored ) ) {
            return 'morawp_concurrent_write' === $stored->get_error_code() ? self::state_busy() : self::nonce_storage_error();
        }

        // Budget refusals also keep their replay record until expiry.
        $count = self::count_nonces( $prefix );
        if ( is_wp_error( $count ) ) {
            return $count;
        }
        if ( $count > self::NONCE_BUDGET ) {
            return new WP_Error( 'morawp_signing_nonce_budget', __( 'Mora AI received too many verified signing requests. Wait for the signing window to expire.', 'mora-ai' ), array( 'status' => 429 ) );
        }
        return true;
    }

    private static function count_nonces( $prefix ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The indexed option prefix scopes the budget to one binding.
        $count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
        return is_numeric( $count ) && empty( $wpdb->last_error ) ? (int) $count : self::nonce_storage_error();
    }

    private static function prune_expired_nonces( $cutoff ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Expired claims can be forgotten after both ends of the timestamp window.
        $expired = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d", $wpdb->esc_like( Morawp_Signing_Connection::NONCE_PREFIX ) . '%', $cutoff ) );
        if ( ! is_array( $expired ) || ! empty( $wpdb->last_error ) ) {
            return self::nonce_storage_error();
        }
        return self::delete_nonce_rows( $expired );
    }

    private static function delete_nonce_rows( $names ) {
        foreach ( $names as $name ) {
            if ( ! delete_option( $name ) && false !== get_option( $name ) ) {
                return self::nonce_storage_error();
            }
        }
        return true;
    }

    private static function state_busy() {
        return new WP_Error( 'morawp_runtime_busy', __( 'Mora AI could not record this request while the connection state was changing. Try again shortly.', 'mora-ai' ), array( 'status' => 503 ) );
    }

    private static function nonce_storage_error() {
        return new WP_Error( 'morawp_runtime_nonce_unavailable', __( 'WordPress could not record this Mora AI request. Check the site database, then try again.', 'mora-ai' ), array( 'status' => 503 ) );
    }

    private static function clock_skew() {
        return new WP_Error( 'morawp_signing_clock_skew', __( 'The Mora AI request timestamp is outside the five-minute window. Check the server clock.', 'mora-ai' ), array( 'status' => 403 ) );
    }

    private static function invalid_signature() {
        return new WP_Error( 'morawp_signing_signature_invalid', __( 'The Mora AI request signature is invalid.', 'mora-ai' ), array( 'status' => 403 ) );
    }
}
