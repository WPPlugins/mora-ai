<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-secure-random.php';
class Morawp_Gateway_Client {
    const REQUEST_TIMEOUT_SECONDS = 20;
    const SHORT_REQUEST_TIMEOUT_SECONDS = 5;
    /** Gateway's setup failure enum, mapped to the plugin's fixed error categories. */
    const SETUP_FAILURE_CODES = array(
        'requester_not_allowed' => 'account_refused',
        'workspace_unavailable' => 'account_refused',
        'feature_unavailable' => 'account_refused',
        'website_limit' => 'account_refused',
        'agent_revoked' => 'account_refused',
        'site_owned_elsewhere' => 'account_refused',
        'identity_decision_required' => 'unsupported',
        'connect_expired' => 'expired',
        'callback_uncertain' => 'delivery_uncertain',
        'callback_failed' => 'error',
    );
    const DEFAULT_GATEWAY_URL = 'https://api.morawp.com';
    /** Fixed public callback messages also sent by Gateway versions before callbackReason. */
    private const CALLBACK_REFUSALS = array(
        'callback_url_invalid' => 'Connection callback URL is invalid.',
        'callback_scheme_invalid' => 'Connection callback must use HTTP or HTTPS.',
        'callback_https_required' => 'An HTTPS WordPress site must use an HTTPS connection callback.',
        'callback_host_mismatch' => 'Connection callback must use the same host as the WordPress site.',
        'callback_route_invalid' => 'Connection callback must target the MoraWP Plugin callback route.',
        'callback_signing_base_invalid' => 'A WordPress signing connection requires a canonical HTTPS REST base.',
    );
    public static function post_json( $url, $payload, $timeout = self::REQUEST_TIMEOUT_SECONDS, $headers = array() ) {
        $body = wp_json_encode( $payload );
        if ( false === $body ) {
            return new WP_Error( 'morawp_json_encode_failed', __( 'MoraWP could not encode the Gateway request.', 'mora-ai' ) );
        }

        return self::post_json_body( $url, $body, array_merge( $headers, array( 'Content-Type' => 'application/json' ) ), $timeout );
    }

    private static function post_json_body( $url, $body, $headers, $timeout = self::REQUEST_TIMEOUT_SECONDS ) {
        return self::decode_response( self::request_json_body( $url, $body, $headers, $timeout ) );
    }

    private static function request_json_body( $url, $body, $headers, $timeout ) {
        if ( '' === self::sanitize_gateway_url( $url ) ) {
            return self::gateway_url_refused();
        }
        if ( is_array( $timeout ) && isset( $timeout['deadline_ns'] ) ) {
            $remaining_ns = $timeout['deadline_ns'] - hrtime( true );
            if ( $remaining_ns < 1000000000 ) {
                return new WP_Error( 'morawp_gateway_deadline', __( 'The Gateway request time limit was reached.', 'mora-ai' ) );
            }

            $timeout = min( self::SHORT_REQUEST_TIMEOUT_SECONDS, (int) floor( $remaining_ns / 1000000000 ) );
        }

        return wp_remote_post(
            $url,
            array(
                'headers' => $headers,
                'body' => $body,
                'timeout' => $timeout,
                // Gateway API endpoints are canonical and must not redirect.
                // Failing closed keeps connection tokens, credentials, and
                // runtime secrets from being replayed to another destination.
                'redirection' => 0,
            )
        );
    }

    public static function decline_setup( $token ) {
        $response = self::request_json_body(
            trailingslashit( self::get_gateway_url() ) . 'api/public/wordpress/setup/decline',
            wp_json_encode( array( 'setupToken' => $token ) ),
            array( 'Content-Type' => 'application/json' ),
            self::SHORT_REQUEST_TIMEOUT_SECONDS
        );
        $declined = self::decode_response( $response );
        if ( ! is_wp_error( $declined ) && ( 200 !== wp_remote_retrieve_response_code( $response ) || 'declined' !== ( $declined['status'] ?? null ) ) ) {
            return new WP_Error( 'morawp_setup_decline_unconfirmed', __( 'MoraWP did not confirm this decline.', 'mora-ai' ) );
        }
        return $declined;
    }

