<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-hosting-diagnostics.php';
/** Read-only checks on page load; bounded network checks only after an admin asks. */
final class Morawp_Connection_Diagnostics {
    const SERVER_LABEL_MAX = 80;
    private static $probe_deadline;

    public static function init() {
        add_action( 'wp_ajax_morawp_connection_diagnostics', array( __CLASS__, 'run' ) );
    }

    private static function authorize( $nonce_action ) {
        if ( ! Morawp_Capabilities::current_user_can_manage() ) {
            wp_send_json_error( array( 'message' => __( 'Only a WordPress administrator can manage connection diagnostics.', 'mora-ai' ) ), 403 );
        }
        if ( ! isset( $_POST['nonce'] ) || ! is_string( $_POST['nonce'] ) ) {
            wp_send_json_error( array( 'message' => __( 'Refresh this page and try again.', 'mora-ai' ) ), 403 );
        }
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), $nonce_action ) ) {
            wp_send_json_error( array( 'message' => __( 'Refresh this page and try again.', 'mora-ai' ) ), 403 );
        }
    }

    public static function run() {
        require_once __DIR__ . '/class-connection-mode.php';
        self::authorize( 'morawp_connection_diagnostics' );
        $key = 'morawp_diagnostics_' . get_current_user_id();
        $cooldown = self::reserve_check( $key );
        if ( is_wp_error( $cooldown ) ) {
            wp_send_json_error( array( 'message' => $cooldown->get_error_message() ), 429 );
        }
        $report = self::full_report();
        self::$probe_deadline = microtime( true ) + 12;
        try {
            $report['checks'][] = self::gateway_check();
            $report['checks'][] = self::rest_check();
            $network = Morawp_Hosting_Diagnostics::refresh_public_network( self::gateway_url(), array( __CLASS__, 'probe' ) );
            foreach ( $report['checks'] as $index => $check ) {
                if ( 'hosting_protection' === $check['id'] ) {
                    $report['checks'][ $index ] = Morawp_Hosting_Diagnostics::check( $network );
                }
            }
            $report['checks'] = array_merge( $report['checks'], Morawp_Connection_Mode::current()->network_checks() );
        } finally {
            self::$probe_deadline = null;
        }
        wp_send_json_success( self::summarize( $report ) );
    }

    private static function reserve_check( $key ) {
        $lock_name = $key . '_lock';
        $lock = Morawp_Persistence::acquire_lock( $lock_name, 30, 0 );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            if ( get_transient( $key ) ) {
                return new WP_Error( 'morawp_diagnostics_cooldown', __( 'Wait 30 seconds before running another network check.', 'mora-ai' ) );
            }
            return Morawp_Persistence::set_transient( $key, true, 30 );
        } finally {
            Morawp_Persistence::release_lock( $lock_name, $lock );
        }
    }

    public static function local_report( $capabilities = null ) {
        require_once __DIR__ . '/class-connection-mode.php';
        $capabilities = is_array( $capabilities ) ? $capabilities : Morawp_Capabilities::detect();
        $wordpress = isset( $capabilities['wordpress'] ) ? $capabilities['wordpress'] : array();
        $snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
        $settings = ! is_wp_error( $snapshot ) && is_array( $snapshot['value'] ) ? $snapshot['value'] : array();
        $migration_error = class_exists( 'Morawp_Plugin' )
            ? ( Morawp_Plugin::runtime_secret_migration_error() ?: Morawp_Plugin::storage_migration_error() )
            : null;
        $secret_error = is_wp_error( $snapshot ) ? $snapshot : Morawp_Runtime_Secret_Storage::snapshot_error( $snapshot );
        if ( ! is_wp_error( $secret_error ) && is_wp_error( $migration_error ) ) {
            $secret_error = $migration_error;
        }
        $mode = Morawp_Connection_Mode::current();
        $checks = self::one_https_row( array_merge( array( self::https_check() ), $mode->diagnostic_checks( $wordpress, $settings ) ) );
        $checks[] = self::rest_restrictions_check();
        $checks[] = self::cron_check();
        $checks = array_merge( $checks, $mode->additional_diagnostic_checks( $settings ) );
        $checks[] = Morawp_Hosting_Diagnostics::check( Morawp_Hosting_Diagnostics::public_network( self::gateway_url() ) );
        if ( is_wp_error( $secret_error ) ) {
            $checks[] = self::runtime_secret_check( $secret_error );
        } else {
            $checks = array_merge( $checks, $mode->saved_credential_checks( $settings ) );
        }
        return self::summarize( array(
            'version' => MORAWP_VERSION,
            'wordpressVersion' => get_bloginfo( 'version' ),
            'checkedAt' => gmdate( 'c' ),
            'site' => self::site_context( $settings ),
            'checks' => $checks,
        ) );
    }

    public static function full_report() {
        $report = self::local_report();
        require_once __DIR__ . '/class-runtime-fatal.php';
        $fatal = Morawp_Runtime_Fatal::recent();
        if ( $fatal ) {
            $report['checks'][] = self::check( 'last_fatal', 'warning', __( 'Recent fatal error during a MoraWP request', 'mora-ai' ),
                /* translators: 1: UTC time, 2: Ability id, 3: PHP error type, 4: privacy-safe summary and source context. */
                sprintf( __( '%1$s; Ability: %2$s; %3$s. %4$s Code for support: morawp_recent_fatal.', 'mora-ai' ), gmdate( 'c', $fatal['time'] ), $fatal['ability'] ?: __( 'unknown', 'mora-ai' ), $fatal['type'], $fatal['message'] ),
                self::fatal_next_step( $fatal ) );
        }
        return self::summarize( $report );
    }

    private static function fatal_next_step( $fatal ) {
        if ( 'memory_limit' === ( $fatal['category'] ?? '' ) ) {
            return __( 'Ask your administrator to raise WP_MEMORY_LIMIT within the hosting memory allowance, or ask your host for more memory. The named file is context, not proof of the cause. Check the site before retrying; the failed request may have changed data.', 'mora-ai' );
        }
        if ( 'time_limit' === ( $fatal['category'] ?? '' ) ) {
            return __( 'Ask your host to review the PHP execution time limit and slow operations. The named file is context, not proof of the cause. Check the site before retrying; the failed request may have changed data.', 'mora-ai' );
        }
        switch ( $fatal['component'] ) {
            case 'drop_in':
            case 'wp_content':
                return __( 'Ask your host or administrator to repair the named wp-content file or its cache/drop-in configuration. Check the site before retrying; the failed request may have changed data.', 'mora-ai' );
            case 'plugin':
            case 'mu-plugin':
                return __( 'Update or deactivate the named plugin with your administrator, then check the site before retrying; the failed request may have changed data. MU plugins must be managed by your host or administrator.', 'mora-ai' );
            default:
                return __( 'Ask your administrator to update or repair the named theme or WordPress component. Check the site before retrying; the failed request may have changed data.', 'mora-ai' );
        }
    }

    private static function summarize( $report ) {
        $report['blockingCount'] = count( array_filter( $report['checks'], function( $check ) { return 'blocked' === $check['status']; } ) );
        return $report;
    }

    public static function check( $id, $status, $title, $message, $next = '', $repair = '' ) {
        return array( 'id' => $id, 'status' => $status, 'title' => $title, 'message' => $message, 'next' => $next, 'repair' => $repair );
    }

    /** Only the hosting provider can take the next step; the screen hands it over as a message to send. */
    private static function for_host( $check ) {
        $check['forHost'] = true;
        return $check;
    }

    /**
     * Signing reports a missing HTTPS too; the HTTPS row names that cause, so it takes
     * the signing row's blocked status and the duplicate row goes.
     */
    private static function one_https_row( $checks ) {
        $signing = array_search( 'morawp_signing_https_not_detected', array_column( $checks, 'id' ), true );
        $https = array_search( 'https', array_column( $checks, 'id' ), true );
        if ( false === $signing || false === $https || 'ready' === $checks[ $https ]['status'] ) {
            return $checks;
        }
        $checks[ $https ]['status'] = 'blocked';
        unset( $checks[ $signing ] );
        return array_values( $checks );
    }

    private static function https_check() {
        if ( is_ssl() ) {
            return self::check( 'https', 'ready', __( 'Secure connection', 'mora-ai' ), __( 'This website uses HTTPS.', 'mora-ai' ) );
        }
        $configured_https = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ) || 'https' === wp_parse_url( site_url(), PHP_URL_SCHEME );
        return self::for_host( self::check(
            'https', $configured_https ? 'warning' : 'blocked', __( 'This website is not using HTTPS', 'mora-ai' ),
            __( 'WordPress does not see this page as secure, so MoraWP cannot connect to it safely.', 'mora-ai' ),
            __( 'Please enable HTTPS for this website. If HTTPS is already enabled, WordPress does not detect it: please set up trusted reverse-proxy HTTPS detection so WordPress sees its pages as secure.', 'mora-ai' )
        ) );
    }

    private static function site_context( $settings ) {
        $instance_id = Morawp_Gateway_Client::read_plugin_instance_id();
        $server = isset( $_SERVER['SERVER_SOFTWARE'] ) && is_string( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
        return array(
            'address' => Morawp_Gateway_Client::reported_site_url(),
            'siteId' => isset( $settings['site_id'] ) ? sanitize_text_field( (string) $settings['site_id'] ) : '',
            'pluginInstanceId' => is_wp_error( $instance_id ) ? '' : sanitize_text_field( $instance_id ),
            'connectedAt' => isset( $settings['connected_at'] ) ? sanitize_text_field( (string) $settings['connected_at'] ) : '',
            'php' => PHP_VERSION,
            'server' => substr( $server, 0, self::SERVER_LABEL_MAX ),
        );
    }

    private static function runtime_secret_check( WP_Error $error ) {
        $data = $error->get_error_data();
        $cause = is_array( $data ) && isset( $data['cause'] ) ? (string) $data['cause'] : $error->get_error_code();
        $message = __( 'MoraWP can’t open the saved connection secret, so signed Agent requests are blocked.', 'mora-ai' );
        $next = __( 'Copy the support report and send it to MoraWP support, so the old connection can be shut off before you connect again.', 'mora-ai' );
        if ( Morawp_Runtime_Secret_Storage::is_keys_changed_cause( $cause ) ) {
            $message = __( 'The WordPress security keys in wp-config.php are not the ones that saved this connection. This happens when a website is moved, copied or restored, or its keys are reset.', 'mora-ai' );
            $next = __( 'Disconnect the website in Website settings, then connect it again. The new connection replaces the old one in MoraWP, and your content isn’t changed. If you still have the previous wp-config.php security keys, putting them back also restores it.', 'mora-ai' );
        } elseif ( 'morawp_secret_box_invalid_key' === $cause ) {
            $message = __( 'wp-config.php has no strong SECURE_AUTH_KEY and SECURE_AUTH_SALT, which MoraWP needs to protect its connection.', 'mora-ai' );
            $next = __( 'Add strong SECURE_AUTH_KEY and SECURE_AUTH_SALT values to wp-config.php, then reload this page.', 'mora-ai' );
        } elseif ( 'morawp_runtime_secret_migration_required' === $cause ) {
            $message = $error->get_error_message();
            $next = '';
        }
        /* translators: %s: internal error code for MoraWP support. */
        $message .= ' ' . sprintf( __( 'Code for support: %s.', 'mora-ai' ), $cause );
        return self::check( 'runtime_secret', 'blocked', __( 'Saved MoraWP connection secret', 'mora-ai' ), $message, $next );
    }

    public static function probe( $url, $headers = array() ) {
        $parts = wp_parse_url( $url );
        if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
            return new WP_Error( 'morawp_probe_url_invalid', __( 'Diagnostics require a secure URL without embedded credentials.', 'mora-ai' ) );
        }
        $timeout = self::$probe_deadline ? min( 6, self::$probe_deadline - microtime( true ) ) : 6;
        if ( $timeout < 0.1 ) {
            return new WP_Error( 'morawp_probe_budget_exhausted', __( 'The network check time budget was exhausted. Try diagnostics again.', 'mora-ai' ) );
        }
        return wp_safe_remote_get( $url, array(
            'timeout' => $timeout, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 8192,
            'headers' => array_merge( array( 'Accept' => 'application/json', 'User-Agent' => Morawp_Hosting_Diagnostics::USER_AGENT ), $headers ), 'cookies' => array(),
        ) );
    }

    private static function gateway_check() {
        $response = self::probe( self::gateway_url() . '/health/ready' );
        $code = is_wp_error( $response ) ? 0 : wp_remote_retrieve_response_code( $response );
        $body = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
        $ready = 200 === $code && is_array( $body ) && true === ( $body['ok'] ?? false ) && 'morawp-gateway' === ( $body['service'] ?? '' );
        return self::for_host( self::check( 'gateway_network', $ready ? 'ready' : 'warning', __( 'Connection to MoraWP', 'mora-ai' ),
            $ready ? __( 'This website can reach MoraWP.', 'mora-ai' ) : __( 'This website could not reach MoraWP. Its outgoing connections may be blocked, or MoraWP may be briefly unavailable.', 'mora-ai' ),
            $ready ? '' : __( 'Please check that this server can make outbound HTTPS requests to api.morawp.com, including DNS and certificate validation.', 'mora-ai' ) ) );
    }

    private static function rest_restriction_plugins() {
        $known = array(
            'disable-json-api/disable-json-api.php' => 'Disable REST API',
            'better-wp-security/better-wp-security.php' => 'Solid Security',
            'better-wp-security-pro/better-wp-security.php' => 'Solid Security Pro',
            'all-in-one-wp-security-and-firewall/wp-security.php' => 'All In One WP Security',
            'perfmatters/perfmatters.php' => 'Perfmatters',
            'wp-cerber/wp-cerber.php' => 'WP Cerber',
            'clearfy/clearfy.php' => 'Clearfy',
            'wp-hide-security-enhancer/wp-hide.php' => 'WP Hide & Security Enhancer',
        );
        $plugins = array_values( array_intersect_key( $known, array_flip( Morawp_Hosting_Diagnostics::active_plugin_files() ) ) );
        return array_values( array_unique( $plugins ) );
    }

    private static function wordfence_query_risk() {
        return ! get_option( 'permalink_structure' ) && ( defined( 'WORDFENCE_VERSION' )
            || class_exists( 'wordfence', false )
            || in_array( 'wordfence/wordfence.php', Morawp_Hosting_Diagnostics::active_plugin_files(), true ) );
    }

    private static function rest_restrictions_check() {
        $plugins = self::rest_restriction_plugins();
        $wordfence = self::wordfence_query_risk();
        $message = empty( $plugins )
            ? ( $wordfence ? '' : __( 'No plugin known to block MoraWP was found.', 'mora-ai' ) )
            /* translators: %s: names of active plugins. */
            : sprintf( __( '%s can block MoraWP when its settings turn off the WordPress REST API.', 'mora-ai' ), implode( ', ', array_unique( $plugins ) ) );
        $next = __( 'Review the matching REST restriction and allow requests to /wp-json/morawp/v1 and /index.php?rest_route=/morawp/v1, with or without a trailing slash, and their plugin sub-routes.', 'mora-ai' );
        if ( $wordfence ) {
            $message .= ' ' . __( 'Wordfence can block MoraWP on websites that use plain permalinks.', 'mora-ai' );
            $next = __( 'Wordfence firewall rules can block ?rest_route= requests with “A potentially unsafe operation has been detected”. Review the matching firewall event and allow MoraWP’s rest_route requests.', 'mora-ai' ) . ' ' . $next;
        }
        return self::for_host( self::check( 'rest_restrictions', empty( $plugins ) && ! $wordfence ? 'unknown' : 'warning', __( 'Security plugins', 'mora-ai' ), trim( $message ),
            Morawp_Hosting_Diagnostics::next_step( $next ) ) );
    }

    private static function gateway_url() {
        $snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
        $settings = is_wp_error( $snapshot ) || ! is_array( $snapshot['value'] ) ? array() : $snapshot['value'];
        return rtrim( Morawp_Gateway_Client::get_reconnect_gateway_url( $settings ), '/' );
    }

    private static function rest_check() {
        // The read the Gateway uses to find the plugin: only the namespace name, a few bytes, where the
        // full REST index runs to hundreds of kilobytes on an ordinary website.
        $response = self::probe( add_query_arg( '_fields', 'namespace', Morawp_Runtime_Route::endpoint_url( 'morawp/v1' ) ) );
        $code = is_wp_error( $response ) ? 0 : wp_remote_retrieve_response_code( $response );
        $raw = is_wp_error( $response ) ? '' : wp_remote_retrieve_body( $response );
        $body = json_decode( $raw, true );
        if ( Morawp_Hosting_Diagnostics::password_gate( $response ) ) {
            return self::for_host( self::check( 'rest_loopback', 'blocked', __( 'A password page blocks MoraWP', 'mora-ai' ),
                __( 'This website asks for a password before anything loads, so MoraWP cannot reach it.', 'mora-ai' ),
                Morawp_Hosting_Diagnostics::next_step( __( 'The public REST probe received HTTP 401 with a Basic or Digest authentication challenge. Code for support: morawp_http_password_gate.', 'mora-ai' ) . ' ' . __( 'Please allow /wp-json/morawp/ and its ?rest_route=/morawp/v1/ equivalent through the password gate, including the namespace index, or remove the gate for the API. WordPress and MoraWP authentication must remain enabled.', 'mora-ai' ) ) ) );
        }
        // The free-hosting aes.js cookie check answers every non-browser request, MoraWP's included.
        if ( ! is_array( $body ) && 1 === preg_match( '~src=["\x27]?/aes\.js~', $raw ) && false !== strpos( $raw, 'slowAES.decrypt' ) && false !== strpos( $raw, '__test=' ) ) {
            return self::check( 'rest_loopback', 'blocked', __( 'Your hosting shows a browser check', 'mora-ai' ),
                __( 'This website answered with a JavaScript browser check instead of WordPress. MoraWP gets the same page, so it can’t reach this website.', 'mora-ai' ),
                __( 'Free hosting such as InfinityFree runs this check on every request and does not let you turn it off. Move the website to a host that lets MoraWP reach it.', 'mora-ai' ) );
        }
        if ( 200 === $code && is_array( $body ) && 'morawp/v1' === ( $body['namespace'] ?? null ) ) {
            return self::check( 'rest_loopback', 'ready', __( 'MoraWP address on this website', 'mora-ai' ),
                __( 'It answers as expected.', 'mora-ai' ) );
        }
        // WordPress refused an unsigned visitor. MoraWP signs its requests, so this alone proves nothing.
        if ( in_array( $code, array( 401, 403 ), true ) && is_array( $body ) && isset( $body['code'] ) ) {
            return self::check( 'rest_loopback', 'unknown', __( 'MoraWP address on this website', 'mora-ai' ),
                __( 'It asks visitors to log in. MoraWP signs its own requests, so this does not mean MoraWP is blocked.', 'mora-ai' ) );
        }
        return self::for_host( self::check( 'rest_loopback', 'warning', __( 'MoraWP address on this website', 'mora-ai' ),
            __( 'It did not answer as expected. A firewall or security setting may be in the way.', 'mora-ai' ),
            __( 'Please inspect REST routing and the matching firewall events for signed Mora AI requests to this website.', 'mora-ai' ) ) );
    }

    private static function cron_check() {
        $health = Morawp_Background_Sync::cron_health();
        $overdue = $health['overdue'];
        $next = __( 'A MoraWP connection job is overdue beyond its scheduling margin and two-minute grace period. Code for support: morawp_connection_cron_overdue.', 'mora-ai' );
        if ( $health['disabled'] ) {
            $next .= ' ' . __( 'Automatic WP-Cron is disabled. Code for support: morawp_wp_cron_disabled.', 'mora-ai' );
        }
        $next .= ' ' . __( 'Please check the system cron for WordPress or enable WP-Cron. MoraWP can run one overdue connection job on an authorized MoraWP admin page load after the response where supported. Runtime and MCP requests never run this fallback.', 'mora-ai' );
        return self::for_host( self::check( 'connection_cron', $overdue ? 'warning' : 'ready', __( 'Background tasks', 'mora-ai' ),
            $overdue
                ? __( 'A MoraWP background task is late. WordPress may not be running scheduled tasks on this website.', 'mora-ai' )
                : __( 'MoraWP background tasks run on time.', 'mora-ai' ),
            $overdue ? $next : '' ) );
    }
}
