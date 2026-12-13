<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-runtime-route.php';
require_once __DIR__ . '/class-signing-connection.php';

final class Morawp_Signing_Protocol {
    const KEY_PURPOSE = 'wordpress-signing-lifecycle';
    const REQUEST_DOMAIN = 'morawp-plugin-request-v1';
    const ADDRESS_REQUEST_DOMAIN = 'morawp-plugin-request-v2';
    const LIFECYCLE_DOMAIN = 'morawp-gateway-lifecycle-v1';
    const CLOCK_WINDOW = 300;

    public static function uuid( $value ) {
        return is_string( $value ) && 1 === preg_match( '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $value );
    }

    public static function uuid_v4( $value ) {
        return self::uuid( $value ) && '4' === $value[14];
    }

    public static function message( $fields ) {
        $lines = array(
            $fields['domain'], $fields['method'], $fields['route'], $fields['digest'], $fields['created'],
            $fields['nonce'], $fields['site'], $fields['key_id'], $fields['base'], $fields['owner'],
        );
        if ( self::ADDRESS_REQUEST_DOMAIN === $fields['domain'] ) {
            $lines[] = $fields['site_audience'];
            $lines[] = $fields['rest_prefix'];
        }
        return implode( "\n", $lines );
    }

    public static function encode( $bytes ) {
        return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
    }

    public static function decode( $value, $bytes ) {
        if ( ! is_string( $value ) || (int) ceil( $bytes * 4 / 3 ) !== strlen( $value )
            || 1 !== preg_match( '/\A[A-Za-z0-9_-]+\z/', $value ) ) {
            return false;
        }
        $decoded = base64_decode( strtr( $value, '-_', '+/' ), true );
        return is_string( $decoded ) && strlen( $decoded ) === $bytes && self::encode( $decoded ) === $value ? $decoded : false;
    }

    private static function backend() {
        static $backend;
        if ( null !== $backend ) {
            return $backend;
        }

        $operations = array( 'crypto_sign_seed_keypair', 'crypto_sign_publickey', 'crypto_sign_secretkey', 'crypto_sign_detached', 'crypto_sign_verify_detached' );
        $native = array_map( static function ( $operation ) { return 'sodium_' . $operation; }, $operations );
        if ( extension_loaded( 'sodium' ) && count( $native ) === count( array_filter( $native, 'function_exists' ) ) ) {
            return $backend = 'sodium_';
        }

        // Cache even a failed selection. An operation that throws never retries on another backend.
        $backend = false;
        if ( ! class_exists( 'ParagonIE_Sodium_Compat', false ) && defined( 'WPINC' ) ) {
            $autoload = ABSPATH . WPINC . '/sodium_compat/autoload.php';
            if ( is_readable( $autoload ) ) {
                try {
                    require_once $autoload;
                } catch ( Throwable $error ) {
                    return $backend;
                }
            }
        }
        foreach ( $operations as $operation ) {
            if ( ! is_callable( array( 'ParagonIE_Sodium_Compat', $operation ) ) ) {
                return $backend;
            }
        }
        return $backend = 'ParagonIE_Sodium_Compat::';
    }

    public static function crypto_ready() {
        return self::backend() ? true : self::crypto_error();
    }

    public static function crypto_error() {
        return new WP_Error( 'morawp_signing_crypto_unavailable', __( 'Mora AI could not use Ed25519 signing on this server. Check PHP Sodium or the bundled WordPress Sodium library.', 'mora-ai' ), array( 'status' => 503 ) );
    }

    public static function missing_key() {
        return new WP_Error( 'morawp_signing_key_missing', __( 'Mora AI could not open the keys for this connection. Reconnect this website.', 'mora-ai' ), array( 'status' => 403 ) );
    }

    public static function ineligible_owner() {
        return new WP_Error( 'morawp_signing_owner_ineligible', __( 'The WordPress account that connected Mora AI no longer has administrator access. Reconnect with an administrator account.', 'mora-ai' ), array( 'status' => 403 ) );
    }

    public static function address_mismatch() {
        return new WP_Error( 'morawp_signing_address_mismatch', __( 'The WordPress address differs from the address saved for Mora AI. Review website moves in the MoraWP Dashboard.', 'mora-ai' ), array( 'status' => 403 ) );
    }

    public static function address_change_pending() {
        return new WP_Error( 'morawp_signing_address_change_pending', __( 'The WordPress address changed. MoraWP will sync the new address. For a Site URL change, choose Moved in the MoraWP Dashboard.', 'mora-ai' ), array( 'status' => 409 ) );
    }

    public static function is_address_health_error( $health ) {
        return is_wp_error( $health ) && in_array( $health->get_error_code(), array(
            'morawp_signing_address_change_pending', 'morawp_signing_address_mismatch',
        ), true );
    }

    public static function owner( $id ) {
        $user = is_int( $id ) && $id > 0 ? get_user_by( 'id', $id ) : false;
        return $user && user_can( $user, 'manage_options' ) ? $user : false;
    }

    /** Canonical origin and port from locally configured URLs. */
    private static function origin( $parts ) {
        if ( 'https' !== ( $parts['scheme'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
            return '';
        }
        require_once __DIR__ . '/class-site-identity-url.php';
        $host = Morawp_Site_Identity_Url::ascii_domain( rawurldecode( $parts['host'] ?? '' ) );
        if ( null === $host || strlen( $host ) > 253 || filter_var( $host, FILTER_VALIDATE_IP ) || ! preg_match( '/\A[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z/', $host ) ) {
            return '';
        }
        $port = $parts['port'] ?? 443;
        return 'https://' . $host . ( 443 === $port ? '' : ':' . $port );
    }

    public static function ascii_host( $host ) {
        if ( preg_match( '/[^\x00-\x7f]/', $host ) ) {
            try {
                if ( class_exists( 'WpOrg\Requests\IdnaEncoder' ) ) {
                    $host = WpOrg\Requests\IdnaEncoder::encode( $host );
                } elseif ( class_exists( 'Requests_IDNAEncoder' ) ) {
                    $host = Requests_IDNAEncoder::encode( $host );
                } else {
                    return '';
                }
            } catch ( Exception $error ) {
                return '';
            }
        }
        return strtolower( $host );
    }

    public static function https_not_detected() {
        return new WP_Error( 'morawp_signing_https_not_detected', __( 'WordPress does not detect HTTPS. If a reverse proxy terminates TLS, configure the proxy to set HTTPS for PHP or configure trusted proxy HTTPS detection in wp-config.php.', 'mora-ai' ), array( 'status' => 403 ) );
    }

    public static function check_local_transport() {
        return is_ssl() ? self::check_rest_address() : self::https_not_detected();
    }

    public static function check_connection_start_transport() {
        if ( ! ( defined( 'WP_CLI' ) && WP_CLI )
            && ( isset( $_SERVER['REQUEST_METHOD'] ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) ) {
            return self::check_local_transport();
        }

        // Core's site_url() defaults to the request scheme, even in WP-CLI.
        if ( 'https' !== wp_parse_url( home_url(), PHP_URL_SCHEME )
            || 'https' !== wp_parse_url( get_option( 'siteurl' ), PHP_URL_SCHEME ) ) {
            return self::https_not_detected();
        }
        return self::check_rest_address();
    }

    private static function check_rest_address() {
        $base = self::rest_base();
        return '' !== $base ? $base : self::address_mismatch();
    }

    /** The signed transport uses the canonical callback without a language selector. */
    public static function callback_url() {
        $parts = explode( '?', Morawp_Runtime_Route::callback_url(), 2 );
        if ( ! isset( $parts[1] ) ) {
            return $parts[0];
        }
        // Keep REST route selectors byte-for-byte so duplicate or invalid
        // selectors are still rejected by the signing address check.
        $query = array_filter( explode( '&', $parts[1] ), static function ( $parameter ) {
            return 0 !== strpos( $parameter, 'lang=' );
        } );
        return $parts[0] . ( $query ? '?' . implode( '&', $query ) : '' );
    }

    /** Match the configured callback URL in pretty and query permalink forms. */
    public static function rest_base() {
        $prefix = rest_get_url_prefix();
        if ( ! is_string( $prefix ) || 1 !== preg_match( '/\A[A-Za-z0-9._-]{1,64}\z/', $prefix ) ) {
            return '';
        }
        $route = '/morawp/v1/connection/callback';
        $callback = str_replace( array( "\t", "\r", "\n" ), '', self::callback_url() );
        $parts = wp_parse_url( $callback );
        $origin = self::origin( $parts );
        $path = $parts['path'] ?? '/';
        if ( isset( $parts['query'] ) ) {
            if ( 'rest_route=' . $route !== rawurldecode( $parts['query'] ) ) {
                return '';
            }
            if ( '/index.php' === substr( $path, -10 ) ) {
                $path = substr( $path, 0, -9 );
            }
        } else {
            $suffix = $prefix . $route;
            if ( substr( $path, -strlen( $suffix ) - 1 ) !== '/' . $suffix ) {
                return '';
            }
            $path = substr( $path, 0, -strlen( $suffix ) );
            if ( '/index.php/' === substr( $path, -11 ) ) {
                $path = substr( $path, 0, -10 );
            }
        }
        if ( '' === $origin || '' === $path || '/' !== $path[0] || '/' !== substr( $path, -1 )
            || preg_match( '~[\\\\]|(?:^|/)(?:\.|%2e){1,2}(?:/|$)~i', $path ) ) {
            return '';
        }
        $path = Morawp_Site_Identity_Url::encode_path( $path );
        return strlen( $path ) <= 2048 ? $origin . $path : '';
    }

    public static function keypair( $seed ) {
        $backend = self::backend();
        if ( $backend && is_string( $seed ) && 32 === strlen( $seed ) ) {
            try {
                $make = $backend . 'crypto_sign_seed_keypair';
                $public = $backend . 'crypto_sign_publickey';
                $private = $backend . 'crypto_sign_secretkey';
                $pair = $make( $seed );
                $keys = array( 'public' => $public( $pair ), 'private' => $private( $pair ) );
                if ( is_string( $keys['public'] ) && 32 === strlen( $keys['public'] ) && is_string( $keys['private'] ) && 64 === strlen( $keys['private'] ) ) {
                    return $keys;
                }
            } catch ( Throwable $error ) {
                // Fail closed with the selected backend.
            }
        }
        return self::crypto_error();
    }

    public static function sign( $message, $private ) {
        $backend = self::backend();
        if ( $backend && is_string( $private ) && 64 === strlen( $private ) ) {
            try {
                $sign = $backend . 'crypto_sign_detached';
                $signature = $sign( $message, $private );
                if ( is_string( $signature ) && 64 === strlen( $signature ) ) {
                    return $signature;
                }
            } catch ( Throwable $error ) {
                // Fail closed with the selected backend.
            }
        }
        return self::crypto_error();
    }

    public static function verify( $signature, $message, $public ) {
        $backend = self::backend();
        if ( ! $backend ) {
            return self::crypto_error();
        }
        try {
            $verify = $backend . 'crypto_sign_verify_detached';
            return true === $verify( $signature, $message, $public );
        } catch ( Throwable $error ) {
            return false;
        }
    }

    public static function prepare_credential( $claim, $user_id, $rest_base, $rest_prefix, $saved = null, $site_audience = null ) {
        if ( Morawp_Signing_Connection::MODE !== ( $claim['credentialMode'] ?? null ) ) {
            return Morawp_Connection_Mode::mismatch();
        }
        $signing = $claim['signing'] ?? null;
        if ( '' === $rest_base || $rest_base !== ( $signing['restBase'] ?? null ) || $rest_prefix !== rest_get_url_prefix() ) {
            return self::address_mismatch();
        }
        if ( $user_id !== ( $signing['wordpressUserId'] ?? null ) || ! self::owner( $user_id ) ) {
            return self::ineligible_owner();
        }
        if ( ! self::uuid( $claim['siteId'] ?? null ) || ! self::uuid_v4( $signing['requestKeyId'] ?? null )
            || ! self::uuid_v4( $signing['lifecycleKeyId'] ?? null ) || $signing['requestKeyId'] === $signing['lifecycleKeyId']
            || false === self::decode( $signing['requestPublicKey'] ?? null, 32 ) ) {
            return self::missing_key();
        }

        $binding = array(
            'credential_mode' => Morawp_Signing_Connection::MODE,
            'signing_user_id' => $user_id,
            'signing_rest_base' => $rest_base,
            // Gateway's pretty route depends on the prefix, while its signature audience also serves query routes.
            'signing_rest_prefix' => $rest_prefix,
            // Preserve the audience across serialized database URL replacements.
            'signing_rest_audience' => hash( 'sha256', $rest_base ),
            'signing_request_key_id' => $signing['requestKeyId'],
            'signing_request_public_key' => $signing['requestPublicKey'],
            'signing_lifecycle_key_id' => $signing['lifecycleKeyId'],
        );
        if ( null !== $site_audience ) {
            $binding['signing_site_audience'] = $site_audience;
        }
        if ( null !== $saved ) {
            $saved_binding = $saved['binding'] ?? array();
            $private = self::lifecycle_key( $saved_binding );
            if ( ! is_array( $saved_binding ) || $binding !== array_intersect_key( $saved_binding, $binding )
                || is_wp_error( $private ) || self::encode( substr( $private, 32 ) ) !== ( $saved['public'] ?? null ) ) {
                return self::missing_key();
            }
            return $saved;
        }

        try {
            $keys = self::keypair( random_bytes( 32 ) );
        } catch ( Throwable $error ) {
            return self::crypto_error();
        }
        if ( is_wp_error( $keys ) ) {
            return $keys;
        }
        $sealed = Morawp_Secret_Box::seal( $keys['private'], self::KEY_PURPOSE );
        if ( is_wp_error( $sealed ) ) {
            return $sealed;
        }

        return array(
            'public' => self::encode( $keys['public'] ),
            'binding' => $binding + array( 'signing_lifecycle_private_key' => $sealed ),
        );
    }

    private static function normalize_site_url( $site_url = null ) {
        require_once __DIR__ . '/class-site-identity-url.php';
        return Morawp_Site_Identity_Url::normalize( $site_url ?? Morawp_Gateway_Client::reported_site_url() );
    }

    public static function site_audience( $site_url ) {
        $normalized = self::normalize_site_url( $site_url );
        return $normalized ? hash( 'sha256', $normalized ) : null;
    }

    public static function observed_address() {
        $site_url = self::normalize_site_url();
        $rest_base = self::rest_base();
        return $site_url && '' !== $rest_base ? array(
            'siteUrl' => $site_url,
            'restBase' => $rest_base,
            'restPrefix' => rest_get_url_prefix(),
        ) : null;
    }

    public static function generation( $settings ) {
        return array_intersect_key( $settings, array_flip( array(
            'site_id', 'connection_request_id', 'connection_epoch', 'signing_request_key_id',
            'signing_request_public_key', 'signing_user_id', 'signing_lifecycle_key_id',
            'signing_rest_base', 'signing_rest_audience', 'signing_rest_prefix', 'signing_site_audience', 'signing_address_v2',
        ) ) );
    }

    public static function address_proposal( $settings, $address ) {
        return $address + array( 'generation' => self::generation( $settings ) );
    }

    /** Active bindings take the state lock here. Call before locking to record local evidence for sync. */
    public static function record_sync_address( $settings ) {
        if ( 'active' !== ( $settings['remote_credential_state'] ?? null ) ) {
            return array();
        }
        $observed = self::observed_address();
        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            $snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
            if ( is_wp_error( $snapshot ) ) {
                return $snapshot;
            }
            $current = $snapshot['value'];
            if ( ! self::same_binding( $settings, $current ) || empty( $current['connected'] )
                || ! empty( $current['identity_replacement_pending'] )
                || 'active' !== ( $current['remote_credential_state'] ?? null ) ) {
                return Morawp_Persistence::concurrent_write_error();
            }
            $pin = $current;
            // Older bindings have no site URL hash. Fill it only on the already approved REST transport.
            if ( $observed && ! isset( $pin['signing_site_audience'] ) && self::rest_address_is_pinned( $pin, $observed ) ) {
                $pin['signing_site_audience'] = hash( 'sha256', $observed['siteUrl'] );
            }
            $proposal = $observed && ! self::address_is_pinned( $pin, $observed ) ? self::address_proposal( $pin, $observed ) : null;
            if ( $pin !== $current || $proposal !== ( $current['signing_address_proposal'] ?? null ) ) {
                $current = $pin;
                if ( null === $proposal ) {
                    unset( $current['signing_address_proposal'] );
                } else {
                    $current['signing_address_proposal'] = $proposal;
                }
                $stored = Morawp_Persistence::update_option_owned( $snapshot, $current, Morawp_Connection_State::STATE_LOCK, $lock );
                if ( true !== $stored ) {
                    return is_wp_error( $stored ) ? $stored : Morawp_Persistence::concurrent_write_error();
                }
            }
            return $observed ? array(
                'siteUrl' => $observed['siteUrl'],
                'signingRestAddress' => array(
                    'restBase' => $observed['restBase'],
                    'restPrefix' => $observed['restPrefix'],
                ),
            ) : array();
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    public static function same_binding( $left, $right ) {
        $keys = array_flip( array( 'site_id', 'connection_request_id', 'connection_epoch', 'signing_request_key_id',
            'signing_request_public_key', 'signing_user_id', 'signing_lifecycle_key_id' ) );
        return is_array( $right ) && array_intersect_key( $left, $keys ) === array_intersect_key( $right, $keys );
    }

    public static function address_is_pinned( $settings, $address ) {
        return self::rest_address_is_pinned( $settings, $address )
            && ( $settings['signing_site_audience'] ?? null ) === hash( 'sha256', $address['siteUrl'] );
    }

    private static function rest_address_is_pinned( $settings, $address ) {
        return ( $settings['signing_rest_audience'] ?? null ) === hash( 'sha256', $address['restBase'] )
            && ( $settings['signing_rest_base'] ?? null ) === $address['restBase']
            && ( $settings['signing_rest_prefix'] ?? null ) === $address['restPrefix'];
    }

    public static function binding_health( $settings ) {
        $crypto = self::crypto_ready();
        if ( is_wp_error( $crypto ) ) {
            return $crypto;
        }
        if ( ! Morawp_Signing_Connection::is_binding( $settings ) || ! self::uuid_v4( $settings['signing_request_key_id'] ?? null )
            || ! self::uuid_v4( $settings['signing_lifecycle_key_id'] ?? null )
            || false === self::decode( $settings['signing_request_public_key'] ?? null, 32 )
            || is_wp_error( self::lifecycle_key( $settings ) ) ) {
            return self::missing_key();
        }
        if ( ! self::owner( $settings['signing_user_id'] ?? null ) ) {
            return self::ineligible_owner();
        }
        $address = self::observed_address();
        if ( ! $address ) {
            return self::address_mismatch();
        }
        // Older settings can be missing an approved site URL or prefix.
        $pin = $settings + array(
            'signing_site_audience' => hash( 'sha256', $address['siteUrl'] ),
            'signing_rest_prefix' => $address['restPrefix'],
        );
        return self::address_is_pinned( $pin, $address ) ? true : self::address_change_pending();
    }

    public static function lifecycle_key( $settings ) {
        $key = Morawp_Secret_Box::open( $settings['signing_lifecycle_private_key'] ?? null, self::KEY_PURPOSE );
        return is_string( $key ) && 64 === strlen( $key ) ? $key : self::missing_key();
    }

    public static function lifecycle_headers( $url, $body, $settings ) {
        $parts = wp_parse_url( $url );
        $origin = self::origin( $parts );
        $route = $parts['path'] ?? '';
        $base = $origin . '/';
        if ( '' === $origin || isset( $parts['query'] ) || ! in_array( $route, array(
            '/api/public/wordpress/connection/sync',
            '/api/public/wordpress/connection/deactivate',
            '/api/public/wordpress/connection/disconnect',
            '/api/public/wordpress/admin-access/used',
        ), true ) ) {
            return new WP_Error( 'morawp_gateway_url_invalid', __( 'MoraWP Gateway URL is invalid.', 'mora-ai' ), array( 'status' => 403 ) );
        }

        $site = $settings['site_id'] ?? null;
        $key_id = $settings['signing_lifecycle_key_id'] ?? null;
        $owner = $settings['signing_user_id'] ?? null;
        if ( ! self::uuid( $site ) || ! self::uuid_v4( $key_id ) || ! is_int( $owner ) || $owner < 1 ) {
            return self::missing_key();
        }
        $key = self::lifecycle_key( $settings );
        if ( is_wp_error( $key ) ) {
            return $key;
        }
        $created = (string) time();
        $nonce = wp_generate_uuid4();
        $digest = hash( 'sha256', $body );
        $fields = compact( 'route', 'digest', 'created', 'nonce', 'site', 'key_id', 'base', 'owner' );
        $fields += array( 'domain' => self::LIFECYCLE_DOMAIN, 'method' => 'POST' );
        $signature = self::sign( self::message( $fields ), $key );
        if ( is_wp_error( $signature ) ) {
            return $signature;
        }
        return array(
            'Content-Type' => 'application/json',
            'X-MoraWP-Site-Id' => $site,
            'X-MoraWP-Timestamp' => $created,
            'X-MoraWP-Nonce' => $nonce,
            'X-MoraWP-Content-SHA256' => $digest,
            'X-MoraWP-Key-Id' => $key_id,
            'X-MoraWP-Signature' => self::encode( $signature ),
        );
    }
}