    public static function get_json( $url, $headers, $timeout = self::SHORT_REQUEST_TIMEOUT_SECONDS ) {
        if ( '' === self::sanitize_gateway_url( $url ) ) {
            return self::gateway_url_refused();
        }
        return self::decode_response(
            wp_remote_get(
                $url,
                array(
                    'headers' => $headers,
                    'timeout' => $timeout,
                    'redirection' => 0,
                )
            )
        );
    }

    private static function decode_response( $response ) {
        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $status = wp_remote_retrieve_response_code( $response );
        $body = wp_remote_retrieve_body( $response );
        $decoded_response = json_decode( $body, true );

        if ( $status < 200 || $status >= 300 ) {
            $message = __( 'The Gateway could not complete this request. Please try again or contact support.', 'mora-ai' );
            $error_code = is_string( $decoded_response['error']['code'] ?? null ) ? sanitize_key( $decoded_response['error']['code'] ) : '';
            $failure_code = $decoded_response['error']['details']['failureCode'] ?? '';
            $context = array(
                'status' => $status,
                'gateway_error_code' => $error_code,
                'failure_code' => is_string( $failure_code ) && isset( self::SETUP_FAILURE_CODES[ $failure_code ] ) ? $failure_code : '',
            );
            if ( 400 === (int) $status && 'invalid_connection_callback' === $error_code ) {
                $context += self::public_callback_refusal( $decoded_response['error'] );
            }
            return new WP_Error(
                'morawp_gateway_error',
                sprintf(
                    /* translators: 1: HTTP status code, 2: Gateway error message. */
                    __( 'MoraWP Gateway request failed (%1$d): %2$s', 'mora-ai' ),
                    $status,
                    $message
                ),
                $context
            );
        }

        if ( ! is_array( $decoded_response ) ) {
            return new WP_Error( 'morawp_invalid_response', __( 'MoraWP Gateway returned an invalid response.', 'mora-ai' ) );
        }

        return $decoded_response;
    }

    private static function public_callback_refusal( $error ) {
        $message = $error['message'] ?? null;
        if ( ! is_string( $message ) || strlen( $message ) > 300 ) {
            return array();
        }
        $reason = $error['details']['callbackReason'] ?? array_search( $message, self::CALLBACK_REFUSALS, true );
        $message = sanitize_text_field( $message );
        if ( ! is_string( $reason ) || ! isset( self::CALLBACK_REFUSALS[ $reason ] ) || '' === $message ) {
            return array();
        }
        return array( 'callback_reason' => $reason );
    }

    protected static function post_runtime_json( $url, $payload, $settings, $timeout = self::REQUEST_TIMEOUT_SECONDS ) {
        require_once __DIR__ . '/class-connection-mode.php';
        $mode = Morawp_Connection_Mode::for_binding( $settings );
        if ( ! $mode->matches_binding( $settings ) ) {
            return Morawp_Connection_Mode::mismatch();
        }
        $settings = $mode->prepare_lifecycle( $settings );
        return self::post_lifecycle_request( $url, $payload, $settings, array( $mode, 'lifecycle_headers' ), $timeout );
    }

    private static function post_lifecycle_request( $url, $payload, $settings, $sign_headers, $timeout ) {
        if ( is_wp_error( $settings ) ) {
            return $settings;
        }
        $body = wp_json_encode( $payload );
        if ( false === $body ) {
            return new WP_Error( 'morawp_json_encode_failed', __( 'MoraWP could not encode the Gateway request.', 'mora-ai' ) );
        }

        $headers = $sign_headers( $url, $body, $settings );
        return is_wp_error( $headers ) ? $headers : self::post_json_body( $url, $body, $headers, $timeout );
    }

    public static function notify_disconnect( $timeout = self::REQUEST_TIMEOUT_SECONDS, $settings = null ) {
        return self::notify_lifecycle( 'disconnect', $timeout, $settings );
    }

    /** Terminal local cleanup uses the stored credential, including after edition takeover. */
    public static function notify_terminal_disconnect( $timeout, $settings = null, $previous_settings = null ) {
        if ( null !== $previous_settings ) {
            $deadline = microtime( true ) + $timeout;
            $previous = self::post_terminal_disconnect( $timeout, $previous_settings );
            if ( ! self::is_not_found_disconnect_error( $previous ) ) {
                return $previous;
            }
            // An absent previous binding can mean Gateway already promoted the candidate.
            $timeout = max( 0.01, $deadline - microtime( true ) );
        }

        $settings = null === $settings ? Morawp_Persistence::read_option_value( 'morawp_settings', array() ) : $settings;
        return self::post_terminal_disconnect( $timeout, $settings );
    }

