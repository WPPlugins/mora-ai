<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-runtime-route.php';

class Morawp_Admin {
    private const CALLBACK_RETRY_WINDOW_SECONDS = 24 * 60 * 60;
    /**
     * Setup links load only where a request uses them, keeping them off the
     * ordinary front-end boot (the hot-path inventory).
     *
     * @return string The Morawp_Setup_Links class name.
     */
    private static function setup_links() {
        require_once __DIR__ . '/class-setup-links.php';
        return 'Morawp_Setup_Links';
    }

    /**
     * Public MoraWP destinations. Trailing-slash-free on purpose; the public
     * app and docs can route either way.
     */
    const DOCUMENTATION_URL = 'https://docs.morawp.com';
    const SUPPORT_URL = 'https://morawp.com/support';
    const DASHBOARD_URL = 'https://app.morawp.com/home';
    const SITE_DASHBOARD_URL = 'https://app.morawp.com/sites';
    // The MoraWP mark in black: wp-admin repaints it in the scheme's colours, like its own menu icons.
    const MENU_ICON = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCA4NCA2OCI+PGcgZmlsbD0iYmxhY2siPjxyZWN0IHdpZHRoPSIyMCIgaGVpZ2h0PSI2OCIgcng9IjYiLz48cmVjdCB4PSIzMiIgd2lkdGg9IjIwIiBoZWlnaHQ9IjQ4IiByeD0iNiIvPjxyZWN0IHg9IjY0IiB3aWR0aD0iMjAiIGhlaWdodD0iNjgiIHJ4PSI2Ii8+PC9nPjwvc3ZnPg==';
    const AGENT_SETUP_URL = 'https://app.morawp.com/agents';
    const MCP_ENDPOINT = 'https://mcp.morawp.com/mcp';
    const AUTO_SYNC_COOLDOWN_TRANSIENT = 'morawp_auto_sync_cooldown';
    // While verification is pending or setup is running, let frequent screen
    // polls reach Gateway so the initial connection can settle in seconds.
    const PENDING_SYNC_COOLDOWN_SECONDS = 2;
    /** Guards cooldown claims and excludes overlapping runtime sync requests. */
    const AUTO_SYNC_CLAIM_LOCK = 'morawp_auto_sync_claim_lock';
    /** Wait only for brief claims; a running sync is deferred. */
    const AUTO_SYNC_CLAIM_WAIT_MILLISECONDS = 500;
    /** Set when an unanswered connection request lapses, so the screen can say so. */
    const PENDING_EXPIRED_TRANSIENT = 'morawp_connection_request_expired';
    /** The request whose callback handshake is running right now. */
    const COMPLETING_TRANSIENT = 'morawp_connection_completing';
    const COMPLETING_SETUP_TRANSIENT = 'morawp_setup_completing';
    const CALLBACK_LOCK_TTL = 300;
    private const CANCEL_OPTION = 'morawp_pending_connection_cancellation';
    private const CANCEL_EVENT = 'morawp_retry_connection_cancel';
    private const CANCEL_PROOF_PURPOSE = 'identity-cancellation';
    private const CANCEL_QUEUE_LIMIT = 10;
    private const CANCEL_RETRY_DELAYS = array( 60, 300, 900, 3600, 14400, 21600, 21600 );

    public static function init() {
        if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
            self::clear_expired_pending_connection();
        }

