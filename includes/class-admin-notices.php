<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Morawp_Admin_Notices {
    const QUEUE_META_KEY = '_morawp_admin_notices';
    const DISMISSED_META_KEY = '_morawp_dismissed_notices';

    public static function init() {
        add_action( 'admin_notices', array( __CLASS__, 'render_notices' ) );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
        add_action( 'wp_ajax_morawp_dismiss_admin_notice', array( __CLASS__, 'dismiss_notice' ) );
    }

    public static function queue( $code, $type = 'success', $detail = '', $user_id = 0 ) {
        $user_id = $user_id > 0 ? absint( $user_id ) : get_current_user_id();
        if ( $user_id <= 0 ) {
            return false;
        }

        $queued = Morawp_Persistence::with_shared_lock( 'morawp_admin_notices_' . $user_id, static function () use ( $user_id, $code, $type, $detail ) {
            // User metadata may have been cached before another request queued a notice.
            wp_cache_delete( $user_id, 'user_meta' );
            $notices = get_user_meta( $user_id, self::QUEUE_META_KEY, true );
            $notices = is_array( $notices ) ? $notices : array();
            $notices[] = array(
                'id' => 'queued-' . wp_generate_uuid4(),
                'code' => sanitize_key( $code ),
                'type' => self::sanitize_notice_type( $type ),
                'detail' => sanitize_text_field( $detail ),
            );

            return update_user_meta( $user_id, self::QUEUE_META_KEY, array_slice( $notices, -10 ) );
        } );
        return is_wp_error( $queued ) ? false : $queued;
    }

    /** Share manual refresh explanations with the inline AJAX presentation. */
    public static function refresh_notice( $code, $detail = '' ) {
        if ( ! in_array( $code, array( 'site_removed_from_morawp', 'connection_attempt_rolled_back', 'remote_site_disconnected', 'operation_failed' ), true ) ) {
            return null;
        }
        $message = self::message_for_code( $code, $detail );
        return array(
            'id' => 'refresh-' . $code,
            'fingerprint' => hash( 'sha256', $code . ':' . $message ),
            'message' => $message,
            'type' => 'operation_failed' === $code ? 'error' : 'warning',
            'dismissible' => true,
            'persist_dismissal' => false,
        );
    }

    public static function render_notices() {
        if ( ! Morawp_Capabilities::current_user_can_manage() ) {
            return;
        }

        if ( ! self::is_notice_screen() ) {
            return;
        }

        self::render_visible_notices();
    }

    public static function consume_page_notices() {
        if ( ! Morawp_Capabilities::current_user_can_manage() ) {
            return array();
        }

        $notices = array_values(
            array_filter(
                self::consume_visible_notices(),
                static function ( $notice ) {
                    return 'plugin-connect-required' !== $notice['id'];
                }
            )
        );
        return $notices;
    }

    private static function consume_visible_notices() {
        $user_id = get_current_user_id();
        $notices = Morawp_Persistence::with_shared_lock( 'morawp_admin_notices_' . $user_id, static function () use ( $user_id ) {
            wp_cache_delete( $user_id, 'user_meta' );
            $visible = self::get_visible_notices();
            delete_user_meta( $user_id, self::QUEUE_META_KEY );
            return $visible;
        } );
        return is_wp_error( $notices ) ? array() : $notices;
    }

    private static function render_visible_notices() {
        $notices = self::consume_visible_notices();
        foreach ( $notices as $notice ) {
            $classes = array( 'notice', 'notice-' . $notice['type'], 'morawp-notice' );
            if ( ! empty( $notice['dismissible'] ) ) {
                $classes[] = 'is-dismissible';
            }
            if ( ! empty( $notice['mark'] ) ) {
                $classes[] = 'morawp-notice--mark';
            }
            ?>
            <div class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>" dir="<?php echo esc_attr( Morawp_Admin_Page::copy_direction() ); ?>"<?php if ( ! empty( $notice['persist_dismissal'] ) ) : ?> data-morawp-notice-id="<?php echo esc_attr( $notice['id'] ); ?>" data-morawp-notice-fingerprint="<?php echo esc_attr( $notice['fingerprint'] ); ?>"<?php endif; ?>>
                <?php if ( ! empty( $notice['mark'] ) ) : ?>
                    <span class="morawp-notice__tile" aria-hidden="true"><span class="morawp-notice__indicator" style="--morawp-notice-icon: url(<?php echo esc_attr( Morawp_Admin::MENU_ICON ); ?>)"></span></span>
                <?php else : ?>
                    <span class="morawp-notice__indicator" aria-hidden="true"></span>
                <?php endif; ?>
                <div class="morawp-notice__body">
                    <div class="morawp-notice__text">
                        <?php if ( ! empty( $notice['title'] ) ) : ?>
                            <p class="morawp-notice__title"><?php echo esc_html( $notice['title'] ); ?></p>
                        <?php endif; ?>
                        <p class="morawp-notice__message"><?php echo esc_html( $notice['message'] ); ?></p>
                    </div>
                    <?php if ( ! empty( $notice['action']['url'] ) && ! empty( $notice['action']['label'] ) ) : ?>
                        <button class="morawp-notice__action" type="button" data-morawp-url="<?php echo esc_url( $notice['action']['url'] ); ?>"><?php echo esc_html( $notice['action']['label'] ); ?></button>
                    <?php endif; ?>
                </div>
            </div>
            <?php
        }
    }

    public static function enqueue_assets() {
        if ( ! self::is_notice_screen() || ! Morawp_Capabilities::current_user_can_manage() || empty( self::get_visible_notices() ) ) {
            return;
        }

        wp_enqueue_style(
            'morawp-admin-notices',
            MORAWP_URL . 'assets/admin-notices.css',
            array(),
            MORAWP_VERSION
        );

        wp_enqueue_script(
            'morawp-admin-notices',
            MORAWP_URL . 'assets/admin-notices.js',
            array(),
            MORAWP_VERSION,
            true
        );
        wp_localize_script(
            'morawp-admin-notices',
            'morawpNotices',
            array(
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'action' => 'morawp_dismiss_admin_notice',
                'nonce' => wp_create_nonce( 'morawp_dismiss_admin_notice' ),
            )
        );
    }

    public static function dismiss_notice() {
        check_ajax_referer( 'morawp_dismiss_admin_notice', 'nonce' );

        if ( ! Morawp_Capabilities::current_user_can_manage() ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to dismiss this notice.', 'mora-ai' ) ), 403 );
        }

        $notice_id = isset( $_POST['notice_id'] ) && is_string( $_POST['notice_id'] ) ? sanitize_key( wp_unslash( $_POST['notice_id'] ) ) : '';
        $fingerprint = isset( $_POST['fingerprint'] ) && is_string( $_POST['fingerprint'] ) ? sanitize_text_field( wp_unslash( $_POST['fingerprint'] ) ) : '';

        if ( '' === $notice_id || ! preg_match( '/\A[a-f0-9]{64}\z/', $fingerprint ) ) {
            wp_send_json_error( array( 'message' => __( 'The notice could not be dismissed.', 'mora-ai' ) ), 400 );
        }

        $notice = null;
        foreach ( array( self::get_reconnect_notice(), self::connect_required_notice() ) as $candidate ) {
            if ( null !== $candidate && $candidate['id'] === $notice_id ) {
                $notice = $candidate;
            }
        }
        if ( null === $notice || ! hash_equals( $notice['fingerprint'], $fingerprint ) ) {
            wp_send_json_error( array( 'message' => __( 'The notice is no longer current.', 'mora-ai' ) ), 409 );
        }

        $dismissed = get_user_meta( get_current_user_id(), self::DISMISSED_META_KEY, true );
        $dismissed = is_array( $dismissed ) ? $dismissed : array();
        $dismissed[ $notice_id ] = array(
            'fingerprint' => $fingerprint,
            'dismissed_at' => time(),
        );
        update_user_meta( get_current_user_id(), self::DISMISSED_META_KEY, $dismissed );

        wp_send_json_success();
    }

    private static function get_visible_notices() {
        $notices = array();
        $queued = get_user_meta( get_current_user_id(), self::QUEUE_META_KEY, true );

        foreach ( is_array( $queued ) ? $queued : array() as $notice ) {
            if ( ! is_array( $notice ) || empty( $notice['code'] ) ) {
                continue;
            }

            $detail = isset( $notice['detail'] ) ? sanitize_text_field( $notice['detail'] ) : '';
            $failed = 'operation_failed' === sanitize_key( $notice['code'] ) && '' !== $detail;
            $notices[] = array(
                'id' => isset( $notice['id'] ) ? sanitize_key( $notice['id'] ) : 'queued',
                'type' => self::sanitize_notice_type( isset( $notice['type'] ) ? $notice['type'] : 'info' ),
                'message' => self::message_for_code( $notice['code'], $detail ),
                // The MoraWP screen shows a failure as its reason alone, on one line.
                'detail' => $failed ? $detail : '',
                'dismissible' => true,
                'persist_dismissal' => false,
                'fingerprint' => hash( 'sha256', wp_json_encode( $notice ) ),
            );
        }

        $secret_storage = self::get_secret_storage_notice();
        if ( null !== $secret_storage ) {
            $notices[] = $secret_storage;
        } else {
            $reconnect = self::get_reconnect_notice();
            if ( null !== $reconnect && ! self::is_notice_dismissed( $reconnect['id'], $reconnect['fingerprint'] ) ) {
                $notices[] = $reconnect;
            }

            $connect_required = self::get_connect_required_notice();
            if ( null !== $connect_required && ! self::is_notice_dismissed( $connect_required['id'], $connect_required['fingerprint'] ) ) {
                $notices[] = $connect_required;
            }
        }

        return $notices;
    }

    /**
     * Connection setup belongs on the plugin-management screen only.
     */
    private static function get_connect_required_notice() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! is_object( $screen ) || 'toplevel_page_morawp' !== ( $screen->id ?? '' ) ) {
            return null;
        }
        return self::connect_required_notice();
    }

    /** The notice itself, without the screen rule, so its dismissal can be checked from AJAX. */
    private static function connect_required_notice() {
        $settings = Morawp_Persistence::read_option_value( 'morawp_settings', array() );
        if ( is_wp_error( $settings ) ) {
            return null;
        }
        if ( is_array( $settings ) && ! empty( $settings['connected'] ) ) {
            return null;
        }

        return array(
            'id' => 'plugin-connect-required',
            'type' => 'info',
            // An invitation, not a problem: it carries the MoraWP mark instead of a warning.
            'mark' => true,
            'title' => __( 'Connect your AI agent to this website', 'mora-ai' ),
            'message' => __( 'Claude, ChatGPT or Cursor can then work on it, and you choose what it may do.', 'mora-ai' ),
            'dismissible' => true,
            'persist_dismissal' => true,
            'fingerprint' => hash( 'sha256', 'plugin-connect-required:v1' ),
            'action' => array(
                'label' => __( 'Connect to MoraWP', 'mora-ai' ),
                'url' => admin_url( 'admin.php?page=morawp' ),
            ),
        );
    }

    private static function get_reconnect_notice() {
        require_once __DIR__ . '/class-connection-mode.php';
        $settings = Morawp_Persistence::read_option_value( 'morawp_settings', array() );
        if ( is_wp_error( $settings ) ) {
            return null;
        }
        if ( ! is_array( $settings ) || empty( $settings['connected'] ) ) {
            return null;
        }

        $remote_status = isset( $settings['remote_status'] ) ? sanitize_key( $settings['remote_status'] ) : '';
        if ( ! Morawp_Connection_Service::requires_reconnect( $settings ) ) {
            return null;
        }

        $fingerprint = hash(
            'sha256',
            wp_json_encode(
                array(
                    'runtime_secret' => ! empty( $settings['runtime_secret'] ),
                    'remote_status' => $remote_status,
                    'remote_credential_state' => isset( $settings['remote_credential_state'] ) ? sanitize_key( $settings['remote_credential_state'] ) : '',
                )
            )
        );

        return array(
            'id' => 'plugin-reconnect-required',
            'type' => 'warning',
            'message' => Morawp_Connection_Mode::current()->reconnect_notice(),
            'dismissible' => true,
            'persist_dismissal' => true,
            'fingerprint' => $fingerprint,
        );
    }

    private static function get_secret_storage_notice() {
        $settings = Morawp_Persistence::read_option_value( 'morawp_settings', array() );
        $recovery = Morawp_Persistence::read_option_value( Morawp_Connection_Service::RECOVERY_OPTION, array() );
        $migration_error = class_exists( 'Morawp_Plugin' )
            ? ( Morawp_Plugin::runtime_secret_migration_error() ?: Morawp_Plugin::storage_migration_error() )
            : null;
        $crypto_ready = Morawp_Runtime_Secret_Storage::assert_crypto_available();
        $errors = array_values( array_filter( array( $settings, $recovery, $crypto_ready, $migration_error ), 'is_wp_error' ) );
        if ( empty( $errors ) ) {
            return null;
        }

        $migration_required = ( is_wp_error( $settings ) && 'morawp_runtime_secret_migration_required' === $settings->get_error_code() )
            || ( is_wp_error( $recovery ) && 'morawp_runtime_secret_migration_required' === $recovery->get_error_code() );
        $message = $migration_required
            ? __( 'Mora AI is securing the saved connection. Refresh this page and try again.', 'mora-ai' )
            : Morawp_Runtime_Secret_Storage::describe_unavailable( $errors[0] );

        return array(
            'id' => 'plugin-runtime-secret-unavailable',
            'type' => 'error',
            'message' => $message,
            'dismissible' => false,
            'persist_dismissal' => false,
            'action' => array(
                'label' => __( 'Open Mora AI', 'mora-ai' ),
                'url' => admin_url( 'admin.php?page=morawp' ),
            ),
        );
    }

    private static function is_notice_dismissed( $notice_id, $fingerprint ) {
        $dismissed = get_user_meta( get_current_user_id(), self::DISMISSED_META_KEY, true );

        return is_array( $dismissed )
            && isset( $dismissed[ $notice_id ]['fingerprint'] )
            && hash_equals( $fingerprint, (string) $dismissed[ $notice_id ]['fingerprint'] );
    }

    private static function message_for_code( $code, $detail ) {
        switch ( sanitize_key( $code ) ) {
            case 'site_disconnected':
                return __( 'Website disconnected and removed from your MoraWP Workspace.', 'mora-ai' );
            case 'site_disconnected_keys_changed':
                return __( 'This website was disconnected here. Connect it again: the new connection replaces the old one in MoraWP.', 'mora-ai' );
            case 'site_disconnected_remote_notify_failed':
                return __( 'This website was disconnected here, but MoraWP could not be reached. MoraWP removes it from your Workspace once it stops hearing from the plugin.', 'mora-ai' );
            case 'site_removed_from_morawp':
                return __( 'This website was removed from its MoraWP Workspace, so the connection here was cleared. Connect it again to use it with MoraWP.', 'mora-ai' );
            case 'connection_attempt_rolled_back':
                return __( 'The new MoraWP connection could not be finalized. The previous working connection was restored.', 'mora-ai' );
            case 'remote_site_disconnected':
                return __( 'MoraWP reports this site is disconnected. Local plugin state was cleared.', 'mora-ai' );
            case 'connection_request_cancel_notify_failed':
                return __( 'The request was cancelled in WordPress, but MoraWP could not confirm the cancellation.', 'mora-ai' );

            case 'connection_request_cancelled':
                return __( 'Connection request cancelled. If someone still approves it in MoraWP, it will not connect this website. Press Connect when you are ready to try again.', 'mora-ai' );
            case 'status_refreshed':
                return '' !== $detail ? sanitize_text_field( $detail ) : __( 'MoraWP status refreshed.', 'mora-ai' );
            case 'operation_failed':
                return sprintf(
                    /* translators: %s: sanitized error detail returned by MoraWP Gateway or WordPress. */
                    __( 'Mora AI could not complete the request: %s', 'mora-ai' ),
                    sanitize_text_field( $detail )
                );
            default:
                return __( 'Mora AI completed the request.', 'mora-ai' );
        }
    }

    private static function sanitize_notice_type( $type ) {
        $type = sanitize_key( $type );
        return in_array( $type, array( 'error', 'warning', 'success', 'info' ), true ) ? $type : 'info';
    }

    private static function is_notice_screen() {
        if ( ! function_exists( 'get_current_screen' ) ) {
            return false;
        }

        $screen = get_current_screen();
        if ( ! is_object( $screen ) || ! isset( $screen->id ) ) {
            return false;
        }

        return 'toplevel_page_morawp' === $screen->id;
    }
}