    private static function post_terminal_disconnect( $timeout, $settings ) {
        if ( is_wp_error( $settings ) ) {
            return $settings;
        }
        $gateway_url = self::runtime_gateway_url_or_error( $settings );
        if ( is_wp_error( $gateway_url ) ) {
            return $gateway_url;
        }
        $payload = self::runtime_identity( $settings );
        if ( is_wp_error( $payload ) ) {
            return $payload;
        }
        $url = trailingslashit( $gateway_url ) . 'api/public/wordpress/connection/disconnect';

        require_once __DIR__ . '/class-signing-connection.php';
        if ( Morawp_Signing_Connection::is_binding( $settings ) ) {
            require_once __DIR__ . '/class-signing-protocol.php';
            $instance_id = self::require_plugin_instance_id();
            if ( is_wp_error( $instance_id ) ) {
                return $instance_id;
            }
            $payload['pluginInstanceId'] = $instance_id;
            return self::post_lifecycle_request( $url, $payload, $settings, array( 'Morawp_Signing_Protocol', 'lifecycle_headers' ), $timeout );
        }

        require_once __DIR__ . '/class-direct-lifecycle.php';
        $settings = Morawp_Direct_Lifecycle::prepare_lifecycle( $settings );
        return self::post_lifecycle_request( $url, $payload, $settings, array( 'Morawp_Direct_Lifecycle', 'lifecycle_headers' ), $timeout );
    }

    public static function notify_deactivate() {
        return self::notify_lifecycle( 'deactivate', self::SHORT_REQUEST_TIMEOUT_SECONDS );
    }

    private static function notify_lifecycle( $action, $timeout, $settings = null ) {
        $settings = null === $settings ? Morawp_Persistence::read_option_value( 'morawp_settings', array() ) : $settings;
        if ( is_wp_error( $settings ) ) {
            return $settings;
        }
        $gateway_url = self::runtime_gateway_url_or_error( $settings );
        if ( is_wp_error( $gateway_url ) ) {
            return $gateway_url;
        }

        $payload = self::get_runtime_payload( $settings );
        if ( is_wp_error( $payload ) ) {
            return $payload;
        }

        return self::post_runtime_json( trailingslashit( $gateway_url ) . 'api/public/wordpress/connection/' . $action, $payload, $settings, $timeout );
    }

    public static function notify_sync( $settings ) {
        $gateway_url = self::runtime_gateway_url_or_error( $settings );
        if ( is_wp_error( $gateway_url ) ) {
            return $gateway_url;
        }

        $payload = self::get_runtime_payload( $settings );
        if ( is_wp_error( $payload ) ) {
            return $payload;
        }

        $plugin_instance_id = Morawp_Connection_Identity::sync_instance_id( $settings );
        if ( is_wp_error( $plugin_instance_id ) ) {
            return $plugin_instance_id;
        }

        $payload = array_merge(
            $payload,
            array(
                'pluginInstanceId' => $plugin_instance_id,
                'connected' => ! empty( $settings['connected'] ),
                'capabilities' => Morawp_Capabilities::detect(),
                'health' => Morawp_Health::get(),
            )
        );

        if ( $payload['connected'] && Morawp_Signing_Connection::is_binding( $settings ) ) {
            $address = Morawp_Signing_Protocol::record_sync_address( $settings );
            if ( is_wp_error( $address ) ) {
                return $address;
            }
            $payload = array_replace( $payload, $address );
        } elseif ( $payload['connected'] ) {
            $payload['callbackUrl'] = Morawp_Runtime_Route::callback_url();
            $payload['capabilities']['morawpPlugin']['directRestPrefix'] = rest_get_url_prefix();
        }

        return self::post_runtime_json( trailingslashit( $gateway_url ) . 'api/public/wordpress/connection/sync', $payload, $settings );
    }