        add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
        add_action( 'in_admin_header', array( __CLASS__, 'suppress_unrelated_notices' ), PHP_INT_MAX );
        add_action( 'admin_post_morawp_start_connection', array( __CLASS__, 'start_connection' ) );
        add_action( 'wp_ajax_morawp_setup_intake', array( __CLASS__, 'setup_intake' ) );
        add_action( 'admin_post_morawp_setup_connect', array( __CLASS__, 'setup_connect' ) );
        add_action( 'admin_post_morawp_setup_decline', array( __CLASS__, 'setup_decline' ) );
        add_action( 'admin_post_morawp_setup_dismiss', array( __CLASS__, 'setup_dismiss' ) );
        // Only the MoraWP screen reads setup links, so only its managers pay for the cleanup.
        add_action( 'load-toplevel_page_morawp', array( __CLASS__, 'cleanup_setup_links_for_screen' ) );
        add_action( 'wp_ajax_morawp_setup_retry', array( __CLASS__, 'setup_retry' ) );
        add_action( 'login_enqueue_scripts', array( __CLASS__, 'enqueue_setup_login_script' ) );
        add_action( 'admin_post_morawp_cancel_connection', array( __CLASS__, 'cancel_connection' ) );
        add_action( self::CANCEL_EVENT, array( __CLASS__, 'retry_connection_cancellation' ) );
        add_action( 'load-toplevel_page_morawp', array( __CLASS__, 'retry_one_connection_cancellation' ) );
        add_action( 'admin_post_morawp_open_approval', array( __CLASS__, 'open_approval' ) );
        add_action( 'wp_ajax_morawp_resolve_connection', array( __CLASS__, 'resolve_connection' ) );
        add_action( 'wp_ajax_morawp_pending_connection_status', array( __CLASS__, 'pending_connection_status' ) );
        add_action( 'admin_post_morawp_disconnect', array( __CLASS__, 'disconnect' ) );
        add_action( 'admin_post_morawp_reconnect', array( __CLASS__, 'reconnect' ) );
        add_action( 'admin_post_morawp_sync_status', array( __CLASS__, 'sync_status' ) );
        add_action( 'wp_ajax_morawp_auto_sync_status', array( __CLASS__, 'auto_sync_status' ) );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
        add_filter( 'plugin_action_links_' . plugin_basename( MORAWP_FILE ), array( __CLASS__, 'plugin_action_links' ) );
        add_filter( 'plugin_row_meta', array( __CLASS__, 'plugin_row_meta' ), 10, 3 );
    }

    public static function plugin_action_links( $links ) {
        $snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
        $settings = is_wp_error( $snapshot ) || ! is_array( $snapshot['value'] ) ? array() : $snapshot['value'];
        $connected = ! empty( $settings['connected'] );
        $primary_link = sprintf(
            '<a href="%1$s">%2$s</a>',
            esc_url( admin_url( 'admin.php?page=morawp' ) ),
            $connected ? esc_html__( 'Manage', 'mora-ai' ) : esc_html__( 'Connect', 'mora-ai' )
        );

        array_unshift( $links, $primary_link );

        return $links;
    }

    public static function plugin_row_meta( $links, $file, $plugin_data = array() ) {
        if ( plugin_basename( MORAWP_FILE ) !== $file ) {
            return $links;
        }

        // WordPress adds its own View details link once an update gives the row a slug.
        if ( isset( $plugin_data['slug'] ) || ! current_user_can( 'install_plugins' ) ) {
            return $links;
        }

        $details_url = add_query_arg(
            array(
                'tab' => 'plugin-information',
                'plugin' => defined( 'MORAWP_PLUGIN_SLUG' ) ? MORAWP_PLUGIN_SLUG : 'morawp',
                'TB_iframe' => 'true',
                'width' => 600,
                'height' => 550,
            ),
            self_admin_url( 'plugin-install.php' )
        );
        $links[] = sprintf(
            '<a href="%1$s" class="thickbox open-plugin-details-modal" aria-label="%2$s" data-title="%3$s">%4$s</a>',
            esc_url( $details_url ),
            /* translators: %s: Plugin name. */
            esc_attr( sprintf( __( 'More information about %s', 'mora-ai' ), 'MoraWP' ) ),
            esc_attr__( 'Mora AI', 'mora-ai' ),
            esc_html__( 'View details', 'mora-ai' )
        );

        return $links;
    }

    public static function enqueue_assets( $hook_suffix ) {
        wp_enqueue_style(
            'morawp-admin-menu',
            MORAWP_URL . 'assets/admin-menu.css',
            array(),
            MORAWP_VERSION
        );

        if ( 'toplevel_page_morawp' !== $hook_suffix ) {
            return;
        }

        $asset_path = MORAWP_DIR . 'build/admin.asset.php';
        $asset = file_exists( $asset_path ) ? include $asset_path : array();
        $dependencies = isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array( 'wp-element' );
        $version = isset( $asset['version'] ) ? (string) $asset['version'] : MORAWP_VERSION;

        // The JS asset hash does not change for CSS-only builds.
        $style_path = MORAWP_DIR . 'build/admin.css';
        $style_hash = is_readable( $style_path ) ? md5_file( $style_path ) : false;
        $style_version = false !== $style_hash ? $style_hash : $version;

        wp_enqueue_style(
            'morawp-admin',
            MORAWP_URL . 'build/admin.css',
            array(),
            $style_version
        );
        wp_enqueue_script(
            'morawp-admin',
            MORAWP_URL . 'build/admin.js',
            $dependencies,
            $version,
            true
        );
    }

    public static function register_menu() {
        add_menu_page(
            __( 'Mora AI', 'mora-ai' ),
            __( 'Mora AI', 'mora-ai' ),
            'manage_options',
            'morawp',
            array( __CLASS__, 'render_page' ),
            self::MENU_ICON,
            58
        );
    }

    /**
     * Mora AI shows its own connection feedback inside its page, so other
     * notices stay off this one screen. Every other screen is untouched.
     */
    public static function suppress_unrelated_notices() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! is_object( $screen ) || 'toplevel_page_morawp' !== ( $screen->id ?? '' ) ) {
            return;
        }
        remove_all_actions( 'all_admin_notices' );
        remove_all_actions( 'admin_notices' );
    }

    public static function render_page() {
        Morawp_Admin_Page::render();
    }

    public static function enqueue_setup_login_script() {
        return self::setup_links()::enqueue_setup_login_script();
    }

    public static function setup_intake() {
        return self::setup_links()::setup_intake();
    }

    public static function setup_link_bootstrap( $ref = '' ) {
        return self::setup_links()::setup_link_bootstrap( $ref );
    }

    public static function setup_connect() {
        return self::setup_links()::setup_connect();
    }

    public static function setup_decline() {
        return self::setup_links()::setup_decline();
    }

    public static function setup_dismiss() {
        return self::setup_links()::setup_dismiss();
    }

    public static function setup_retry() {
        return self::setup_links()::setup_retry();
    }

    public static function cleanup_setup_links() {
        return self::setup_links()::cleanup_setup_links();
    }

    public static function cleanup_setup_links_for_screen() {
        if ( Morawp_Capabilities::current_user_can_manage() ) {
            self::cleanup_setup_links();
        }
    }

    public static function start_connection() {
        check_admin_referer( 'morawp_start_connection' );

        if ( ! Morawp_Capabilities::current_user_can_manage() ) {
            wp_die( esc_html__( 'You do not have permission to connect MoraWP.', 'mora-ai' ) );
        }

        $gateway_url = Morawp_Gateway_Client::get_gateway_url();

        if ( empty( $gateway_url ) ) {
            self::redirect_with_error( __( 'MoraWP Gateway URL is not configured.', 'mora-ai' ) );
        }

        $connection_blockers = self::connection_blockers( Morawp_Capabilities::detect() );
        if ( ! empty( $connection_blockers ) ) {
            foreach ( array_slice( $connection_blockers, 1 ) as $blocker ) {
                Morawp_Admin_Notices::queue( 'operation_failed', 'error', $blocker['message'] );
            }
            self::redirect_with_error( $connection_blockers[0]['message'] );
        }

        self::begin_connection_request( $gateway_url, get_current_user_id() );
    }

    /**
     * Fence callbacks locally before telling Gateway to revoke the pending attempt.
     */
    public static function cancel_connection() {
        check_admin_referer( 'morawp_cancel_connection' );

        if ( ! Morawp_Capabilities::current_user_can_manage() ) {
            wp_die( esc_html__( 'You do not have permission to connect MoraWP.', 'mora-ai' ) );
        }

        $raw_sequence = isset( $_POST['attempt_seq'] ) && is_string( $_POST['attempt_seq'] )
            ? sanitize_text_field( wp_unslash( $_POST['attempt_seq'] ) ) : '';
        $attempt_seq = filter_var( $raw_sequence, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
        $cleared = self::cancel_displayed_attempt( $attempt_seq );
        if ( is_wp_error( $cleared ) ) {
            self::redirect_with_error( $cleared->get_error_message() );
        }

        $notice = self::deliver_current_cancellation( $cleared );
        Morawp_Admin_Notices::queue( 'connection_request_cancelled', 'info' );
        if ( is_wp_error( $notice ) ) {
            Morawp_Admin_Notices::queue( 'connection_request_cancel_notify_failed', 'warning' );
        }
        wp_safe_redirect( admin_url( 'admin.php?page=morawp' ) );
        exit;
    }

    private static function cancel_displayed_attempt( $attempt_seq ) {
        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            return self::fence_and_clear_pending_connection( $lock, $attempt_seq );
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    /** Fences the attempt only while disconnected; a connected website keeps its sequence. */
    private static function fence_and_clear_pending_connection( $lock, $attempt_seq ) {
        $pending = Morawp_Persistence::read_option_snapshot( 'morawp_pending_connection', array() );
        if ( is_wp_error( $pending ) ) {
            return $pending;
        }
        $counter = Morawp_Persistence::read_option_value( Morawp_Connection_Service::ATTEMPT_SEQ_OPTION, 0 );
        if ( is_wp_error( $counter ) ) {
            return $counter;
        }
        $value = $pending['value'];
        if ( ! $attempt_seq || $attempt_seq !== (int) $counter || $attempt_seq !== (int) ( $value['attempt_seq'] ?? 0 ) ) {
            return new WP_Error( 'morawp_cancel_attempt_changed', __( 'The connection attempt changed. Refresh the Mora AI screen before cancelling.', 'mora-ai' ) );
        }
        $settings = Morawp_Persistence::read_option_value( 'morawp_settings', array() );
        if ( is_wp_error( $settings ) ) {
            return $settings;
        }

        $staged = null;
        if ( ! empty( $value['connection_request_id'] ) && ! empty( $value['callback_secret'] ) && ! empty( $value['gateway_url'] ) ) {
            $queued = Morawp_Persistence::read_option_snapshot( self::CANCEL_OPTION, array() );
            if ( is_wp_error( $queued ) ) {
                return $queued;
            }
            $proof = Morawp_Secret_Box::seal( $value['callback_secret'], self::CANCEL_PROOF_PURPOSE );
            if ( is_wp_error( $proof ) ) {
                return $proof;
            }
            $now = time();
            $queue = self::active_cancellations( $queued['value'], $value, $now );
            $cancellation_key = self::cancellation_key( $value );
            unset( $queue[ $cancellation_key ] );
            $attempt = array(
                'connection_request_id' => $value['connection_request_id'],
                'sealed_callback_secret' => $proof,
                'gateway_url' => $value['gateway_url'],
                'connection_scope' => $value['connection_scope'] ?? null,
                'identity_request_revision' => $value['identity_request_revision'] ?? '',
                'attempt_seq' => absint( $value['attempt_seq'] ?? 0 ),
                'attempts' => 0,
                'next_at' => $now,
                'expires_at' => $now + DAY_IN_SECONDS,
                'awaiting_local_clear' => true,
            );
            $queue[ $cancellation_key ] = $attempt;
            $queue = array_slice( $queue, -self::CANCEL_QUEUE_LIMIT, null, true );

            $stored = self::store_cancellation_queue( $queued, $queue, $lock );
            if ( is_wp_error( $stored ) ) {
                return $stored;
            }

            // WordPress option filters can suppress a write without returning an error.
            $staged = Morawp_Persistence::read_option_snapshot( self::CANCEL_OPTION, array() );
            if ( is_wp_error( $staged ) ) {
                return $staged;
            }
            $queue = self::cancellation_queue( $staged['value'] );
            if ( ( $queue[ $cancellation_key ] ?? null ) !== $attempt ) {
                return Morawp_Persistence::concurrent_write_error();
            }
            if ( ! self::schedule_connection_cancellation( $now + MINUTE_IN_SECONDS ) ) {
                return new WP_Error( 'morawp_cancel_schedule_failed', __( 'Mora AI could not schedule the cancellation retry. Try cancelling again.', 'mora-ai' ) );
            }
        }

        if ( ! is_array( $settings ) || empty( $settings['connected'] ) ) {
            $fenced = Morawp_Connection_Service::advance_attempt_sequence( $lock );
            if ( is_wp_error( $fenced ) ) {
                return $fenced;
            }
        }
        $deleted = Morawp_Persistence::delete_option_owned( $pending, Morawp_Connection_State::STATE_LOCK, $lock );
        if ( is_wp_error( $deleted ) ) {
            return $deleted;
        }

        if ( null !== $staged ) {
            // If publishing fails, the worker can still claim the staged entry once the pending row is gone.
            unset( $queue[ $cancellation_key ]['awaiting_local_clear'] );
            self::store_cancellation_queue( $staged, $queue, $lock );
        }
        return $value;
    }

    private static function schedule_connection_cancellation( $when ) {
        $scheduled = wp_next_scheduled( self::CANCEL_EVENT );
        if ( ! $scheduled || $scheduled > $when ) {
            if ( $scheduled ) {
                wp_clear_scheduled_hook( self::CANCEL_EVENT );
            }
            wp_schedule_single_event( $when, self::CANCEL_EVENT );
        }
        return false !== wp_next_scheduled( self::CANCEL_EVENT );
    }

    public static function recover_connection_cancellations() {
        if ( ! wp_next_scheduled( self::CANCEL_EVENT ) && get_option( self::CANCEL_OPTION ) ) {
            self::retry_connection_cancellation();
        }
    }

    public static function retry_one_connection_cancellation() {
        if ( Morawp_Capabilities::current_user_can_manage() ) {
            self::retry_connection_cancellation( 1 );
        }
    }

    private static function deliver_current_cancellation( $pending ) {
        if ( ! empty( $pending['connection_request_id'] ) && ! empty( $pending['callback_secret'] ) && ! empty( $pending['gateway_url'] ) ) {
            return self::retry_connection_cancellation( 1, self::cancellation_key( $pending ) );
        }
        return null;
    }

    public static function retry_connection_cancellation( $limit = self::CANCEL_QUEUE_LIMIT, $only_key = null ) {
        $lock = Morawp_Persistence::acquire_lock(
            Morawp_Connection_State::STATE_LOCK, Morawp_Persistence::DEFAULT_LOCK_TTL_SECONDS, 0
        );
        if ( is_wp_error( $lock ) ) {
            self::schedule_connection_cancellation( time() + MINUTE_IN_SECONDS );
            return $lock;
        }
        try {
            $claimed = self::claim_connection_cancellations( $lock, $limit, $only_key, $retry_wake_at );
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
        if ( is_wp_error( $claimed ) ) {
            self::schedule_connection_cancellation( time() + MINUTE_IN_SECONDS );
            return $claimed;
        }

        if ( null !== $retry_wake_at ) {
            self::schedule_connection_cancellation( $retry_wake_at );
        }
        if ( null !== $only_key && ! $claimed ) {
            return new WP_Error( 'morawp_cancel_unconfirmed', __( 'MoraWP did not confirm the cancellation.', 'mora-ai' ) );
        }

        $delivered = array();
        $failure = null;
        foreach ( $claimed as $key => $attempt ) {
            $result = self::notify_pending_connection_cancelled( $attempt );
            if ( is_wp_error( $result ) ) {
                $failure = $failure ?? $result;
            } elseif ( 'cancelled' === ( $result['status'] ?? null ) ) {
                $delivered[ $key ] = $attempt;
            } else {
                $failure = $failure ?? new WP_Error( 'morawp_cancel_unconfirmed', __( 'MoraWP did not confirm the cancellation.', 'mora-ai' ) );
            }
        }
        if ( ! $delivered ) {
            return $failure;
        }

        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return null !== $only_key ? $failure : $lock;
        }
        try {
            $current = Morawp_Persistence::read_option_snapshot( self::CANCEL_OPTION, array() );
            if ( is_wp_error( $current ) || ! $current['exists'] ) {
                return null === $only_key && is_wp_error( $current ) ? $current : $failure;
            }
            $queue = self::cancellation_queue( $current['value'] );
            foreach ( $delivered as $key => $attempt ) {
                if ( ( $queue[ $key ] ?? null ) === $attempt ) {
                    unset( $queue[ $key ] );
                }
            }
            $stored = self::store_cancellation_queue( $current, $queue, $lock );
            return null === $only_key && is_wp_error( $stored ) ? $stored : $failure;
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    private static function claim_connection_cancellations( $lock, $limit, $only_key, &$retry_wake_at ) {
        $retry_wake_at = null;
        $queued = Morawp_Persistence::read_option_snapshot( self::CANCEL_OPTION, array() );
        if ( is_wp_error( $queued ) || ! $queued['exists'] ) {
            return is_wp_error( $queued ) ? $queued : array();
        }
        $pending = Morawp_Persistence::read_option_value( 'morawp_pending_connection', array() );
        if ( is_wp_error( $pending ) ) {
            return $pending;
        }
        $now = time();
        $queue = self::active_cancellations( $queued['value'], $pending, $now );
        $pending_key = ! empty( $pending['connection_request_id'] ) && ! empty( $pending['gateway_url'] )
            ? self::cancellation_key( $pending )
            : null;
        $claimed = array();
        $wake_at = $now + DAY_IN_SECONDS;
        foreach ( $queue as $key => $attempt ) {
            if ( $pending_key === $key ) {
                $wake_at = min( $wake_at, $attempt['expires_at'], $now + 5 * MINUTE_IN_SECONDS );
                continue;
            }
            if ( count( $claimed ) < $limit && $attempt['next_at'] <= $now && ( null === $only_key || $only_key === $key ) ) {
                // The local request is gone. Publish a staged entry and save its claim before sending.
                unset( $attempt['awaiting_local_clear'] );
                $attempt['next_at'] = min( $attempt['expires_at'], $now + ( self::CANCEL_RETRY_DELAYS[ $attempt['attempts'] ] ?? DAY_IN_SECONDS ) );
                ++$attempt['attempts'];
                $queue[ $key ] = $attempt;
                $claimed[ $key ] = $attempt;
            }
            $wake_at = min( $wake_at, $attempt['next_at'] );
        }

        // Leave a future wake-up even if this cron runner stops after saving its claims.
        if ( $queue && ! self::schedule_connection_cancellation( $wake_at ) ) {
            $retry_wake_at = $wake_at;
        }
        $stored = self::store_cancellation_queue( $queued, $queue, $lock );
        return is_wp_error( $stored ) ? $stored : $claimed;
    }

    private static function store_cancellation_queue( $snapshot, $queue, $lock ) {
        return $queue
            ? Morawp_Persistence::update_option_owned( $snapshot, $queue, Morawp_Connection_State::STATE_LOCK, $lock )
            : Morawp_Persistence::delete_option_owned( $snapshot, Morawp_Connection_State::STATE_LOCK, $lock );
    }

    private static function cancellation_queue( $value ) {
        // Upgrade the old single-record option in place on the next queue write.
        if ( isset( $value['connection_request_id'] ) ) {
            return array( self::cancellation_key( $value ) => $value );
        }
        return is_array( $value ) ? $value : array();
    }

    private static function active_cancellations( $value, $pending, $now ) {
        return array_filter( self::cancellation_queue( $value ), static function ( $attempt ) use ( $pending, $now ) {
            return $attempt['expires_at'] > $now && ! self::cancellation_superseded( $attempt, $pending );
        } );
    }

    private static function cancellation_key( $attempt ) {
        return hash( 'sha256', wp_json_encode( array(
            self::cancellation_gateway_base( $attempt['gateway_url'] ),
            $attempt['connection_request_id'],
            $attempt['identity_request_revision'] ?? '',
        ) ) );
    }

    private static function cancellation_superseded( $attempt, $pending ) {
        $scope = $attempt['connection_scope'] ?? null;
        return ! empty( $pending['connection_request_id'] ) && ! empty( $pending['gateway_url'] )
            && $pending['connection_request_id'] === $attempt['connection_request_id']
            && ( $pending['attempt_seq'] ?? 0 ) > $attempt['attempt_seq']
            && ! empty( $scope['site_url'] ) && ! empty( $scope['plugin_instance_id'] )
            && $scope === ( $pending['connection_scope'] ?? null )
            && self::cancellation_gateway_base( $attempt['gateway_url'] ) === self::cancellation_gateway_base( $pending['gateway_url'] );
    }

    private static function cancellation_gateway_base( $url ) {
        $parts = wp_parse_url( $url );
        $scheme = strtolower( $parts['scheme'] ?? '' );
        return array(
            $scheme,
            strtolower( $parts['host'] ?? '' ),
            $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 ),
            rtrim( $parts['path'] ?? '', '/' ),
        );
    }

    private static function notify_pending_connection_cancelled( $pending ) {
        $id = $pending['connection_request_id'];
        $secret = Morawp_Secret_Box::open( $pending['sealed_callback_secret'], self::CANCEL_PROOF_PURPOSE );
        if ( is_wp_error( $secret ) ) {
            return $secret;
        }
        $gateway_url = $pending['gateway_url'];
        $payload = array( 'callbackSecret' => $secret );
        if ( ! empty( $pending['identity_request_revision'] ) ) {
            $payload['identityRequestRevision'] = $pending['identity_request_revision'];
        }
        return Morawp_Gateway_Client::post_json(
            trailingslashit( $gateway_url ) . 'api/public/wordpress/connection/' . rawurlencode( $id ) . '/cancel',
            $payload,
            2
        );
    }

    /**
     * Send the administrator back to the stored approval link. The link
     * carries the request-bound proof, so it is never rendered into the page;
     * it only leaves PHP as this validated redirect, like the first one.
     */
    public static function open_approval() {
        check_admin_referer( 'morawp_open_approval' );

        if ( ! Morawp_Capabilities::current_user_can_manage() ) {
            wp_die( esc_html__( 'You do not have permission to connect MoraWP.', 'mora-ai' ) );
        }

        if ( null !== self::new_website_progress() ) {
            wp_safe_redirect( admin_url( 'admin.php?page=morawp' ) );
            exit;
        }
        $pending = self::live_pending_connection();
        if ( null === $pending || self::pending_attempt_is_stale( $pending ) || ! empty( $pending['setup_mode'] ) || empty( $pending['approval_url'] ) || empty( $pending['gateway_url'] ) ) {
            self::redirect_with_error( __( 'This connection request is no longer waiting. Press Connect to start a new one.', 'mora-ai' ) );
        }
        self::redirect_to_approval_url( $pending['approval_url'], $pending['gateway_url'] );
        exit;
    }

    public static function resolve_connection() {
        check_ajax_referer( 'morawp_pending_connection_status', '_wpnonce' );
        $choice = isset( $_POST['choice'] ) && is_string( $_POST['choice'] ) ? sanitize_key( wp_unslash( $_POST['choice'] ) ) : '';
        $nonce = isset( $_POST['approval_nonce'] ) && is_string( $_POST['approval_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['approval_nonce'] ) ) : '';
        $resolved = Morawp_Connection_Service::resolve_locally( $choice, $nonce );
        if ( is_wp_error( $resolved ) ) {
            wp_send_json_error( array( 'message' => self::sanitized_refresh_error( $resolved ) ), 409 );
            return;
        }
        if ( 'restore' === $choice ) {
            Morawp_Admin_Notices::queue( 'connection_attempt_rolled_back', 'success' );
        }
        Morawp_Background_Sync::schedule_connection_sync();
        wp_send_json_success( array() );
    }

    private static function new_website_progress() {
        $sequence = (int) get_option( Morawp_Connection_Service::ATTEMPT_SEQ_OPTION, 0 );
        $progress = get_transient( 'morawp_identity_starting_' . $sequence );
        if ( ! $progress || 'failed' === $progress ) {
            return null;
        }
        $settings = Morawp_Persistence::read_option_value( 'morawp_settings', array() );
        if ( is_array( $settings ) && ! empty( $settings['connected'] ) ) {
            return null;
        }
        $pending = self::live_pending_connection();
        if ( ! empty( $pending['connection_request_id'] ) && $sequence === (int) ( $pending['attempt_seq'] ?? 0 ) ) {
            return null;
        }
        return array(
            'attemptId' => 'new-website:' . $sequence,
            'startingNewWebsite' => true,
            'completing' => true,
            'canReopen' => false,
            'expiresAt' => null,
        );
    }

    /** The waiting connection request as the screen shows it, without the proof. */
    public static function pending_connection_view() {
        $starting = self::new_website_progress();
        if ( null !== $starting ) {
            return $starting;
        }
        $pending = self::live_pending_connection();
        if ( null === $pending ) {
            if ( self::connection_completing() ) {
                return array_merge( array( 'canReopen' => false, 'completing' => true, 'expiresAt' => null ), self::completing_request_fields() );
            }
            $held = self::held_pending_connection();
            return null === $held ? null : self::held_request_fields( $held );
        }
        return array_merge( self::pending_request_fields( $pending ), array( 'completing' => false ) );
    }

    /**
     * A request past its 15 minutes that a signed retry may still finish: if
     * it was approved and the first callback was refused, Check again on the
     * MoraWP page where it was approved can complete it for 24 hours. Gateway
     * no longer answers this site about it, and the stored approval link has
     * lapsed, so the screen cannot tell whether it was approved: it names
     * both ways forward and offers Start again.
     */
    private static function held_pending_connection() {
        $pending = Morawp_Persistence::read_option_value( 'morawp_pending_connection', array() );
        return is_array( $pending )
            && ! empty( $pending['connection_request_id'] )
            && empty( $pending['setup_mode'] )
            && empty( $pending['activation'] )
            && true === ( $pending['callback_retry_24h'] ?? false )
            && self::is_pending_connection_expired( $pending )
            && ! self::pending_callback_can_be_forgotten( $pending )
            ? $pending
            : null;
    }

    private static function held_request_fields( $held ) {
        return array_merge( self::pending_request_fields( $held ), array( 'completing' => false, 'expiresAt' => null, 'held' => true ) );
    }

    private static function pending_attempt_is_stale( $pending ) {
        $counter = Morawp_Persistence::read_option_value( Morawp_Connection_Service::ATTEMPT_SEQ_OPTION, 0 );
        return ! is_wp_error( $counter ) && (int) ( $pending['attempt_seq'] ?? 0 ) < (int) $counter;
    }

    /** What the screen may know about a waiting request; never its proof. */
    private static function pending_request_fields( $pending ) {
        $expires_at = self::get_pending_connection_expires_at_timestamp( $pending );
        $stale = self::pending_attempt_is_stale( $pending );
        return array(
            'attemptId' => ! empty( $pending['connection_request_id'] ) ? (string) $pending['connection_request_id'] : 'local:' . (int) $pending['attempt_seq'],
            'attemptSeq' => (int) ( $pending['attempt_seq'] ?? 0 ),
            'stale' => $stale,
            'canReopen' => ! $stale && empty( $pending['setup_mode'] ) && empty( $pending['activation'] ) && ! empty( $pending['approval_url'] ),
            'expiresAt' => false === $expires_at ? null : gmdate( 'c', $expires_at ),
        ) + self::setup_links()::setup_pending_fields( $pending );
    }

    public static function live_pending_connection() {
        $pending = Morawp_Persistence::read_option_value( 'morawp_pending_connection', array() );
        return ! is_array( $pending ) || ( empty( $pending['connection_request_id'] ) && empty( $pending['setup_starting'] ) ) || self::is_pending_connection_expired( $pending )
            ? null
            : $pending;
    }

    private static function completing_request_fields() {
        $request_id = get_transient( self::COMPLETING_TRANSIENT );
        $setup = get_transient( self::COMPLETING_SETUP_TRANSIENT );
        return array( 'attemptId' => $request_id ) + ( is_array( $setup ) && ( $setup['connection_request_id'] ?? '' ) === $request_id
            ? self::setup_links()::setup_pending_fields( $setup ) : array() );
    }

    public static function pending_connection_expired() {
        return (bool) get_transient( self::PENDING_EXPIRED_TRANSIENT )
            || self::is_pending_connection_expired( get_option( 'morawp_pending_connection', array() ) );
    }

    public static function identity_reconnect_fields() {
        $decision = Morawp_Connection_Identity::pending_decision();
        return array(
            'identityReconnectPending' => '' !== $decision,
            'identityReconnectNonce' => $decision
                ? wp_create_nonce( Morawp_Connection_Identity::reconnect_nonce_action( $decision ) ) : '',
        );
    }

    /**
     * Ask Gateway where the waiting request stands, using the same proof the
     * approval page uses. "callback_failed" means the owner approved it but
     * MoraWP could not finish the handshake with this website; the Dashboard
     * request page can retry it. A Gateway that cannot be read leaves the
     * screen on "waiting", and the next poll asks again.
     */
    public static function pending_connection_status() {
        check_ajax_referer( 'morawp_pending_connection_status', '_wpnonce' );
        if ( ! Morawp_Capabilities::current_user_can_manage() ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied.', 'mora-ai' ) ), 403 );
            return;
        }

        $starting = self::new_website_progress();
        if ( null !== $starting ) {
            wp_send_json_success( $starting + array( 'state' => 'finishing' ) );
            return;
        }

        // Read the request before the marker: consumption writes the marker
        // before deleting the request, so this order never misses both.
        $pending = self::live_pending_connection();
        $resolution = Morawp_Connection_Service::resolution_view();
        $settings = Morawp_Persistence::read_option_value( 'morawp_settings', array() );
        $connected = is_array( $settings ) && ! empty( $settings['connected'] );
        $handshake_running = $connected && self::settings_handshake_running( $settings );
        $active_attempt_id = $connected && ! $handshake_running && 'active' === ( $settings['remote_credential_state'] ?? '' )
            ? ( $settings['connection_request_id'] ?? null ) : null;
        $status_fields = array(
            'resolution' => $resolution,
            'activeAttemptId' => $active_attempt_id,
        ) + self::identity_reconnect_fields();
        if ( null !== $resolution ) {
            $fields = null !== $pending ? self::pending_request_fields( $pending ) : array();
            wp_send_json_success( array_merge( $status_fields, $fields, array(
                'state' => 'awaiting_local',
                'expiresAt' => $resolution['activate']['expiresAt'] ?? null,
            ) ) );
            return;
        }
        if ( self::connection_completing() ) {
            wp_send_json_success( array_merge( $status_fields, array( 'state' => 'finishing' ), self::completing_request_fields() ) );
            return;
        }

        $staged = $connected && 'staged' === ( $settings['remote_credential_state'] ?? '' );
        $setup_staged = $staged && ! empty( $pending['setup_mode'] );
        $confirmed_pending = null !== $active_attempt_id && $active_attempt_id === ( $pending['connection_request_id'] ?? null );
        if ( $connected && ! $setup_staged && ( null === $pending || ! empty( $pending['setup_mode'] ) || $confirmed_pending ) ) {
            $pending_fields = null !== $pending ? self::pending_request_fields( $pending ) : array();
            $state = $handshake_running || $staged ? 'finishing' : 'connected';
            wp_send_json_success( array_merge( $status_fields, $pending_fields, array( 'state' => $state ) ) );
            return;
        }

        if ( null === $pending ) {
            $held = self::held_pending_connection();
            wp_send_json_success( null !== $held
                ? array_merge( $status_fields, self::held_request_fields( $held ), array( 'state' => 'held' ) )
                : $status_fields + array( 'state' => self::pending_connection_expired() ? 'expired' : 'none' ) );
            return;
        }

        // Another tab may have replaced the request, so its link and expiry
        // travel with every answer.
        $pending_fields = self::pending_request_fields( $pending );
        if ( $pending_fields['stale'] ) {
            wp_send_json_success( array_merge( $status_fields, $pending_fields, array( 'state' => 'waiting' ) ) );
            return;
        }
        $projection = self::remote_request_projection( $pending );
        if ( is_wp_error( $projection ) ) {
            wp_send_json_error( array_merge( $status_fields, $pending_fields, array(
                'code' => $projection->get_error_code(), 'message' => $projection->get_error_message(), 'setupRecovery' => 'uncertain', 'canRetry' => false,
            ) ), 503 );
            return;
        }
        wp_send_json_success( array_merge( $status_fields, $pending_fields, $projection, $setup_staged && empty( $projection['setupFailed'] ) ? array( 'state' => 'finishing' ) : array() ) );
    }

    public static function remote_request_projection( $pending ) {
        $waiting = array( 'state' => 'waiting' );
        if ( ! empty( $pending['setup_mode'] ) ) {
            $waiting['setupRecovery'] = ! empty( $pending['setup_delivery_uncertain'] ) ? 'uncertain' : null;
            if ( 'uncertain' === $waiting['setupRecovery'] ) { $waiting['canRetry'] = false; }
        }
        $proof = self::approval_proof( $pending );
        $gateway_url = isset( $pending['gateway_url'] ) ? Morawp_Gateway_Client::sanitize_gateway_url( $pending['gateway_url'] ) : '';
        if ( '' === $proof || '' === $gateway_url ) {
            return $waiting;
        }

        $cache_key = 'morawp_pending_status_' . hash( 'sha256', get_current_user_id() . ':' . $gateway_url . ':' . $pending['connection_request_id'] . ':' . $proof );
        $cached = get_transient( $cache_key );
        if ( is_array( $cached ) ) {
            if ( ! empty( $pending['setup_delivery_uncertain'] ) && empty( $cached['setupFailed'] ) ) { $cached['setupRecovery'] = 'uncertain'; }
            return self::setup_links()::remember_setup_recovery( $pending, $cached );
        }
        $response = Morawp_Gateway_Client::get_json(
            trailingslashit( $gateway_url ) . 'api/public/wordpress/connection/' . rawurlencode( sanitize_text_field( $pending['connection_request_id'] ) ),
            array( 'X-MoraWP-WordPress-Approval-Proof' => $proof ),
            2
        );
        // Gateway answers 404 for a refused proof as well as a lapsed request, so
        // only the local expiry time ends the wait.
        $request = ! is_wp_error( $response ) && isset( $response['connectionRequest'] ) && is_array( $response['connectionRequest'] ) ? $response['connectionRequest'] : array();
        $projection = array( 'state' => is_wp_error( $response ) ? 'waiting' : self::request_state( $request ) );
        if ( ! empty( $pending['setup_mode'] ) ) {
            $recovery = $request['setupRecovery'] ?? null;
            $projection['setupRecovery'] = ! empty( $pending['setup_delivery_uncertain'] ) ? 'uncertain'
                : ( in_array( $recovery, array( 'redeliver', 'retry', 'uncertain' ), true ) ? $recovery : null );
            if ( null !== ( $request['setupFailureCode'] ?? null ) ) {
                $projection = array_merge( $projection, self::setup_links()::setup_failure_fields( $request['setupFailureCode'] ) );
            }
        }
        $projection = self::setup_links()::remember_setup_recovery( $pending, $projection );
        if ( is_wp_error( $projection ) ) { return $projection; }
        set_transient( $cache_key, $projection, 3 );
        return $projection;
    }

    public static function approval_proof( $pending ) {
        $fragment = isset( $pending['approval_url'] ) ? (string) wp_parse_url( $pending['approval_url'], PHP_URL_FRAGMENT ) : '';
        parse_str( $fragment, $fragment_values );
        return isset( $fragment_values['approval_proof'] ) && is_string( $fragment_values['approval_proof'] ) ? sanitize_text_field( $fragment_values['approval_proof'] ) : '';
    }

    private static function request_state( $request ) {
        $status = isset( $request['status'] ) ? (string) $request['status'] : '';
        $delivery = isset( $request['callbackDeliveryStatus'] ) ? (string) $request['callbackDeliveryStatus'] : '';
        // A claimed request can still carry a failed delivery, so failure wins.
        if ( in_array( $delivery, array( 'failed', 'ambiguous' ), true ) ) {
            return 'callback_failed';
        }
        return in_array( $status, array( 'claimed', 'completed' ), true ) || 'pending' === $delivery ? 'finishing' : 'waiting';
    }

    public static function connection_blockers( $capabilities ) {
        require_once __DIR__ . '/class-connection-mode.php';
        $wordpress = isset( $capabilities['wordpress'] ) && is_array( $capabilities['wordpress'] ) ? $capabilities['wordpress'] : array();
        $blockers = Morawp_Connection_Mode::current()->start_blockers( $wordpress );
        $https = Morawp_Connection_Mode::current()->https_blocker();
        if ( null !== $https ) {
            $blockers[] = array( 'title' => __( 'HTTPS required', 'mora-ai' ), 'message' => $https );
        }

        return $blockers;
    }

    private static function begin_connection_request( $gateway_url, $user_id ) {
        $storage_ready = self::runtime_secret_storage_preflight();
        if ( is_wp_error( $storage_ready ) ) {
            self::redirect_with_error( $storage_ready->get_error_message() );
        }

        $gateway_url = Morawp_Gateway_Client::sanitize_gateway_url( $gateway_url );
        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            self::redirect_with_error( $lock->get_error_message() );
        }

        try {
            $attempt_seq = Morawp_Connection_Service::advance_attempt_sequence( $lock );
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
        if ( is_wp_error( $attempt_seq ) ) {
            self::redirect_with_error( $attempt_seq->get_error_message() );
        }

        self::start_connection_approval( $gateway_url, $user_id, $attempt_seq );
    }

    private static function start_connection_approval( $gateway_url, $user_id, $attempt_seq, $new_website = false ) {
        $progress_key = 'morawp_identity_starting_' . $attempt_seq;
        if ( $new_website ) {
            set_transient( $progress_key, true, 15 * MINUTE_IN_SECONDS );
        }
        try {
            $start = self::create_connection_request( $gateway_url, $user_id, $attempt_seq );
        } finally {
            if ( $new_website ) {
                delete_transient( $progress_key );
            }
        }
        if ( is_wp_error( $start ) ) {
            self::redirect_with_error( $new_website
                ? __( 'The connection could not start. Press Connect to finish connecting as a new website.', 'mora-ai' )
                : self::start_error_message( $start ) );
        }
        self::redirect_to_approval_url( $start['browserApprovalUrl'], $gateway_url );
        exit;
    }

    /** Plain copy and a next step for the ways asking MoraWP to start can fail. */
    private static function start_error_message( $error ) {
        $data = $error->get_error_data();
        $status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
        if ( 429 === $status ) {
            return __( 'Too many connection attempts from this website. Wait a minute, then press Connect again.', 'mora-ai' );
        }
        if ( 'http_request_failed' === $error->get_error_code() ) {
            return __( 'This website could not reach MoraWP. Check that your host allows outgoing HTTPS requests, then try again in a few minutes.', 'mora-ai' );
        }
        if ( 'morawp_gateway_error' === $error->get_error_code() || 'morawp_invalid_response' === $error->get_error_code() ) {
            return self::public_start_refusal( $error )
                ?: __( 'MoraWP could not start the connection. Try again; if it keeps happening, contact MoraWP support.', 'mora-ai' );
        }
        return $error->get_error_message();
    }

    /** Local guidance for recognized Gateway callback refusals. */
    public static function public_start_refusal( $error ) {
        $data = $error->get_error_data();
        switch ( $data['callback_reason'] ?? '' ) {
            case 'callback_url_invalid':
                return __( 'The connection callback URL is invalid. Check WordPress Address and Site Address in Settings → General, then try again.', 'mora-ai' );
            case 'callback_scheme_invalid':
                return __( 'The connection callback must use HTTP or HTTPS. Check WordPress Address and Site Address in Settings → General, then try again.', 'mora-ai' );
            case 'callback_host_mismatch':
                return __( 'The connection callback must use the same host as the WordPress site. In Settings → General, make WordPress Address and Site Address use the same host and HTTPS, then try again.', 'mora-ai' );
            case 'callback_https_required':
                return __( 'The connection callback requires HTTPS. In Settings → General, set WordPress Address and Site Address to HTTPS. If your proxy terminates TLS, configure it so WordPress detects HTTPS, then try again.', 'mora-ai' );
            case 'callback_route_invalid':
                return __( 'The callback URL does not point to the MoraWP REST route. Check Settings → Permalinks and any plugins that rewrite REST URLs, then try again.', 'mora-ai' );
            case 'callback_signing_base_invalid':
                return __( 'MoraWP could not verify the HTTPS address of its REST route for signing. Check Settings → Permalinks and any plugins that rewrite REST URLs, then try again.', 'mora-ai' );
        }
        return '';
    }

    private static function create_connection_request( $gateway_url, $user_id, $attempt_seq ) {
        $callback_secret = Morawp_Gateway_Client::generate_callback_secret();
        if ( is_wp_error( $callback_secret ) ) {
            return $callback_secret;
        }
        $start = self::request_connection_approval( $gateway_url, $callback_secret );
        if ( is_wp_error( $start ) ) {
            return $start;
        }
        $context = array( 'gateway_url' => $gateway_url, 'callback_secret' => $callback_secret, 'user_id' => $user_id, 'attempt_seq' => $attempt_seq );
        return self::save_connection_approval( $start, $context );
    }

    public static function request_connection_approval( $gateway_url, $callback_secret, $setup = array() ) {
        require_once __DIR__ . '/class-connection-mode.php';
        $plugin_instance_id = Morawp_Gateway_Client::require_plugin_instance_id();
        if ( is_wp_error( $plugin_instance_id ) ) { return $plugin_instance_id; }
        $mode = Morawp_Connection_Mode::current()->start_fields();
        if ( is_wp_error( $mode ) ) {
            return $mode;
        }
        $capabilities = Morawp_Capabilities::detect();
        if ( empty( $mode ) ) {
            $capabilities['morawpPlugin']['directRestPrefix'] = rest_get_url_prefix();
        }
        $site_url = Morawp_Gateway_Client::reported_site_url();
        $start = Morawp_Gateway_Client::post_json(
            trailingslashit( $gateway_url ) . 'api/public/wordpress/connection/start',
            array_merge( array(
                'siteUrl' => $site_url,
                'callbackUrl' => Morawp_Signing_Protocol::callback_url(),
                'callbackSecret' => $callback_secret,
                'pluginInstanceId' => $plugin_instance_id,
                'wordpressVersion' => get_bloginfo( 'version' ),
                'pluginVersion' => MORAWP_VERSION,
                'capabilities' => $capabilities,
            ), $setup, $mode )
        );
        if ( ! is_wp_error( $start ) ) {
            $pending_fields = Morawp_Connection_Mode::current()->pending_fields( $start );
            if ( is_wp_error( $pending_fields ) ) {
                return $pending_fields;
            }
            require_once __DIR__ . '/class-site-identity-url.php';
            $start['connection_scope'] = array(
                'site_url' => Morawp_Site_Identity_Url::normalize( $site_url ),
                'plugin_instance_id' => $plugin_instance_id,
            );
        }
        return $start;
    }

    public static function save_connection_approval( $start, $context ) {
        require_once __DIR__ . '/class-connection-mode.php';
        $connection_request = isset( $start['connectionRequest'] ) && is_array( $start['connectionRequest'] ) ? $start['connectionRequest'] : array();
        $connection_request_id = isset( $connection_request['id'] ) && is_string( $connection_request['id'] ) ? sanitize_text_field( $connection_request['id'] ) : '';
        $expires_at = self::resolve_pending_connection_expires_at( $connection_request );
        $approval_url = isset( $start['browserApprovalUrl'] ) && is_string( $start['browserApprovalUrl'] ) ? esc_url_raw( $start['browserApprovalUrl'] ) : '';

        if ( empty( $connection_request_id ) || empty( $approval_url ) ) {
            return new WP_Error( 'morawp_approval_url_missing', __( 'MoraWP did not return an approval URL.', 'mora-ai' ) );
        }

        if ( isset( $context['token_ref'] ) && array_key_exists( 'setup', $start ) && ( ! is_array( $start['setup'] ) || 'plugin' !== ( $start['setup']['approval'] ?? '' ) ) ) {
            return new WP_Error( 'morawp_invalid_response', __( 'MoraWP Gateway returned an invalid response.', 'mora-ai' ) );
        }
        $setup = isset( $context['token_ref'] ) && array_key_exists( 'setup', $start ) ? array( 'setup_mode' => true, 'token_ref' => $context['token_ref'], 'setup_approval_pending' => true ) : array();
        // Setup retries resend only the policy the administrator agreed to on Connect.
        if ( ! empty( $setup ) && ! empty( $context['policy_acknowledged'] ) ) {
            $setup['policy_acknowledged'] = $context['policy_acknowledged'];
        }
        $pending_fields = Morawp_Connection_Mode::current()->pending_fields( $start );
        if ( is_wp_error( $pending_fields ) ) {
            return $pending_fields;
        }
        $setup += $pending_fields;
        $setup['connection_scope'] = $start['connection_scope'] ?? null;
        $stored_attempt = self::store_pending_connection( $connection_request_id, $context['callback_secret'], $context['user_id'], $expires_at, $context['gateway_url'], $context['attempt_seq'], $approval_url, $setup );

        if ( is_wp_error( $stored_attempt ) ) {
            return $stored_attempt;
        }

        return $start;
    }

    /**
     * Register the pending connection attempt with a monotonic fence.
     * Connection_Service completion segments compare this sequence against
     * the durable attempt counter so an older attempt returning from
     * Gateway network calls can never overwrite a newer completion. The
     * sequence allocation and the pending write are one local, network-free
     * critical section.
     */
    private static function store_pending_connection( $connection_request_id, $callback_secret, $user_id, $expires_at, $gateway_url, $attempt_seq, $approval_url, $setup = array() ) {
        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }

        try {
            $counter = Morawp_Persistence::read_option_snapshot( Morawp_Connection_Service::ATTEMPT_SEQ_OPTION, 0 );
            if ( is_wp_error( $counter ) ) {
                return $counter;
            }
            $settings = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
            if ( is_wp_error( $settings ) ) {
                return $settings;
            }
            $settings_value = is_array( $settings['value'] ) ? $settings['value'] : array();
            $current_seq = max(
                absint( $counter['value'] ),
                isset( $settings_value['connection_attempt_seq'] ) ? absint( $settings_value['connection_attempt_seq'] ) : 0
            );
            if ( $current_seq !== absint( $attempt_seq ) ) {
                return new WP_Error(
                    'morawp_connection_superseded',
                    __( 'A newer MoraWP connection attempt or disconnect already owns this site.', 'mora-ai' )
                );
            }

            $pending_payload = array_merge( array(
                'gateway_url' => $gateway_url,
                'connection_request_id' => $connection_request_id,
                'callback_secret' => $callback_secret,
                'user_id' => $user_id,
                'created_at' => gmdate( 'c' ),
                'expires_at' => $expires_at,
                'callback_retry_24h' => true,
                'attempt_seq' => (int) $attempt_seq,
                'approval_url' => $approval_url,
            ), $setup );
            $pending_current = Morawp_Persistence::read_option_snapshot( 'morawp_pending_connection', array() );
            if ( is_wp_error( $pending_current ) ) {
                return $pending_current;
            }

            delete_transient( self::PENDING_EXPIRED_TRANSIENT );
            $stored = Morawp_Persistence::update_option_owned(
                $pending_current,
                $pending_payload,
                Morawp_Connection_State::STATE_LOCK,
                $lock
            );
            if ( ! is_wp_error( $stored ) && get_option( self::CANCEL_OPTION ) ) {
                // Record supersession while the new attempt is still available locally.
                $queued = Morawp_Persistence::read_option_snapshot( self::CANCEL_OPTION, array() );
                if ( ! is_wp_error( $queued ) && $queued['exists'] ) {
                    $queue = self::active_cancellations( $queued['value'], $pending_payload, time() );
                    self::store_cancellation_queue( $queued, $queue, $lock );
                }
            }
            return $stored;
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    /**
     * Consume the pending connection under the state lock, comparing the
     * exact request identity. Returns the attempt sequence the completion
     * must fence on, or an error when a different attempt owns the slot.
     * Pending rows saved by earlier releases carry no sequence and adopt
     * the current counter value.
     */
    private static function admit_pending_callback( $connection_request_id ) {
        require_once __DIR__ . '/class-connection-mode.php';
        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }

        try {
            $pending_snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_pending_connection', array() );
            if ( is_wp_error( $pending_snapshot ) ) {
                return $pending_snapshot;
            }
            $pending = $pending_snapshot['value'];
            $pending_id = is_array( $pending ) && isset( $pending['connection_request_id'] )
                ? sanitize_text_field( (string) $pending['connection_request_id'] )
                : '';

            if ( '' === $pending_id || $pending_id !== sanitize_text_field( (string) $connection_request_id ) ) {
                return new WP_Error(
                    'morawp_pending_connection_changed',
                    __( 'MoraWP connection callback does not match the current connection attempt.', 'mora-ai' )
                );
            }

            $attempt_seq = is_array( $pending ) && isset( $pending['attempt_seq'] )
                ? absint( $pending['attempt_seq'] )
                : Morawp_Persistence::read_option_snapshot( Morawp_Connection_Service::ATTEMPT_SEQ_OPTION, 0 );
            if ( is_array( $attempt_seq ) ) {
                $attempt_seq = (int) $attempt_seq['value'];
            } elseif ( is_wp_error( $attempt_seq ) ) {
                return $attempt_seq;
            }

            if ( ! Morawp_Persistence::verify_lock( Morawp_Connection_State::STATE_LOCK, $lock ) ) {
                return Morawp_Persistence::concurrent_write_error();
            }

            // Published before the request is deleted, in the same locked step,
            // so a reader that takes no lock always sees the pending request or
            // this marker. Markers follow consumption order, so a later consumer
            // always wins. Never deleted; connection_completing() trusts only
            // the lock it names, which this callback already holds.
            set_transient( self::COMPLETING_TRANSIENT, sanitize_text_field( (string) $connection_request_id ), self::CALLBACK_LOCK_TTL );
            if ( ! empty( $pending['setup_mode'] ) ) {
                set_transient( self::COMPLETING_SETUP_TRANSIENT, array(
                    'setup_mode' => true, 'setup_starting' => true, 'setup_approval_pending' => false,
                    'connection_request_id' => $pending_id, 'user_id' => $pending['user_id'], 'token_ref' => $pending['token_ref'],
                    'created_at' => $pending['created_at'] ?? '', 'expires_at' => $pending['expires_at'] ?? '',
                ), self::CALLBACK_LOCK_TTL );
            }
            // A cooldown from before this handshake must not let the screen
            // stop before its first real sync of the new connection.
            delete_transient( self::AUTO_SYNC_COOLDOWN_TRANSIENT );
            $pending['attempt_seq'] = $attempt_seq;
            return Morawp_Connection_Mode::current()->admit_callback( $pending, $pending_snapshot, $lock );
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    /**
     * Restore a failed completion's pending attempt only into an empty
     * slot; a newer start must never be overwritten by the stale snapshot.
     */
    private static function restore_pending_connection( $pending ) {
        if ( ! is_array( $pending ) || empty( $pending ) ) {
            return true;
        }

        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }

        try {
            $current = Morawp_Persistence::read_option_snapshot( 'morawp_pending_connection', array() );
            if ( is_wp_error( $current ) ) {
                return $current;
            }

            $counter = Morawp_Persistence::read_option_snapshot( Morawp_Connection_Service::ATTEMPT_SEQ_OPTION, 0 );
            if ( is_wp_error( $counter ) ) {
                return $counter;
            }
            $settings = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
            if ( is_wp_error( $settings ) ) {
                return $settings;
            }
            $settings_value = is_array( $settings['value'] ) ? $settings['value'] : array();
            $current_seq = max(
                absint( $counter['value'] ),
                isset( $settings_value['connection_attempt_seq'] ) ? absint( $settings_value['connection_attempt_seq'] ) : 0
            );
            $pending_seq = isset( $pending['attempt_seq'] ) ? absint( $pending['attempt_seq'] ) : 0;
            if ( $pending_seq !== $current_seq ) {
                return true;
            }
            if ( $current['exists'] ) {
                return true;
            }

            return Morawp_Persistence::update_option_owned(
                $current,
                $pending,
                Morawp_Connection_State::STATE_LOCK,
                $lock
            );
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    public static function validate_connection_callback( $payload ) {
        $pending_snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_pending_connection', array() );
        if ( is_wp_error( $pending_snapshot ) ) {
            return $pending_snapshot;
        }
        $pending = $pending_snapshot['value'];

        $retry_until = $payload['retryUntil'] ?? null;
        if ( ! self::callback_window_is_live( $pending, $retry_until ) ) {
            return new WP_Error( 'morawp_callback_expired', __( 'MoraWP connection request expired. Start a new connection.', 'mora-ai' ), array( 'status' => 410 ) );
        }

        $connection_request_id = isset( $payload['connectionRequestId'] ) ? sanitize_text_field( $payload['connectionRequestId'] ) : '';
        $connection_code = isset( $payload['connectionCode'] ) ? sanitize_text_field( $payload['connectionCode'] ) : '';
        $connection_token = isset( $payload['connectionToken'] ) ? sanitize_text_field( $payload['connectionToken'] ) : '';
        $callback_signature = isset( $payload['callbackSignature'] ) ? sanitize_text_field( $payload['callbackSignature'] ) : '';
        $payload_gateway_url = isset( $payload['gatewayUrl'] ) ? Morawp_Gateway_Client::sanitize_gateway_url( $payload['gatewayUrl'] ) : '';
        $timestamp = isset( $payload['timestamp'] ) ? (int) $payload['timestamp'] : 0;
        $gateway_url = isset( $pending['gateway_url'] ) ? Morawp_Gateway_Client::sanitize_gateway_url( $pending['gateway_url'] ) : '';
        $pending_request_id = isset( $pending['connection_request_id'] ) ? sanitize_text_field( $pending['connection_request_id'] ) : '';
        $callback_secret = isset( $pending['callback_secret'] ) ? sanitize_text_field( $pending['callback_secret'] ) : '';
        $user_id = isset( $pending['user_id'] ) ? absint( $pending['user_id'] ) : 0;

        if ( empty( $connection_request_id ) || empty( $connection_code ) || empty( $connection_token ) || empty( $callback_signature ) || empty( $payload_gateway_url ) || $timestamp <= 0 ) {
            return new WP_Error( 'morawp_callback_invalid', __( 'MoraWP callback is missing connection values.', 'mora-ai' ), array( 'status' => 400 ) );
        }

        if ( abs( time() - $timestamp ) > 300 ) {
            return new WP_Error( 'morawp_callback_timeout', __( 'MoraWP connection callback timed out or is a replay attempt.', 'mora-ai' ), array( 'status' => 403 ) );
        }

        if ( empty( $pending_request_id ) || $pending_request_id !== $connection_request_id || empty( $gateway_url ) || $gateway_url !== $payload_gateway_url || empty( $callback_secret ) || empty( $user_id ) ) {
            return new WP_Error( 'morawp_callback_unexpected', __( 'MoraWP callback does not match the pending connection.', 'mora-ai' ), array( 'status' => 403 ) );
        }

        if ( ! Morawp_Gateway_Client::verify_callback_signature( $callback_secret, $callback_signature, $connection_request_id, $connection_code, $connection_token, $gateway_url, $timestamp, $retry_until ) ) {
            return new WP_Error( 'morawp_callback_forbidden', __( 'MoraWP callback signature is invalid.', 'mora-ai' ), array( 'status' => 403 ) );
        }

        return array(
            'pending' => $pending,
            'connection_request_id' => $connection_request_id,
            'connection_code' => $connection_code,
            'connection_token' => $connection_token,
            'gateway_url' => $gateway_url,
            'user_id' => $user_id,
        );
    }

    public static function complete_connection_from_callback( $payload ) {
        require_once __DIR__ . '/class-connection-mode.php';
        $validated = self::validate_connection_callback( $payload );

        if ( is_wp_error( $validated ) ) {
            return $validated;
        }

        $pending = $validated['pending'];
        $connection_request_id = $validated['connection_request_id'];
        $connection_code = $validated['connection_code'];
        $connection_token = $validated['connection_token'];
        $gateway_url = $validated['gateway_url'];
        $user_id = $validated['user_id'];

        // Owner-handle insert-only lock for the per-request completion
        // handshake; a live holder means this exact request is already
        // staging. The TTL covers the bounded claim and stage calls, and
        // this lock is independent of the state lock.
        $lock_name = self::callback_lock_name( $connection_request_id );
        $callback_lock = Morawp_Persistence::acquire_lock( $lock_name, self::CALLBACK_LOCK_TTL, 0 );

        if ( is_wp_error( $callback_lock ) ) {
            return new WP_Error( 'morawp_callback_in_progress', __( 'MoraWP connection callback is already being processed.', 'mora-ai' ) );
        }

        try {
            $mode = Morawp_Connection_Mode::current();
            $attempt = self::admit_pending_callback( $connection_request_id );
            if ( is_wp_error( $attempt ) ) {
                return $attempt;
            }

            $pending['attempt_seq'] = absint( $attempt['seq'] );
            $result = Morawp_Connection_Service::complete( $gateway_url, $connection_code, $connection_token, $user_id, $attempt );

            if ( is_wp_error( $result ) && $mode->should_restore_pending() ) {
                $restored = self::restore_pending_connection( $pending );
                if ( is_wp_error( $restored ) ) {
                    return $restored;
                }
            }
        } finally {
            Morawp_Persistence::release_lock( $lock_name, $callback_lock );
        }
        if ( ! is_wp_error( $result ) && ! empty( $pending['setup_mode'] ) && isset( $pending['token_ref'] ) ) {
            $cleanup = self::setup_links()::delete_setup_link( $pending['token_ref'] );
            if ( is_wp_error( $cleanup ) ) {
                // The next MoraWP screen load or intake retries local token cleanup.
                Morawp_Admin_Notices::queue( 'operation_failed', 'warning', self::setup_links()::setup_copy( 'setupLinkError' ), $user_id );
            }
        }
        return $result;
    }

    private static function callback_lock_name( $connection_request_id ) {
        return 'morawp_callback_lock_' . sanitize_key( $connection_request_id );
    }

    /**
     * True while the latest consumed request's handshake holds its lock. The
     * connect screen uses it for the moment between consuming the request
     * and saving settings, when nothing else names the handshake.
     */
    public static function connection_completing() {
        $request_id = get_transient( self::COMPLETING_TRANSIENT );
        return is_string( $request_id ) && '' !== $request_id && self::handshake_running( $request_id );
    }

    /**
     * True while the handshake that wrote these settings still holds its
     * lock. Its provisional settings must not be synced or shown as final
     * until it releases, or a sync racing the Gateway confirmation would tear
     * the new connection down. Asked of the settings' own request, so another
     * callback starting or ending in between cannot hide it.
     */
    public static function settings_handshake_running( $settings ) {
        $request_id = is_array( $settings ) && isset( $settings['connection_request_id'] )
            ? sanitize_text_field( (string) $settings['connection_request_id'] )
            : '';
        return '' !== $request_id && self::handshake_running( $request_id );
    }

    /** An unreadable lock counts as busy. */
    private static function handshake_running( $connection_request_id ) {
        $held = Morawp_Persistence::is_lock_held( self::callback_lock_name( $connection_request_id ), self::CALLBACK_LOCK_TTL );
        return is_wp_error( $held ) || $held;
    }

    private static function resolve_pending_connection_expires_at( $connection_request ) {
        $expires_at = '';

        if ( isset( $connection_request['expiresAt'] ) ) {
            $expires_at = sanitize_text_field( $connection_request['expiresAt'] );
        } elseif ( isset( $connection_request['expires_at'] ) ) {
            $expires_at = sanitize_text_field( $connection_request['expires_at'] );
        }

        if ( ! empty( $expires_at ) && false !== strtotime( $expires_at ) ) {
            return gmdate( 'c', strtotime( $expires_at ) );
        }

        return gmdate( 'c', time() + self::get_pending_connection_ttl() );
    }

    private static function callback_window_is_live( $pending, $retry_until ) {
        if ( null === $retry_until ) {
            return ! self::is_pending_connection_expired( $pending );
        }
        $expires_at = self::get_pending_connection_expires_at_timestamp( $pending );
        return false !== $expires_at
            && true === ( $pending['callback_retry_24h'] ?? false )
            && is_int( $retry_until )
            && $retry_until >= time()
            && $retry_until <= $expires_at + self::CALLBACK_RETRY_WINDOW_SECONDS;
    }

    private static function pending_callback_can_be_forgotten( $pending ) {
        if ( Morawp_Connection_Service::unapproved_candidate_expired( $pending ) ) {
            return true;
        }
        if ( ! empty( $pending['activation'] ) && empty( $pending['callback_secret'] ) ) {
            return false;
        }
        $expires_at = self::get_pending_connection_expires_at_timestamp( $pending );
        if ( false === $expires_at ) {
            return false;
        }
        // A firewall can block the first callback before PHP sees it. Keep the
        // secret until the latest possible approval-based deadline, but keep
        // approval and unsigned-deadline callbacks on the original clock.
        if ( true === ( $pending['callback_retry_24h'] ?? false ) ) {
            return $expires_at + self::CALLBACK_RETRY_WINDOW_SECONDS < time();
        }
        return $expires_at <= time();
    }

    private static function clear_expired_pending_connection() {
        // A cached read first: the snapshot reader drops the alloptions cache,
        // and this runs on every admin, AJAX and cron request.
        if ( ! self::pending_callback_can_be_forgotten( get_option( 'morawp_pending_connection', array() ) ) ) {
            return false;
        }

        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK, Morawp_Persistence::DEFAULT_LOCK_TTL_SECONDS, 0 );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }

        try {
            $pending = Morawp_Persistence::read_option_snapshot( 'morawp_pending_connection', array() );
            if ( is_wp_error( $pending ) ) {
                return $pending;
            }
            if ( ! self::pending_callback_can_be_forgotten( $pending['value'] ) ) {
                return false;
            }
            $value = $pending['value'];
            if ( ! empty( $value['activation'] ) && ! Morawp_Connection_Service::unapproved_candidate_expired( $value ) ) {
                // An already-clicked activation may still need to recover a lost confirmation.
                unset( $value['callback_secret'], $value['approval_url'], $value['signing_candidate'] );
                return Morawp_Persistence::update_option_owned( $pending, $value, Morawp_Connection_State::STATE_LOCK, $lock );
            }
            $deleted = Morawp_Persistence::delete_option_owned( $pending, Morawp_Connection_State::STATE_LOCK, $lock );
            if ( true === $deleted ) {
                set_transient( self::PENDING_EXPIRED_TRANSIENT, time(), HOUR_IN_SECONDS );
            }
            return $deleted;
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    public static function is_pending_connection_expired( $pending ) {
        $expires_at = self::get_pending_connection_expires_at_timestamp( $pending );

        return false !== $expires_at && $expires_at <= time();
    }

    public static function get_pending_connection_expires_at_timestamp( $pending ) {
        if ( ! is_array( $pending ) ) {
            return false;
        }

        if ( ! empty( $pending['expires_at'] ) ) {
            return strtotime( $pending['expires_at'] );
        }

        if ( ! empty( $pending['created_at'] ) ) {
            $created_at = strtotime( $pending['created_at'] );

            if ( false !== $created_at ) {
                return $created_at + self::get_pending_connection_ttl();
            }
        }

        return false;
    }

    private static function get_pending_connection_ttl() {
        return 15 * 60;
    }

    public static function disconnect_from_morawp() {
        return Morawp_Connection_State::clear();
    }

    public static function disconnect() {
        check_admin_referer( 'morawp_disconnect' );

        if ( ! Morawp_Capabilities::current_user_can_manage() ) {
            wp_die( esc_html__( 'You do not have permission to disconnect MoraWP.', 'mora-ai' ) );
        }

        $snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
        if ( is_wp_error( $snapshot ) ) {
            self::redirect_with_error( $snapshot->get_error_message() );
        }

        $settings = $snapshot['value'];
        $expected = Morawp_Connection_Service::sync_expectation( $settings );
        $secret_error = Morawp_Runtime_Secret_Storage::snapshot_error( $snapshot );
        if ( '' === $expected['connection_request_id'] ) {
            // Incomplete or already cleared settings have no binding ID to match.
            $expected['settings_raw'] = $snapshot['raw'];
        } elseif ( ! empty( $snapshot['runtime_secret_needs_migration'] ) ) {
            $migrated = Morawp_Persistence::read_option_value( 'morawp_settings', array() );
            if ( is_wp_error( $migrated ) ) {
                $secret_error = $migrated;
            } elseif ( Morawp_Connection_Service::response_matches_expected_for_state( $migrated, $expected ) ) {
                $settings = $migrated;
                $secret_error = null;
            }
        }

        $cleared = Morawp_Connection_State::clear( $expected, true );
        if ( is_wp_error( $cleared ) ) {
            self::redirect_with_error( $cleared->get_error_message() );
        }

        // Revocation and local cleanup must complete before waiting for Gateway.
        $notify = $secret_error ?: Morawp_Gateway_Client::notify_terminal_disconnect(
            2,
            $cleared['candidate'] ?? $settings,
            $cleared['previous'] ?? null
        );
        if ( Morawp_Runtime_Secret_Storage::keys_changed( $notify ) ) {
            // Expected here: without the secret MoraWP cannot be told, and the next connection replaces the old one.
            Morawp_Admin_Notices::queue( 'site_disconnected_keys_changed', 'success' );
        } elseif ( is_wp_error( $notify ) && ! Morawp_Gateway_Client::is_not_found_disconnect_error( $notify ) ) {
            Morawp_Admin_Notices::queue( 'site_disconnected_remote_notify_failed', 'warning', $notify->get_error_message() );
        } else {
            Morawp_Admin_Notices::queue( 'site_disconnected', 'success' );
        }

        wp_safe_redirect( admin_url( 'admin.php?page=morawp' ) );
        exit;
    }

    public static function reconnect() {
        require_once __DIR__ . '/class-signing-connection.php';
        $decision_id = Morawp_Connection_Identity::pending_decision();
        check_admin_referer( Morawp_Connection_Identity::reconnect_nonce_action( $decision_id ) );

        if ( ! Morawp_Capabilities::current_user_can_manage() ) {
            wp_die( esc_html__( 'You do not have permission to reconnect MoraWP.', 'mora-ai' ) );
        }

        $storage_ready = self::runtime_secret_storage_preflight();
        if ( is_wp_error( $storage_ready ) ) {
            self::redirect_with_error( $storage_ready->get_error_message() );
        }

        if ( $decision_id ) {
            require_once __DIR__ . '/class-signing-protocol.php';
            $transport = Morawp_Signing_Protocol::check_connection_start_transport();
            if ( is_wp_error( $transport ) ) {
                self::redirect_with_error( __( 'The connection could not start. Press Reconnect to finish connecting as a new website.', 'mora-ai' ) );
            }
            $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
            if ( is_wp_error( $lock ) ) {
                self::redirect_with_error( $lock->get_error_message() );
            }
            try {
                $approved = Morawp_Connection_Identity::approve_replacement_owned( $decision_id, $lock );
            } finally {
                Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
            }
            if ( is_wp_error( $approved ) ) {
                self::redirect_with_error( $approved->get_error_message() );
            }
            self::start_connection_approval( $approved['gateway_url'], get_current_user_id(), $approved['attempt_seq'], true );
        }

        // The degraded marker rewrites the whole settings array, so the
        // read-modify-write shares the connection-state lock; a concurrent
        // rollback or completion must not be overwritten by an old snapshot.
        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            self::redirect_with_error( $lock->get_error_message() );
        }

        $store_error = null;

        try {
            $settings_snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
            if ( is_wp_error( $settings_snapshot ) ) {
                $store_error = $settings_snapshot;
            } else {
                $secret_error = Morawp_Runtime_Secret_Storage::snapshot_error( $settings_snapshot );
                if ( is_wp_error( $secret_error ) ) {
                    $store_error = $secret_error;
                } else {
                    $settings = $settings_snapshot['value'];
                    $gateway_url = Morawp_Gateway_Client::get_reconnect_gateway_url( $settings );

                    if ( is_array( $settings ) ) {
                        $attempt_seq = Morawp_Connection_Service::advance_attempt_sequence( $lock );
                        if ( is_wp_error( $attempt_seq ) ) {
                            $store_error = $attempt_seq;
                        } else {
                            $settings_snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
                            if ( is_wp_error( $settings_snapshot ) ) {
                                $store_error = $settings_snapshot;
                            } else {
                                $secret_error = Morawp_Runtime_Secret_Storage::snapshot_error( $settings_snapshot );
                                if ( is_wp_error( $secret_error ) ) {
                                    $store_error = $secret_error;
                                } elseif ( ! Morawp_Signing_Connection::is_binding( $settings ) ) {
                                    $settings = $settings_snapshot['value'];
                                    $gateway_url = Morawp_Gateway_Client::get_reconnect_gateway_url( $settings );
                                    $settings['remote_status'] = 'degraded';
                                    $settings['remote_credential_state'] = 'invalid';
                                    $settings['remote_synced_at'] = gmdate( 'c' );

                                    $stored = Morawp_Persistence::update_option_owned(
                                        $settings_snapshot,
                                        $settings,
                                        Morawp_Connection_State::STATE_LOCK,
                                        $lock
                                    );
                                    if ( is_wp_error( $stored ) ) {
                                        $store_error = $stored;
                                    }
                                }
                            }
                        }
                    }
                }
            }
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }

        if ( is_wp_error( $store_error ) ) {
            self::redirect_with_error( $store_error->get_error_message() );
        }

        self::begin_connection_request( $gateway_url, get_current_user_id() );
    }

    public static function runtime_secret_storage_preflight() {
        require_once __DIR__ . '/class-connection-mode.php';
        $preflight = Morawp_Connection_Mode::current()->preflight();
        if ( is_wp_error( $preflight ) ) {
            return $preflight;
        }
        $bootstrap_error = Morawp_Runtime_Secret_Storage::bootstrap_error();
        if ( is_wp_error( $bootstrap_error ) ) {
            return $bootstrap_error;
        }

        $settings = Morawp_Persistence::read_option_value( 'morawp_settings', array() );
        if ( is_wp_error( $settings ) ) {
            return $settings;
        }

        $recovery = Morawp_Persistence::read_option_snapshot( Morawp_Connection_Service::RECOVERY_OPTION, array() );
        if ( is_wp_error( $recovery ) ) {
            return $recovery;
        }
        $recovery_error = Morawp_Runtime_Secret_Storage::snapshot_error( $recovery );
        if ( is_wp_error( $recovery_error ) ) {
            return $recovery_error;
        }

        return Morawp_Runtime_Secret_Storage::assert_crypto_available();
    }

    public static function sync_status() {
        check_admin_referer( 'morawp_sync_status' );

        if ( ! Morawp_Capabilities::current_user_can_manage() ) {
            wp_die( esc_html__( 'You do not have permission to sync MoraWP.', 'mora-ai' ) );
        }

        $result = self::refresh_connection( 15000 );
        $in_progress = $result['verificationPending'] || ! empty( $result['pendingConnection']['completing'] );
        if ( 'deferred' === $result['outcome'] ) {
            if ( ! $in_progress ) {
                Morawp_Admin_Notices::queue( 'operation_failed', 'warning', __( 'A connection check is already running. Check again in a moment.', 'mora-ai' ) );
            }
        } elseif ( 'failed' === $result['outcome'] ) {
            self::redirect_with_error( $result['errorMessage'] );
        } elseif ( ! empty( $result['noticeCode'] ) ) {
            if ( 'site_removed_from_morawp' !== $result['noticeCode'] ) {
                Morawp_Admin_Notices::queue( $result['noticeCode'], 'warning' );
            }
        } elseif ( ! $in_progress ) {
            $tone = 'success' === $result['status']['tone'] ? 'success' : 'warning';
            // A healthy check needs no detail: the screen shows when MoraWP last heard.
            Morawp_Admin_Notices::queue( 'status_refreshed', $tone, 'success' === $tone ? '' : $result['verificationMessage'] );
        }
        wp_safe_redirect( admin_url( 'admin.php?page=morawp' ) );
        exit;
    }

    /**
     * A sync cooldown names the connection it was set for, so a refresh of
     * one connection never holds back the first sync of its replacement.
     * Callers pass the identity their sync started with, not the current
     * one, so a sync that finishes after a replacement cannot speak for it.
     */
    public static function sync_cooldown_value( $connection_request_id, $fields = array() ) {
        return array_merge( array( 'request' => $connection_request_id ), $fields );
    }

    /** The cooldown, unless it was set for another connection. */
    public static function active_sync_cooldown() {
        $cooldown = get_transient( self::AUTO_SYNC_COOLDOWN_TRANSIENT );
        // A bare timestamp from before this release lapses within a minute.
        if ( ! is_array( $cooldown ) || ! array_key_exists( 'request', $cooldown ) ) {
            return $cooldown;
        }
        $current = self::current_connection_request_id();
        // Unreadable settings keep the cooldown: never sync on unknown state.
        return null === $current || $cooldown['request'] === $current ? $cooldown : false;
    }

    /**
     * Claim the next sync for the current connection: true when this caller
     * may sync now, false while a cooldown holds, or a WP_Error (including
     * morawp_lock_busy while another caller is claiming or syncing). The check
     * and cooldown write share one lock, so wp-admin and cron never both sync.
     */
    public static function claim_sync_cooldown() {
        $lock = Morawp_Persistence::acquire_lock( self::AUTO_SYNC_CLAIM_LOCK, Morawp_Persistence::DEFAULT_LOCK_TTL_SECONDS, self::AUTO_SYNC_CLAIM_WAIT_MILLISECONDS );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            Morawp_Persistence::forget_cached_transient( self::AUTO_SYNC_COOLDOWN_TRANSIENT );
            if ( self::active_sync_cooldown() ) {
                return false;
            }
            $stored = Morawp_Persistence::set_transient( self::AUTO_SYNC_COOLDOWN_TRANSIENT, self::sync_cooldown_value( self::current_connection_request_id() ), self::sync_cooldown_seconds() );
            return is_wp_error( $stored ) ? $stored : true;
        } finally {
            Morawp_Persistence::release_lock( self::AUTO_SYNC_CLAIM_LOCK, $lock );
        }
    }

    private static function sync_cooldown_seconds() {
        // Read the stored Gateway answer directly: this runs before the connection service loads.
        $settings = Morawp_Persistence::read_option_value( 'morawp_settings', array() );
        $verification = is_array( $settings ) && isset( $settings['remote_verification'] ) && is_array( $settings['remote_verification'] ) ? $settings['remote_verification'] : null;
        $pending = null !== $verification && ( true === ( $verification['pending'] ?? false )
            || 'checking' === ( $verification['state'] ?? null ) );
        $setup_pending = is_array( $settings ) && isset( $settings['remote_setup']['phase'] )
            && 'setting_up' === $settings['remote_setup']['phase'];
        return $pending || $setup_pending ? self::PENDING_SYNC_COOLDOWN_SECONDS : MINUTE_IN_SECONDS;
    }

    /** null when the settings cannot be read. */
    public static function current_connection_request_id() {
        $settings = Morawp_Persistence::read_option_value( 'morawp_settings', array() );
        if ( is_wp_error( $settings ) ) {
            return null;
        }
        return is_array( $settings ) && isset( $settings['connection_request_id'] )
            ? sanitize_text_field( (string) $settings['connection_request_id'] )
            : '';
    }

    /** Background refresh has the same fenced reconciliation as Check now. */
    public static function auto_sync_status() {
        check_ajax_referer( 'morawp_auto_sync_status', '_wpnonce' );
        if ( ! Morawp_Capabilities::current_user_can_manage() ) {
            wp_send_json_error( array( 'outcome' => 'failed', 'reason' => 'permission_denied', 'message' => __( 'Permission denied.', 'mora-ai' ) ), 403 );
            return;
        }
        $claim = self::claim_sync_cooldown();
        if ( false === $claim ) {
            wp_send_json_success( self::cooldown_refresh_result( self::active_sync_cooldown() ) );
            return;
        }
        if ( is_wp_error( $claim ) ) {
            if ( 'morawp_lock_busy' === $claim->get_error_code() ) {
                wp_send_json_success( array_merge( self::refresh_payload(), array( 'outcome' => 'deferred' ) ) );
                return;
            }
            wp_send_json_error( array( 'outcome' => 'failed', 'reason' => 'refresh_unavailable', 'message' => __( 'Could not schedule the status check. Please try again.', 'mora-ai' ) ), 503 );
            return;
        }
        wp_send_json_success( self::refresh_connection() );
    }

    private static function cooldown_refresh_result( $cooldown ) {
        $state = self::refresh_payload();
        if ( is_array( $cooldown ) && ! empty( $cooldown['failed'] ) ) {
            return self::refresh_failure_payload( $state, $cooldown['reason'], $cooldown['message'] );
        }
        if ( ! $state['connectionStateKnown'] ) {
            return self::refresh_failure( 'local_state_unavailable', null, null, $state );
        }
        $failed = ! empty( $state['refreshFailed'] );
        $outcome = $failed ? 'failed' : 'refreshed';
        if ( ! $state['connected'] ) {
            $outcome = 'disconnected';
        }
        return array_merge( $state, array(
            'outcome' => $outcome,
            'reason' => $failed ? 'gateway_refresh_failed' : null,
        ) );
    }

    /** Only presentation data leaves this admin boundary. */
    private static function refresh_payload() {
        $state = Morawp_Admin_Page::connection_state();
        $failed = ! empty( $state['settings']['remote_refresh_failed'] );
        unset( $state['settings'], $state['capabilities'] );
        $status_class = $state['connected'] ? 'is-degraded' : 'is-disconnected';
        if ( 'success' === $state['status']['tone'] ) {
            $status_class = 'is-connected';
        }
        return array_merge( $state, array(
            'refreshFailed' => $failed,
            'connected' => $state['connectionStateKnown'] ? $state['connected'] : null,
            'disconnected' => $state['connectionStateKnown'] && ! $state['connected'],
            'label' => $state['status']['label'],
            'statusClass' => $status_class,
        ) );
    }

    public static function refresh_connection( $wait_milliseconds = 0 ) {
        // The two-second setup cooldown can expire while Gateway is still answering.
        // Keep the claim lock for the request too, so cron and page polls never overlap.
        $lock = Morawp_Persistence::acquire_lock( self::AUTO_SYNC_CLAIM_LOCK, Morawp_Persistence::DEFAULT_LOCK_TTL_SECONDS, $wait_milliseconds );
        if ( is_wp_error( $lock ) ) {
            return 'morawp_lock_busy' === $lock->get_error_code()
                ? array_merge( self::refresh_payload(), array( 'outcome' => 'deferred' ) )
                : self::refresh_failure( 'refresh_unavailable', null, $lock );
        }
        try {
            return self::refresh_connection_owned();
        } finally {
            Morawp_Persistence::release_lock( self::AUTO_SYNC_CLAIM_LOCK, $lock );
        }
    }

    private static function refresh_connection_owned() {
        require_once __DIR__ . '/class-connection-mode.php';
        $snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
        if ( is_wp_error( $snapshot ) || ! is_array( $snapshot['value'] ) ) {
            return self::refresh_failure( 'local_state_unavailable', null, $snapshot );
        }
        $settings = $snapshot['value'];
        $expected = Morawp_Connection_Service::sync_expectation( $settings );
        $request_id = $expected['connection_request_id'];
        if ( empty( $settings['connected'] ) ) {
            return self::refresh_result( 'disconnected', $request_id );
        }
        if ( self::settings_handshake_running( $settings ) ) {
            // Gateway has not confirmed this connection yet; a sync now would
            // read as removed and clear it. Show the stored state, drop the
            // cooldown and ask for another check, so the first check after the
            // handshake lets go really syncs.
            delete_transient( self::AUTO_SYNC_COOLDOWN_TRANSIENT );
            return array_merge( self::refresh_payload(), array( 'outcome' => 'deferred', 'verificationPending' => true ) );
        }
        if ( ! Morawp_Connection_Mode::current()->matches_binding( $settings ) ) {
            return self::refresh_result( 'reconnect_required', $request_id );
        }
        $sync = Morawp_Signing_Gateway_Sync::notify_sync( $settings );
        if ( Morawp_Gateway_Client::is_connection_removed_error( $sync ) || Morawp_Gateway_Client::is_not_found_disconnect_error( $sync ) ) {
            $cleared = Morawp_Connection_Service::clear_removed_connection( $settings );
            if ( is_wp_error( $cleared ) ) {
                return self::refresh_failure( 'reconciliation_failed', $expected, $cleared );
            }
            return self::refresh_result( 'disconnected', $request_id, 'site_removed_from_morawp' );
        }
        if ( is_array( $sync ) && array_key_exists( 'identityAction', $sync ) ) {
            $identity = Morawp_Connection_Identity::apply_sync_action( $sync['identityAction'], $expected );
            if ( is_array( $identity ) && ! empty( $identity['ownerDecisionRequired'] ) ) {
                // This copy waits for the owner's choice; say so on the screen.
                $identity = Morawp_Connection_Service::record_copy_decision_pending( $expected );
            }
            return is_wp_error( $identity )
                ? self::refresh_failure( 'reconciliation_failed', $expected, $identity )
                : self::refresh_result( 'refreshed', $request_id );
        }
        if ( is_wp_error( $sync ) || ! is_array( $sync ) || ! isset( $sync['connected'] ) || ! is_bool( $sync['connected'] ) ) {
            return self::refresh_failure( 'gateway_refresh_failed', $expected, $sync );
        }
        if ( false === $sync['connected'] ) {
            $cleared = Morawp_Connection_State::surrender( $settings );
            if ( is_wp_error( $cleared ) ) {
                return self::refresh_failure( 'reconciliation_failed', $expected, $cleared );
            }
            return self::refresh_result( 'disconnected', $request_id, 'remote_site_disconnected' );
        }
        $applied = Morawp_Connection_Service::apply_runtime_sync( $sync, $expected );
        if ( is_wp_error( $applied ) ) {
            return self::refresh_failure( 'reconciliation_failed', $expected, $applied );
        }
        return self::refresh_result( 'refreshed', $request_id );
    }

    private static function refresh_result( $outcome, $connection_request_id, $notice_code = '' ) {
        $payload = self::refresh_payload();
        if ( ! $payload['connectionStateKnown'] ) {
            return self::refresh_failure( 'local_state_unavailable', null, null, $payload );
        }
        $notice = array();
        if ( $notice_code ) {
            $notice = array(
                'noticeCode' => $notice_code,
                'notice' => Morawp_Admin_Notices::refresh_notice( $notice_code ),
            );
        }
        Morawp_Persistence::set_transient( self::AUTO_SYNC_COOLDOWN_TRANSIENT, self::sync_cooldown_value( $connection_request_id ), self::sync_cooldown_seconds() );
        return array_merge( $payload, array( 'outcome' => $outcome ), $notice );
    }

    private static function sanitized_refresh_error( $error ) {
        $fallback = __( 'Could not refresh the connection status. Check now to try again.', 'mora-ai' );
        if ( ! is_wp_error( $error ) ) {
            return $fallback;
        }
        $message = sanitize_text_field( $error->get_error_message() );
        $message = preg_replace( '/\b(?:Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]+/i', '[redacted]', $message );
        $message = preg_replace( '/\b(authorization|(?:application[\s_-]*)?password|passwd|token|secret|api[\s_-]*key)\s*[:=]\s*(?:"[^"]*"|\x27[^\x27]*\x27|[^\s,;]+)/i', '$1: [redacted]', $message );
        $message = preg_replace( '~(https?://)[^/\s@]+@~i', '$1[redacted]@', $message );
        $message = preg_replace( '/\b[A-Za-z0-9_-]{32,}\b/', '[redacted]', $message );
        return is_string( $message ) && preg_match( '/^.{1,1024}/us', $message, $bounded ) ? $bounded[0] : $fallback;
    }

    private static function refresh_failure( $reason, $expected = null, $error = null, $payload = null ) {
        $stored = is_array( $expected ) ? Morawp_Connection_Service::record_refresh_failure( $expected ) : false;
        $payload = null === $payload ? self::refresh_payload() : $payload;
        if ( ! $payload['connectionStateKnown'] ) {
            $reason = 'local_state_unavailable';
        }
        $message = 'local_state_unavailable' === $reason
            ? __( 'Could not read the local connection status. Check now to try again.', 'mora-ai' )
            : self::sanitized_refresh_error( $error );
        if ( true !== $stored ) {
            // Keep an unrecordable failure visible while bounding Gateway retries.
            $request_id = is_array( $expected ) ? $expected['connection_request_id'] : null;
            Morawp_Persistence::set_transient( self::AUTO_SYNC_COOLDOWN_TRANSIENT, self::sync_cooldown_value( $request_id, array(
                'failed' => true,
                'reason' => $reason,
                'message' => $message,
            ) ), MINUTE_IN_SECONDS );
        }
        return self::refresh_failure_payload( $payload, $reason, $message );
    }

    private static function refresh_failure_payload( $payload, $reason, $message ) {
        if ( 'local_state_unavailable' === $reason ) {
            // A failed read is not evidence that the stored connection was cleared.
            $payload['connectionStateKnown'] = false;
            $payload['connected'] = null;
            $payload['disconnected'] = false;
        }
        return array_merge( $payload, array(
            'outcome' => 'failed',
            'errorMessage' => $message,
            'notice' => Morawp_Admin_Notices::refresh_notice( 'operation_failed', $message ),
            'reason' => $reason,
            'status' => array( 'label' => __( 'Verification failed', 'mora-ai' ), 'tone' => 'warning' ),
            'label' => __( 'Verification failed', 'mora-ai' ),
            'statusClass' => 'is-degraded',
            'verificationMessage' => 'local_state_unavailable' === $reason ? $message
                : __( 'Could not refresh the connection status. Check now to try again.', 'mora-ai' ),
        ) );
    }

    public static function redirect_with_error( $message ) {
        Morawp_Admin_Notices::queue( 'operation_failed', 'error', $message );
        wp_safe_redirect( admin_url( 'admin.php?page=morawp' ) );
        exit;
    }

    public static function redirect_to_approval_url( $approval_url, $gateway_url ) {
        $approval_host = wp_parse_url( $approval_url, PHP_URL_HOST );
        $approval_scheme = wp_parse_url( $approval_url, PHP_URL_SCHEME );
        $gateway_host = wp_parse_url( $gateway_url, PHP_URL_HOST );
        // Plain HTTP is only for local/development. Production, staging, and
        // every other environment must be refused before the approval redirect.
        $http_allowed = function_exists( 'wp_get_environment_type' )
            && in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
        $scheme_allowed = 'https' === $approval_scheme || ( $http_allowed && 'http' === $approval_scheme );

        if ( empty( $approval_host ) || empty( $gateway_host ) || ! $scheme_allowed ) {
            self::redirect_with_error( __( 'MoraWP sent back an approval link this website cannot open. Try again; if it keeps happening, contact MoraWP support.', 'mora-ai' ) );
        }

        $comparison_host = strtolower( $approval_host );
        $is_morawp_host = 'morawp.com' === $comparison_host || '.morawp.com' === substr( $comparison_host, -11 );

        if ( $comparison_host !== strtolower( $gateway_host ) && ! $is_morawp_host ) {
            self::redirect_with_error( __( 'MoraWP sent back an approval link for an unexpected address, so this website did not open it. Try again; if it keeps happening, contact MoraWP support.', 'mora-ai' ) );
        }

        $allowed_redirect_host = static function ( $hosts ) use ( $approval_host ) {
            $hosts[] = $approval_host;
            return array_values( array_unique( $hosts ) );
        };

        add_filter( 'allowed_redirect_hosts', $allowed_redirect_host );
        wp_safe_redirect( $approval_url );
        remove_filter( 'allowed_redirect_hosts', $allowed_redirect_host );
    }

}