    protected static function get_runtime_payload( $settings ) {
        require_once __DIR__ . '/class-connection-mode.php';
        $identity = self::runtime_identity( $settings );
        if ( is_wp_error( $identity ) ) {
            return $identity;
        }
        $mode = Morawp_Connection_Mode::for_binding( $settings );
        if ( ! $mode->matches_binding( $settings ) ) {
            return Morawp_Connection_Mode::mismatch();
        }
        $fields = $mode->lifecycle_fields( $settings );
        return is_wp_error( $fields ) ? $fields : $identity + $fields;
    }

    private static function runtime_identity( $settings ) {
        if ( ! empty( $settings['identity_replacement_pending'] ) ) {
            return new WP_Error( 'morawp_identity_reconnect_required', __( 'MoraWP identity changed. Start a new connection.', 'mora-ai' ) );
        }
        $connection_request_id = isset( $settings['connection_request_id'] ) ? sanitize_text_field( $settings['connection_request_id'] ) : '';
        $site_id = isset( $settings['site_id'] ) ? sanitize_text_field( $settings['site_id'] ) : '';

        if ( empty( $connection_request_id ) || empty( $site_id ) ) {
            return new WP_Error( 'morawp_runtime_reconnect_required', __( 'MoraWP must be reconnected before synchronizing this site.', 'mora-ai' ) );
        }

        return array(
            'connectionRequestId' => $connection_request_id,
            'siteId' => $site_id,
            'siteUrl' => self::reported_site_url(),
        );
    }

    /**
     * site_url() takes the current request's scheme, so a WP-Cron or WP-CLI
     * run without TLS would report http:// for an https website, and Gateway
     * would read that as a new address. Keep https whenever the request or
     * the configured address uses it.
     */
    public static function reported_site_url() {
        $secure = is_ssl() || 'https' === wp_parse_url( get_option( 'siteurl' ), PHP_URL_SCHEME );
        return set_url_scheme( site_url(), $secure ? 'https' : 'http' );
    }

    public static function is_connection_removed_error( $error ) {
        if ( ! is_wp_error( $error ) ) {
            return false;
        }
        $context = $error->get_error_data();
        return is_array( $context ) && 410 === (int) ( $context['status'] ?? 0 )
            && 'wordpress_connection_removed' === ( $context['gateway_error_code'] ?? '' );
    }

    public static function is_not_found_disconnect_error( $error ) {
        if ( self::is_connection_removed_error( $error ) ) {
            return true;
        }
        if ( ! is_wp_error( $error ) ) {
            return false;
        }

        $error_context = $error->get_error_data();
        if ( ! is_array( $error_context ) || ! isset( $error_context['status'] ) || 404 !== (int) $error_context['status'] ) {
            return false;
        }

        $gateway_error_code = isset( $error_context['gateway_error_code'] ) ? sanitize_key( $error_context['gateway_error_code'] ) : '';
        $safe_disconnect_errors = array(
            'wordpress_connection_not_found',
            'connection_not_found',
        );

        if ( in_array( $gateway_error_code, $safe_disconnect_errors, true ) ) {
            return true;
        }

        return false;
    }

    public static function generate_callback_secret() {
        return Morawp_Secure_Random::hex( 32 );
    }

    public static function verify_callback_signature( $callback_secret, $callback_signature, $connection_request_id, $connection_code, $connection_token, $gateway_url, int $timestamp, ?int $retry_until = null ) {
        $expected_signature = hash_hmac(
            'sha256',
            self::build_callback_signature_message( $connection_request_id, $connection_code, $connection_token, $gateway_url, $timestamp, $retry_until ),
            $callback_secret
        );

        return hash_equals( $expected_signature, $callback_signature );
    }

    public static function get_gateway_url() {
        return self::get_configured_gateway_url();
    }

    public static function get_reconnect_gateway_url( $settings ) {
        return self::get_runtime_gateway_url( $settings );
    }

    public static function sanitize_gateway_url( $url ) {
        $url = esc_url_raw( trim( (string) $url ) );

        if ( empty( $url ) ) {
            return '';
        }

        $scheme = wp_parse_url( $url, PHP_URL_SCHEME );
        $local_http = 'http' === $scheme && function_exists( 'wp_get_environment_type' )
            && in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
        if ( 'https' !== $scheme && ! $local_http ) {
            return '';
        }

        return untrailingslashit( $url );
    }

    private static function build_callback_signature_message( $connection_request_id, $connection_code, $connection_token, $gateway_url, int $timestamp, ?int $retry_until = null ) {
        $fields = array( $connection_request_id, $connection_code, $connection_token, $gateway_url, $timestamp );
        if ( null !== $retry_until ) {
            $fields[] = $retry_until;
        }
        return implode( "\n", $fields );
    }

    /** A default URL always exists, so an empty one means a configured URL was refused (http outside local sites). */
    protected static function runtime_gateway_url_or_error( $settings ) {
        $gateway_url = self::get_runtime_gateway_url( $settings );
        return empty( $gateway_url ) ? self::gateway_url_refused() : $gateway_url;
    }

    private static function gateway_url_refused() {
        return new WP_Error( 'morawp_gateway_url_invalid', __( 'Gateway requests require an HTTPS URL outside local or development environments.', 'mora-ai' ) );
    }

    private static function get_runtime_gateway_url( $settings = array() ) {
        if ( defined( 'MORAWP_GATEWAY_URL' ) && ! empty( MORAWP_GATEWAY_URL ) ) {
            return self::sanitize_gateway_url( MORAWP_GATEWAY_URL );
        }

        if ( is_array( $settings ) && ! empty( $settings['gateway_url'] ) ) {
            return self::sanitize_gateway_url( $settings['gateway_url'] );
        }

        $configured_gateway_url = self::get_configured_gateway_url();

        if ( ! empty( $configured_gateway_url ) ) {
            return $configured_gateway_url;
        }

        return '';
    }

    private static function get_configured_gateway_url() {
        if ( defined( 'MORAWP_GATEWAY_URL' ) && ! empty( MORAWP_GATEWAY_URL ) ) {
            return self::sanitize_gateway_url( MORAWP_GATEWAY_URL );
        }

        return self::DEFAULT_GATEWAY_URL;
    }

    /** Read endpoints never allocate an identity or acquire its creation lock. */
    public static function read_plugin_instance_id() {
        $plugin_instance_id = get_option( 'morawp_instance_id', '' );
        return is_string( $plugin_instance_id ) && '' !== $plugin_instance_id ? $plugin_instance_id
            : new WP_Error( 'morawp_instance_id_missing', __( 'The plugin instance identity is missing. Open MoraWP in wp-admin to initialize it.', 'mora-ai' ), array( 'status' => 503, 'may_have_executed' => false, 'outcome_known' => true, 'retry_safe' => true ) );
    }

    public static function get_plugin_instance_id() {
        $plugin_instance_id = get_option( 'morawp_instance_id' );
        return empty( $plugin_instance_id ) ? self::create_plugin_instance_id() : $plugin_instance_id;
    }

    /** @return string|WP_Error A missing persisted identity must never be sent to Gateway. */
    public static function require_plugin_instance_id() {
        $plugin_instance_id = self::get_plugin_instance_id();
        return is_string( $plugin_instance_id ) && '' !== $plugin_instance_id ? $plugin_instance_id
            : new WP_Error( 'morawp_instance_id_unavailable', __( 'The plugin instance identity is temporarily unavailable. Retry the request.', 'mora-ai' ), array( 'status' => 503, 'may_have_executed' => false, 'outcome_known' => true, 'retry_safe' => true ) );
    }

    private static function create_plugin_instance_id() {
        $lock_name = 'morawp_instance_id_lock';
        $lock = Morawp_Persistence::acquire_lock( $lock_name );
        if ( is_wp_error( $lock ) ) {
            return '';
        }
        try {
            $snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_instance_id', '' );
            if ( is_wp_error( $snapshot ) ) {
                return '';
            }
            if ( ! empty( $snapshot['value'] ) ) {
                return $snapshot['value'];
            }
            $plugin_instance_id = wp_generate_uuid4();
            $stored = $snapshot['exists']
                ? Morawp_Persistence::update_option_owned( $snapshot, $plugin_instance_id, $lock_name, $lock )
                : Morawp_Persistence::insert_option_owned( $snapshot, $plugin_instance_id, $lock_name, $lock );
            if ( true === $stored ) {
                return $plugin_instance_id;
            }
            $winner = Morawp_Persistence::get_fresh_option( 'morawp_instance_id', '' );
            return is_wp_error( $winner ) ? '' : $winner;
        } finally {
            Morawp_Persistence::release_lock( $lock_name, $lock );
        }
    }
}
