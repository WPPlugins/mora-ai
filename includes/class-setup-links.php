<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Morawp_Setup_Links {
    const SETUP_LINKS_OPTION = 'morawp_setup_links';
    const SETUP_LINK_TTL = 35 * 60;
    const TOKEN_PATTERN = 'mws_[A-Za-z0-9_-]{43}';
    const TOKEN_PURPOSE = 'website-setup-token';

    /** Only the browser reads the fragment; PHP never interpolates a setup token. */
    public static function enqueue_setup_login_script() {
        // The script acts only when login returns to the MoraWP screen, so every
        // other login page stays free of a marker that names the plugin.
        if ( ! self::login_returns_to_morawp() ) {
            return;
        }
        wp_register_script( 'morawp-setup-login', false, array(), MORAWP_VERSION, true );
        wp_enqueue_script( 'morawp-setup-login' );
        $script = <<<'JS'
(function () {
    function carrySetupLink() {
        try {
            var params = new URLSearchParams(window.location.hash.slice(1));
            var tokens = params.getAll('morawp_setup');
            if (tokens.length !== 1) return;
            var match = tokens[0].match(new RegExp(MORAWP_SETUP_TOKEN_PATTERN));
            if (!match || match[0] !== tokens[0]) return;
            var expected = new URL(MORAWP_SETUP_ADMIN_URL);
            var queryRedirect = new URL(window.location.href).searchParams.get('redirect_to');
            var form = document.getElementById('loginform');
            var input = form && form.querySelector('input[name="redirect_to"]');
            if (!queryRedirect || !input || !input.value) return;
            var queryTarget = new URL(queryRedirect, window.location.href);
            var formTarget = new URL(input.value, window.location.href);
            function isMoraWP(target) {
                return target.origin === expected.origin && target.pathname === expected.pathname &&
                    target.searchParams.getAll('page').length === 1 && target.searchParams.get('page') === 'morawp';
            }
            if (!isMoraWP(queryTarget) || !isMoraWP(formTarget)) return;
            window.sessionStorage.setItem('morawp_setup_token', tokens[0]);
        } catch (error) { /* Invalid addresses or unavailable storage leave login unchanged. */ }
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', carrySetupLink);
    else carrySetupLink();
})();
JS;
        $script = str_replace(
            array( 'MORAWP_SETUP_ADMIN_URL', 'MORAWP_SETUP_TOKEN_PATTERN' ),
            array( wp_json_encode( admin_url( 'admin.php?page=morawp' ) ), wp_json_encode( self::TOKEN_PATTERN ) ),
            $script
        );
        wp_add_inline_script( 'morawp-setup-login', $script );
    }

    private static function login_returns_to_morawp() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: decides whether this login page needs the setup script.
        $redirect = isset( $_GET['redirect_to'] ) && is_string( $_GET['redirect_to'] ) ? sanitize_url( wp_unslash( $_GET['redirect_to'] ) ) : '';
        $query = (string) wp_parse_url( $redirect, PHP_URL_QUERY );
        parse_str( $query, $params );
        return isset( $params['page'] ) && 'morawp' === $params['page'];
    }

    private static function valid_setup_token( $token ) {
        return is_string( $token ) && 1 === preg_match( '/\A' . self::TOKEN_PATTERN . '\z/D', $token );
    }

    private static function setup_token_ref() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- This strictly validated selector chooses the tokenRef-bound nonce checked by each caller.
        $ref = isset( $_POST['token_ref'] ) && is_string( $_POST['token_ref'] ) ? sanitize_text_field( wp_unslash( $_POST['token_ref'] ) ) : '';
        return 1 === preg_match( '/^[a-f0-9]{16}$/D', $ref ) ? $ref : '';
    }

    private static function setup_token_ref_for( $token ) {
        return substr( hash( 'sha256', $token ), 0, 16 );
    }

    /** Reads project live entries without taking the connection-state lock or saving cleanup. */
    private static function setup_links_snapshot() {
        $snapshot = Morawp_Persistence::read_option_snapshot( self::SETUP_LINKS_OPTION, array() );
        if ( is_wp_error( $snapshot ) ) {
            return $snapshot;
        }
        $pending = self::setup_retention_pending();
        if ( is_wp_error( $pending ) ) {
            return $pending;
        }
        return array( 'snapshot' => $snapshot, 'links' => self::prune_setup_links( $snapshot['value'], $pending ) );
    }

    /** Recheck after locking so a writer never overwrites another request's links. */
    private static function with_setup_links( $change ) {
        $before = self::setup_links_snapshot();
        if ( is_wp_error( $before ) ) {
            return $before;
        }
        $changed = $change( $before['links'] );
        if ( is_wp_error( $changed ) || $before['snapshot']['value'] === $before['links'] ) {
            return $changed;
        }
        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            $current = self::setup_links_snapshot();
            if ( is_wp_error( $current ) ) {
                return $current;
            }
            $changed = $change( $current['links'] );
            if ( is_wp_error( $changed ) ) {
                return $changed;
            }
            if ( $current['snapshot']['value'] !== $current['links'] ) {
                $saved = empty( $current['links'] )
                    ? Morawp_Persistence::delete_option_owned( $current['snapshot'], Morawp_Connection_State::STATE_LOCK, $lock )
                    : Morawp_Persistence::update_option_owned( $current['snapshot'], $current['links'], Morawp_Connection_State::STATE_LOCK, $lock );
                if ( is_wp_error( $saved ) ) {
                    return $saved;
                }
            }
            return $changed;
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    /** Cleanup runs before the MoraWP screen renders, separate from the bootstrap's read projection. */
    public static function cleanup_setup_links() {
        $cleared = self::with_setup_links( static function ( &$links ) {
            $settings = Morawp_Persistence::read_option_value( 'morawp_settings', array() );
            if ( is_wp_error( $settings ) ) {
                return $settings;
            }
            if ( empty( $settings['connected'] ) || 'staged' === ( $settings['remote_credential_state'] ?? '' ) || Morawp_Admin::connection_completing() ) {
                return false;
            }
            $had_links = ! empty( $links );
            $links = array();
            return $had_links;
        } );
        if ( true === $cleared ) {
            Morawp_Admin_Notices::queue( 'operation_failed', 'info', self::setup_copy( 'setupLinkAlreadyConnected' ) );
        }
        return $cleared;
    }

    private static function setup_retention_pending() {
        $pending = Morawp_Persistence::read_option_value( 'morawp_pending_connection', array() );
        if ( is_wp_error( $pending ) ) {
            return $pending;
        }
        return empty( $pending ) && Morawp_Admin::connection_completing()
            ? get_transient( Morawp_Admin::COMPLETING_SETUP_TRANSIENT )
            : $pending;
    }

    private static function open_setup_token( $entry ) {
        if ( ! is_array( $entry ) || ! is_string( $entry['token'] ?? null ) ) {
            return null;
        }
        $token = Morawp_Secret_Box::open( $entry['token'], self::TOKEN_PURPOSE );
        return self::valid_setup_token( $token ) ? $token : null;
    }

    private static function prune_setup_links( $stored, $pending ) {
        $links = array();
        $now = time();
        $request_deadline = Morawp_Admin::get_pending_connection_expires_at_timestamp( $pending );
        foreach ( is_array( $stored ) ? $stored : array() as $user_id => $entries ) {
            if ( ! ctype_digit( (string) $user_id ) || (int) $user_id < 1 || ! is_array( $entries ) ) {
                continue;
            }
            // Only this attempt's owner/ref gets the request window and one minute of cleanup grace.
            $pinned_ref = ! empty( $pending['setup_mode'] ) && (int) ( $pending['user_id'] ?? 0 ) === (int) $user_id
                && false !== $request_deadline && $request_deadline + MINUTE_IN_SECONDS > $now ? (string) ( $pending['token_ref'] ?? '' ) : '';
            foreach ( $entries as $ref => $entry ) {
                $token = self::open_setup_token( $entry );
                if ( null === $token || ! isset( $entry['storedAt'] ) || ! is_int( $entry['storedAt'] )
                    || ( $entry['storedAt'] <= $now - self::SETUP_LINK_TTL && (string) $ref !== $pinned_ref ) || $entry['storedAt'] > $now
                    || self::setup_token_ref_for( $token ) !== (string) $ref ) {
                        continue;
                    }
                $links[ $user_id ][ $ref ] = array( 'token' => $entry['token'], 'storedAt' => $entry['storedAt'], 'previewConsent' => true === ( $entry['previewConsent'] ?? false ) );
            }
            if ( isset( $links[ $user_id ] ) ) {
                uasort( $links[ $user_id ], static function ( $left, $right ) {
                    return $left['storedAt'] <=> $right['storedAt'];
                } );
                $pinned_entry = $links[ $user_id ][ $pinned_ref ] ?? null;
                $links[ $user_id ] = array_slice( $links[ $user_id ], -3, null, true );
                // A fourth link must not evict the only token that can recover the live attempt.
                if ( null !== $pinned_entry && ! isset( $links[ $user_id ][ $pinned_ref ] ) ) {
                    unset( $links[ $user_id ][ array_key_first( $links[ $user_id ] ) ] );
                    $links[ $user_id ] = array( $pinned_ref => $pinned_entry ) + $links[ $user_id ];
                }
            }
        }
        return $links;
    }

    private static function stored_setup_link( $ref = '' ) {
        $current = self::setup_links_snapshot();
        if ( is_wp_error( $current ) ) {
            return $current;
        }
        $entries = $current['links'][ get_current_user_id() ] ?? array();
        if ( empty( $entries ) || ( '' !== $ref && ! isset( $entries[ $ref ] ) ) ) {
            return null;
        }
        $selected_ref = '' === $ref ? (string) array_key_last( $entries ) : $ref;
        $entry = $entries[ $selected_ref ];
        $entry['token'] = self::open_setup_token( $entry );
        if ( null === $entry['token'] ) {
            return null;
        }
        return '' === $ref ? array( 'tokenRef' => $selected_ref, 'entry' => $entry ) : $entry;
    }

    /** A consumed token is unusable for every administrator who carried that same link. */
    public static function delete_setup_link( $ref, $user_id = null ) {
        return self::with_setup_links( static function ( &$links ) use ( $ref, $user_id ) {
            foreach ( $links as $owner => $entries ) {
                if ( null !== $user_id && (int) $owner !== (int) $user_id ) {
                    continue;
                }
                unset( $links[ $owner ][ $ref ] );
                if ( empty( $links[ $owner ] ) ) {
                    unset( $links[ $owner ] );
                }
            }
            return true;
        } );
    }

    private static function setup_nonces( $ref ) {
        return array(
            'connect' => wp_create_nonce( 'morawp_setup_connect_' . $ref ),
            'decline' => wp_create_nonce( 'morawp_setup_decline_' . $ref ),
            'dismiss' => wp_create_nonce( 'morawp_setup_dismiss_' . $ref ),
        );
    }

    public static function setup_intake() {
        check_ajax_referer( 'morawp_setup_intake', '_wpnonce' );
        if ( ! Morawp_Capabilities::current_user_can_manage() ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied.', 'mora-ai' ) ), 403 );
            return;
        }
        $consent = isset( $_POST['preview_consent'] ) && is_string( $_POST['preview_consent'] ) ? sanitize_text_field( wp_unslash( $_POST['preview_consent'] ) ) : '';
        if ( 'continue' !== $consent ) {
            wp_send_json_error( array( 'code' => 'morawp_setup_consent_required', 'message' => self::setup_copy( 'setupLinkConsentBody' ) ), 403 );
            return;
        }
        // Validate the original, unslashed bytes: sanitizing must not turn an invalid token into a valid one.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict byte validation precedes sanitize_text_field() below; nonce and capability were checked above.
        $token = isset( $_POST['setupToken'] ) && is_string( $_POST['setupToken'] ) ? wp_unslash( $_POST['setupToken'] ) : '';
        if ( ! self::valid_setup_token( $token ) ) {
            wp_send_json_error( array( 'code' => 'morawp_setup_invalid_token', 'message' => self::setup_copy( 'setupLinkInvalid' ) ), 400 );
            return;
        }
        $token = sanitize_text_field( $token );
        $ref = self::setup_token_ref_for( $token );
        $user_id = get_current_user_id();
        $sealed = Morawp_Secret_Box::seal( $token, self::TOKEN_PURPOSE );
        $saved = is_wp_error( $sealed ) ? $sealed : self::with_setup_links( static function ( &$links ) use ( $user_id, $ref, $sealed ) {
            // Reopening a link does not extend its local retention deadline.
            $entry = $links[ $user_id ][ $ref ] ?? array( 'token' => $sealed, 'storedAt' => time() );
            unset( $links[ $user_id ][ $ref ] );
            $entry['previewConsent'] = true;
            $links[ $user_id ][ $ref ] = $entry;
            $pending = self::setup_retention_pending();
            if ( is_wp_error( $pending ) ) {
                return $pending;
            }
            $links = self::prune_setup_links( $links, $pending );
            return true;
        } );
        if ( ! is_wp_error( $saved ) ) {
            $saved = self::cleanup_setup_links();
        }
        if ( is_wp_error( $saved ) ) {
            wp_send_json_error( array( 'code' => 'morawp_setup_storage_failed', 'message' => self::setup_copy( 'setupLinkError' ) ), 503 );
            return;
        }
        wp_send_json_success( array( 'setupLink' => self::setup_link_bootstrap( $ref ), 'pendingConnection' => Morawp_Admin::pending_connection_view() ) );
    }

    /** Loaded on demand: the connection mode stays off the front-end path. */
    private static function connection_mode() {
        require_once __DIR__ . '/class-connection-mode.php';
        return Morawp_Connection_Mode::current();
    }

    public static function setup_copy( $key ) {
        return Morawp_Admin_Page::setup_link_copy()[ $key ];
    }

    /** Null means the ordinary connected/waiting/Connect view owns the screen. */
    public static function setup_link_bootstrap( $ref = '' ) {
        $settings = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
        if ( is_wp_error( $settings ) || ! is_array( $settings['value'] ) ) {
            return self::setup_link_block( 'error', $ref, self::setup_copy( 'setupLinkError' ) );
        }
        $pending = Morawp_Admin::live_pending_connection();
        // Provisional settings are not a completed connection: a failed confirm may still need this token.
        if ( Morawp_Admin::connection_completing() || ( ! empty( $settings['value']['connected'] ) && 'staged' === ( $settings['value']['remote_credential_state'] ?? '' ) ) ) {
            return null;
        }
        if ( ! empty( $settings['value']['connected'] ) ) {
            return null;
        }
        if ( null !== $pending && ! empty( $pending['setup_mode'] ) ) {
            return null;
        }
        $stored = self::stored_setup_link( $ref );
        if ( is_wp_error( $stored ) ) {
            return self::setup_link_block( 'error', $ref, self::setup_copy( 'setupLinkError' ) );
        }
        if ( null === $stored ) {
            return '' === $ref ? null : self::setup_link_block( 'invalid', $ref, self::setup_copy( 'setupLinkInvalid' ) );
        }
        if ( '' === $ref ) {
            $ref = $stored['tokenRef'];
            $stored = $stored['entry'];
        }
        if ( null !== $pending ) {
            return self::setup_link_block( 'blocked_by_pending', $ref, self::setup_copy( 'setupLinkNormalPending' ) );
        }
        if ( empty( $stored['previewConsent'] ) ) {
            return self::setup_link_block( 'error', $ref, self::setup_copy( 'setupLinkConsentBody' ) );
        }
        $cache_key = self::setup_preview_cache_key( $ref );
        $preview = get_transient( $cache_key );
        if ( is_array( $preview ) && 'unsupported' === ( $preview['state'] ?? '' ) ) {
            return self::setup_link_block( 'unsupported', $ref, self::setup_copy( 'setupLinkUnsupported' ) );
        }
        if ( ! is_array( $preview ) ) {
            $response = Morawp_Gateway_Client::post_json( trailingslashit( Morawp_Gateway_Client::get_gateway_url() ) . 'api/public/wordpress/setup/preview', array(
                'setupToken' => $stored['token'], 'siteUrl' => Morawp_Gateway_Client::reported_site_url(), 'homeUrl' => home_url(),
            ), Morawp_Gateway_Client::SHORT_REQUEST_TIMEOUT_SECONDS );
            if ( is_wp_error( $response ) ) {
                $error = self::setup_error( $response );
                if ( 'morawp_setup_not_found' === $error->get_error_code() ) {
                    $deleted = self::delete_setup_link( $ref, get_current_user_id() );
                    if ( is_wp_error( $deleted ) ) {
                        return self::setup_link_block( 'error', $ref, self::setup_copy( 'setupLinkError' ) );
                    }
                }
                return self::setup_link_block( $error->get_error_data()['state'], $ref, $error->get_error_message() );
            }
            $preview = self::setup_preview( $response, $ref );
            if ( null === $preview ) {
                return self::setup_link_block( 'error', $ref, self::setup_copy( 'setupLinkError' ) );
            }
            set_transient( $cache_key, $preview, 30 );
        }
        $matches = $preview['siteMatches'];
        unset( $preview['siteMatches'] );
        $block = self::setup_link_block( $matches ? 'preview' : 'mismatch', $ref );
        $block['preview'] = $preview;
        $block['policy'] = self::connection_mode()->setup_policy();
        if ( ! $matches ) {
            $block['message'] = sprintf( self::setup_copy( 'setupLinkMismatch' ), $preview['requestedUrl'] );
        }
        return $block;
    }

    private static function setup_link_block( $state, $ref, $message = '' ) {
        return array( 'state' => $state, 'tokenRef' => $ref, 'nonces' => self::setup_nonces( $ref ), 'message' => $message );
    }

    private static function setup_preview_cache_key( $ref ) {
        return 'morawp_setup_preview_' . hash( 'sha256', get_current_blog_id() . ':' . get_current_user_id() . ':' . $ref . ':' . site_url() . ':' . home_url() );
    }

    /** Project only the documented preview; raw Gateway responses never reach the screen or cache. */
    private static function setup_preview( $response, $ref ) {
        $setup = $response['setup'] ?? null;
        if ( ! is_array( $setup ) || ( $setup['tokenRef'] ?? '' ) !== $ref || ! is_bool( $setup['siteMatches'] ?? null ) ) {
            return null;
        }
        $preview = array( 'siteMatches' => $setup['siteMatches'] );
        foreach ( array( 'requestedUrl', 'workspaceName', 'source', 'createdAt', 'expiresAt' ) as $field ) {
            if ( ! isset( $setup[ $field ] ) || ! is_string( $setup[ $field ] ) || '' === $setup[ $field ] ) {
                return null;
            }
            $preview[ $field ] = sanitize_text_field( $setup[ $field ] );
        }
        // Only these fields are kept: who asked (name or email) never reaches WordPress.
        $preview['agentName'] = isset( $setup['agentName'] ) && is_string( $setup['agentName'] ) ? sanitize_text_field( $setup['agentName'] ) : null;
        // Refuse even an otherwise-valid preview that reflects any raw setup token.
        return preg_match( '/' . self::TOKEN_PATTERN . '/', wp_json_encode( $preview ) ) ? null : $preview;
    }

    /** Known machine codes choose fixed copy. Upstream messages may contain request secrets. */
    private static function setup_error( $error ) {
        $context = $error->get_error_data();
        $status = is_array( $context ) ? (int) ( $context['status'] ?? 0 ) : 0;
        $code = is_array( $context ) ? (string) ( $context['gateway_error_code'] ?? '' ) : '';
        $failure = is_array( $context ) ? (string) ( $context['failure_code'] ?? '' ) : '';
        $gateway_codes = array(
            'website_setup_not_found' => 'not_found',
            'website_setup_site_mismatch' => 'site_mismatch',
            'website_setup_in_use' => 'in_use',
            'website_setup_delivery_uncertain' => 'delivery_uncertain',
        );
        $messages = array(
            'not_found' => array( 'setupLinkInvalid', 'invalid' ),
            'expired' => array( 'setupLinkInvalid', 'invalid' ),
            'site_mismatch' => array( 'setupLinkMismatchUnknown', 'mismatch' ),
            'in_use' => array( 'setupLinkInUse', 'error' ),
            'delivery_uncertain' => array( 'setupLinkUncertain', 'error' ),
            'unsupported' => array( 'setupLinkUnsupported', 'unsupported' ),
            'account_refused' => array( 'setupLinkAccountRefused', 'error' ),
            'error' => array( 'setupLinkError', 'error' ),
        );
        $kind = $gateway_codes[ $code ] ?? Morawp_Gateway_Client::SETUP_FAILURE_CODES[ $failure ] ?? 'error';
        list( $copy, $state ) = $messages[ $kind ];
        return new WP_Error( 'morawp_setup_' . $kind, self::setup_copy( $copy ), array( 'status' => $status ?: 503, 'state' => $state ) );
    }

    public static function setup_pending_fields( $pending ) {
        if ( empty( $pending['setup_mode'] ) ) {
            return array();
        }
        $owns = (int) $pending['user_id'] === get_current_user_id();
        return array(
            'setupMode' => true, 'tokenRef' => $pending['token_ref'],
            'setupRecovery' => ! empty( $pending['setup_delivery_uncertain'] ) ? 'uncertain' : null,
            'setupApprovalPending' => ! empty( $pending['setup_approval_pending'] ),
            'canRetry' => $owns && empty( $pending['setup_starting'] ) && empty( $pending['setup_delivery_uncertain'] ),
            'nonces' => array( 'retry' => $owns ? wp_create_nonce( 'morawp_setup_retry_' . $pending['token_ref'] ) : '' ),
        );
    }

    public static function setup_failure_fields( $failure ) {
        $error = self::setup_error( new WP_Error( 'morawp_gateway_error', '', array( 'failure_code' => is_string( $failure ) ? $failure : '' ) ) );
        return array(
            'state' => 'callback_failed', 'setupFailed' => true, 'setupFailureMessage' => $error->get_error_message(),
            'canRetry' => false, 'setupRecovery' => null, 'setupApprovalPending' => false,
        );
    }

    public static function setup_connect() {
        $ref = self::setup_token_ref();
        check_admin_referer( 'morawp_setup_connect_' . $ref );
        if ( ! Morawp_Capabilities::current_user_can_manage() ) {
            wp_die( esc_html__( 'You do not have permission to connect MoraWP.', 'mora-ai' ) );
        }
        $entry = '' === $ref ? null : self::stored_setup_link( $ref );
        if ( is_wp_error( $entry ) || null === $entry ) {
            Morawp_Admin::redirect_with_error( self::setup_copy( null === $entry ? 'setupLinkUnavailable' : 'setupLinkError' ) );
        }
        if ( empty( $entry['previewConsent'] ) ) {
            Morawp_Admin::redirect_with_error( self::setup_copy( 'setupLinkConsentBody' ) );
        }
        $gateway_url = Morawp_Gateway_Client::get_gateway_url();
        if ( '' === $gateway_url ) {
            Morawp_Admin::redirect_with_error( __( 'MoraWP Gateway URL is not configured.', 'mora-ai' ) );
        }
        $blockers = Morawp_Admin::connection_blockers( Morawp_Capabilities::detect() );
        if ( ! empty( $blockers ) ) {
            Morawp_Admin::redirect_with_error( $blockers[0]['message'] );
        }
        $policy = self::connection_mode()->setup_policy();
        $acknowledged = isset( $_POST['policy_version'] ) && is_string( $_POST['policy_version'] ) ? sanitize_text_field( wp_unslash( $_POST['policy_version'] ) ) : '';
        if ( null !== $policy && $policy['version'] !== $acknowledged ) {
            Morawp_Admin::redirect_with_error( __( 'Refresh this page, then press Connect again to agree to how MoraWP connects to this website.', 'mora-ai' ) );
        }
        $started = self::start_setup_connection( $gateway_url, $ref, $entry['token'], null === $policy ? '' : $acknowledged );
        if ( is_wp_error( $started ) ) {
            Morawp_Admin::redirect_with_error( $started->get_error_message() );
        }
        if ( empty( $started['pending']['setup_mode'] ) ) {
            $deleted = self::delete_setup_link( $ref, get_current_user_id() );
            if ( is_wp_error( $deleted ) ) {
                Morawp_Admin::redirect_with_error( self::setup_copy( 'setupLinkError' ) );
            }
            Morawp_Admin_Notices::queue( 'operation_failed', 'info', self::setup_copy( 'setupLinkFallback' ) );
            Morawp_Admin::redirect_to_approval_url( $started['pending']['approval_url'], $gateway_url );
            exit;
        }
        $approved = self::approve_setup_connection( $started['pending'], $entry['token'] );
        if ( is_wp_error( $approved ) ) {
            Morawp_Admin::redirect_with_error( $approved->get_error_message() );
        }
        wp_safe_redirect( admin_url( 'admin.php?page=morawp' ) );
        exit;
    }

    private static function start_setup_connection( $gateway_url, $ref, $token, $acknowledged = '' ) {
        $ready = Morawp_Admin::runtime_secret_storage_preflight();
        if ( is_wp_error( $ready ) ) {
            return $ready;
        }
        $secret = Morawp_Gateway_Client::generate_callback_secret();
        if ( is_wp_error( $secret ) ) {
            return $secret;
        }
        $attempt = self::prepare_setup_attempt( $gateway_url, $ref, $secret, $acknowledged );
        if ( is_wp_error( $attempt ) ) {
            return $attempt;
        }
        if ( empty( $attempt['setup_starting'] ) ) {
            return array( 'pending' => $attempt );
        }
        $start = Morawp_Admin::request_connection_approval( $gateway_url, $secret, array( 'setupToken' => $token, 'homeUrl' => home_url() ) );
        if ( ! is_wp_error( $start ) ) {
            $start = Morawp_Admin::save_connection_approval( $start, array(
                'gateway_url' => $gateway_url, 'callback_secret' => $secret, 'user_id' => get_current_user_id(),
                'attempt_seq' => $attempt['attempt_seq'], 'token_ref' => $ref, 'policy_acknowledged' => $acknowledged,
            ) );
        }
        if ( is_wp_error( $start ) ) {
            $cleared = self::change_setup_pending( $attempt, null );
            if ( is_wp_error( $cleared ) ) {
                return $cleared;
            }
            $public_refusal = Morawp_Admin::public_start_refusal( $start );
            if ( '' !== $public_refusal ) {
                return new WP_Error( $start->get_error_code(), $public_refusal, $start->get_error_data() );
            }
            return self::setup_action_error( $start, $ref );
        }
        $pending = Morawp_Admin::live_pending_connection();
        if ( null === $pending || $pending['callback_secret'] !== $secret || (int) $pending['attempt_seq'] !== (int) $attempt['attempt_seq'] ) {
            return new WP_Error( 'morawp_connection_superseded', self::setup_copy( 'setupLinkInUse' ) );
        }
        return array( 'pending' => $pending );
    }

    /** Reserve before /start so double submits cannot rotate a live request's callback proof. No network under the lock. */
    private static function prepare_setup_attempt( $gateway_url, $ref, $secret, $acknowledged ) {
        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            $settings = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
            $links = Morawp_Persistence::read_option_value( self::SETUP_LINKS_OPTION, array() );
            $snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_pending_connection', array() );
            foreach ( array( $settings, $links, $snapshot ) as $read ) {
                if ( is_wp_error( $read ) ) {
                    return $read;
                }
            }
            if ( ! empty( $settings['value']['connected'] ) ) {
                return new WP_Error( 'morawp_setup_connected', self::setup_copy( 'setupLinkAlreadyConnected' ) );
            }
            $links = self::prune_setup_links( $links, $snapshot['value'] );
            if ( ! isset( $links[ get_current_user_id() ][ $ref ] ) ) {
                return new WP_Error( 'morawp_setup_unavailable', self::setup_copy( 'setupLinkUnavailable' ) );
            }
            if ( Morawp_Admin::connection_completing() ) {
                return new WP_Error( 'morawp_setup_in_use', self::setup_copy( 'setupLinkInUse' ) );
            }
            $pending = $snapshot['value'];
            if ( is_array( $pending ) && ! empty( $pending ) && ! Morawp_Admin::is_pending_connection_expired( $pending ) ) {
                if ( ! empty( $pending['setup_mode'] ) && empty( $pending['setup_starting'] ) && $ref === ( $pending['token_ref'] ?? '' ) && (int) $pending['user_id'] === get_current_user_id() ) {
                    $counter = Morawp_Persistence::read_option_value( Morawp_Connection_Service::ATTEMPT_SEQ_OPTION, 0 );
                    if ( is_wp_error( $counter ) ) {
                        return $counter;
                    }
                    if ( max( (int) $counter, (int) ( $settings['value']['connection_attempt_seq'] ?? 0 ) ) === (int) $pending['attempt_seq'] ) {
                        if ( '' !== $acknowledged && $acknowledged !== ( $pending['policy_acknowledged'] ?? '' ) ) {
                            $pending['policy_acknowledged'] = $acknowledged;
                            $saved = Morawp_Persistence::update_option_owned( $snapshot, $pending, Morawp_Connection_State::STATE_LOCK, $lock );
                            if ( is_wp_error( $saved ) ) {
                                return $saved;
                            }
                        }
                        return $pending;
                    }
                }
                return new WP_Error( 'morawp_setup_in_use', self::setup_copy( empty( $pending['setup_mode'] ) ? 'setupLinkNormalPending' : 'setupLinkInUse' ) );
            }
            $sequence = Morawp_Connection_Service::advance_attempt_sequence( $lock );
            if ( is_wp_error( $sequence ) ) {
                return $sequence;
            }
            // A crashed /start reservation lapses quickly. A returned request gets its own full Gateway deadline.
            $pending = array( 'setup_mode' => true, 'setup_starting' => true, 'setup_approval_pending' => true, 'token_ref' => $ref,
                'user_id' => get_current_user_id(), 'attempt_seq' => $sequence, 'gateway_url' => $gateway_url,
                'callback_secret' => $secret, 'created_at' => gmdate( 'c' ), 'expires_at' => gmdate( 'c', time() + 60 ) );
            $saved = Morawp_Persistence::update_option_owned( $snapshot, $pending, Morawp_Connection_State::STATE_LOCK, $lock );
            return is_wp_error( $saved ) ? $saved : $pending;
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    /** Updates only this exact attempt, never a replacement or a callback's consumed row. */
    private static function change_setup_pending( $expected, $changes ) {
        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            $snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_pending_connection', array() );
            if ( is_wp_error( $snapshot ) ) {
                return $snapshot;
            }
            $current = $snapshot['value'];
            if ( ! is_array( $current ) || empty( $current['setup_mode'] ) || ! isset( $current['attempt_seq'] ) || (int) $current['attempt_seq'] !== (int) $expected['attempt_seq']
                || ( $current['callback_secret'] ?? '' ) !== $expected['callback_secret'] || ( $current['token_ref'] ?? '' ) !== $expected['token_ref']
                || ( $current['connection_request_id'] ?? '' ) !== ( $expected['connection_request_id'] ?? '' ) ) {
                    return true;
                }
            if ( null === $changes ) {
                $fenced = Morawp_Connection_Service::advance_attempt_sequence( $lock );
                if ( is_wp_error( $fenced ) ) {
                    return $fenced;
                }
                return Morawp_Persistence::delete_option_owned( $snapshot, Morawp_Connection_State::STATE_LOCK, $lock );
            }
            return Morawp_Persistence::update_option_owned( $snapshot, array_merge( $current, $changes ), Morawp_Connection_State::STATE_LOCK, $lock );
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    private static function setup_action_error( $error, $ref ) {
        $mapped = self::setup_error( $error );
        if ( 'morawp_setup_unsupported' === $mapped->get_error_code() ) {
            set_transient( self::setup_preview_cache_key( $ref ), array( 'state' => 'unsupported' ), 30 );
        }
        if ( 'morawp_setup_not_found' === $mapped->get_error_code() ) {
            $deleted = self::delete_setup_link( $ref, get_current_user_id() );
            if ( is_wp_error( $deleted ) ) {
                return new WP_Error( 'morawp_setup_storage_failed', self::setup_copy( 'setupLinkError' ) );
            }
        }
        if ( 'morawp_setup_site_mismatch' === $mapped->get_error_code() ) {
            $preview = get_transient( self::setup_preview_cache_key( $ref ) );
            if ( isset( $preview['requestedUrl'] ) ) {
                return new WP_Error( $mapped->get_error_code(), sprintf( self::setup_copy( 'setupLinkMismatch' ), $preview['requestedUrl'] ), $mapped->get_error_data() );
            }
        }
        return $mapped;
    }

    private static function approve_setup_connection( $pending, $token ) {
        require_once __DIR__ . '/class-connection-mode.php';
        $projection = ! empty( $pending['setup_delivery_uncertain'] ) ? array( 'setupRecovery' => 'uncertain' ) : Morawp_Admin::remote_request_projection( $pending );
        if ( is_wp_error( $projection ) ) {
            return $projection;
        }
        if ( ! empty( $projection['setupFailed'] ) ) {
            return new WP_Error( 'morawp_setup_failed', $projection['setupFailureMessage'], array( 'status' => 409 ) );
        }
        if ( 'uncertain' === ( $projection['setupRecovery'] ?? null ) ) {
            return self::setup_error( new WP_Error( 'morawp_gateway_error', '', array( 'status' => 409, 'gateway_error_code' => 'website_setup_delivery_uncertain' ) ) );
        }
        $proof = Morawp_Admin::approval_proof( $pending );
        if ( '' === $proof ) {
            return new WP_Error( 'morawp_setup_error', self::setup_copy( 'setupLinkError' ) );
        }
        $user = get_user_by( 'id', $pending['user_id'] );
        if ( ! $user || ! Morawp_Capabilities::user_can_manage( $user ) ) {
            return new WP_Error( 'morawp_setup_permission_denied', __( 'Permission denied.', 'mora-ai' ) );
        }
        $approval_fields = self::connection_mode()->approval_fields( $user, (string) ( $pending['policy_acknowledged'] ?? '' ) );
        if ( is_wp_error( $approval_fields ) ) {
            return $approval_fields;
        }
        $response = Morawp_Gateway_Client::post_json(
            trailingslashit( $pending['gateway_url'] ) . 'api/public/wordpress/connection/setup-approve',
            array( 'connectionRequestId' => $pending['connection_request_id'], 'setupToken' => $token,
                'wordpressUser' => array( 'id' => (int) $pending['user_id'], 'login' => $user->user_login ) ) + $approval_fields,
            Morawp_Gateway_Client::SHORT_REQUEST_TIMEOUT_SECONDS,
            array( 'X-MoraWP-WordPress-Approval-Proof' => $proof )
        );
        if ( is_wp_error( $response ) ) {
            $error = self::setup_action_error( $response, $pending['token_ref'] );
            $code = $error->get_error_code();
            $changed = true;
            if ( 'morawp_setup_delivery_uncertain' === $code ) {
                $changed = self::change_setup_pending( $pending, array( 'setup_delivery_uncertain' => true, 'setup_approval_pending' => false ) );
            } elseif ( in_array( $code, array( 'morawp_setup_not_found', 'morawp_setup_expired', 'morawp_setup_account_refused', 'morawp_setup_unsupported', 'morawp_setup_site_mismatch' ), true ) ) {
                $changed = self::change_setup_pending( $pending, null );
            }
            return is_wp_error( $changed ) ? new WP_Error( 'morawp_setup_storage_failed', self::setup_copy( 'setupLinkError' ) ) : $error;
        }
        if ( ! in_array( $response['status'] ?? '', array( 'approved', 'delivering', 'completed' ), true ) ) {
            return new WP_Error( 'morawp_setup_error', self::setup_copy( 'setupLinkError' ) );
        }
        $changed = self::change_setup_pending( $pending, array( 'setup_approval_pending' => false ) );
        return is_wp_error( $changed ) ? new WP_Error( 'morawp_setup_storage_failed', self::setup_copy( 'setupLinkError' ) ) : $response;
    }

    public static function setup_retry() {
        $ref = self::setup_token_ref();
        check_ajax_referer( 'morawp_setup_retry_' . $ref, '_wpnonce' );
        if ( ! Morawp_Capabilities::current_user_can_manage() ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied.', 'mora-ai' ) ), 403 );
            return;
        }
        $pending = Morawp_Admin::live_pending_connection();
        if ( null === $pending || empty( $pending['setup_mode'] ) || ! empty( $pending['setup_starting'] ) || $ref !== $pending['token_ref'] || (int) $pending['user_id'] !== get_current_user_id() ) {
            wp_send_json_error( array( 'code' => 'morawp_setup_unavailable', 'message' => self::setup_copy( 'setupLinkUnavailable' ) ), 404 );
            return;
        }
        $entry = self::stored_setup_link( $ref );
        if ( is_wp_error( $entry ) ) {
            wp_send_json_error( array( 'code' => 'morawp_setup_storage_failed', 'message' => self::setup_copy( 'setupLinkError' ) ), 503 );
            return;
        }
        if ( null === $entry ) {
            wp_send_json_error( array( 'code' => 'morawp_setup_unavailable', 'message' => self::setup_copy( 'setupLinkUnavailable' ) ), 404 );
            return;
        }
        $approved = self::approve_setup_connection( $pending, $entry['token'] );
        if ( is_wp_error( $approved ) ) {
            $context = $approved->get_error_data();
            $uncertain = 'morawp_setup_delivery_uncertain' === $approved->get_error_code();
            wp_send_json_error( array( 'code' => $approved->get_error_code(), 'message' => $approved->get_error_message(),
                'setupMode' => true, 'setupRecovery' => $uncertain ? 'uncertain' : null ),
                $uncertain ? 409 : ( $context['status'] ?? 503 ) );
            return;
        }
        // The signed callback stages credentials. A local administrator must activate them.
        $settings = Morawp_Persistence::read_option_value( 'morawp_settings', array() );
        $resolution = Morawp_Connection_Service::resolution_view();
        if ( ! empty( $resolution['activate'] ) ) {
            wp_send_json_success( array( 'status' => $approved['status'], 'state' => 'awaiting_local', 'resolution' => $resolution,
                'setupMode' => true, 'setupRecovery' => null, 'setupApprovalPending' => false ) );
            return;
        }
        wp_send_json_success( array( 'status' => $approved['status'], 'state' => is_array( $settings ) && ! empty( $settings['connected'] ) && 'staged' !== ( $settings['remote_credential_state'] ?? '' ) && ! Morawp_Admin::settings_handshake_running( $settings ) ? 'connected' : 'finishing',
            'setupMode' => true, 'setupRecovery' => null, 'setupApprovalPending' => false ) );
    }

    public static function setup_decline() {
        $ref = self::setup_token_ref();
        check_admin_referer( 'morawp_setup_decline_' . $ref );
        if ( ! Morawp_Capabilities::current_user_can_manage() ) {
            wp_die( esc_html__( 'You do not have permission to connect MoraWP.', 'mora-ai' ) );
        }
        // A tab opened before the site connected must not decline at Gateway; connected cleanup drops the link first.
        self::cleanup_setup_links();
        $entry = '' === $ref ? null : self::stored_setup_link( $ref );
        if ( is_wp_error( $entry ) ) {
            Morawp_Admin::redirect_with_error( self::setup_copy( 'setupLinkError' ) );
        }
        if ( null !== $entry && empty( $entry['previewConsent'] ) ) {
            self::delete_setup_link( $ref, get_current_user_id() );
            $entry = null;
        }
        if ( null !== $entry ) {
            $response = Morawp_Gateway_Client::decline_setup( $entry['token'] );
            $pending = Morawp_Admin::live_pending_connection();
            $matching_pending = null !== $pending && ! empty( $pending['setup_mode'] ) && $ref === $pending['token_ref'];
            // A generic 404 can mean approval already won; its callback still owns this attempt.
            if ( is_wp_error( $response ) && ( 404 !== ( $response->get_error_data()['status'] ?? 0 ) || $matching_pending ) ) {
                Morawp_Admin::redirect_with_error( self::setup_copy( 'setupLinkDeclineFailed' ) );
            }
            $deleted = self::delete_setup_link( $ref, get_current_user_id() );
            if ( is_wp_error( $deleted ) ) {
                Morawp_Admin::redirect_with_error( self::setup_copy( 'setupLinkError' ) );
            }
            if ( ! is_wp_error( $response ) && $matching_pending && (int) $pending['user_id'] === get_current_user_id() ) {
                $cleared = self::change_setup_pending( $pending, null );
                if ( is_wp_error( $cleared ) ) {
                    Morawp_Admin::redirect_with_error( self::setup_copy( 'setupLinkError' ) );
                }
            }
        }
        wp_safe_redirect( admin_url( 'admin.php?page=morawp' ) );
        exit;
    }

    public static function setup_dismiss() {
        $ref = self::setup_token_ref();
        check_admin_referer( 'morawp_setup_dismiss_' . $ref );
        if ( ! Morawp_Capabilities::current_user_can_manage() ) {
            wp_die( esc_html__( 'You do not have permission to connect MoraWP.', 'mora-ai' ) );
        }
        if ( '' !== $ref ) {
            $deleted = self::delete_setup_link( $ref, get_current_user_id() );
            if ( is_wp_error( $deleted ) ) {
                Morawp_Admin::redirect_with_error( self::setup_copy( 'setupLinkError' ) );
            }
        }
        wp_safe_redirect( admin_url( 'admin.php?page=morawp' ) );
        exit;
    }

    /** A short status cache must never be the only record of a no-replay decision. */
    public static function remember_setup_recovery( $pending, $projection ) {
        if ( empty( $pending['setup_mode'] ) ) {
            return $projection;
        }
        if ( ! empty( $projection['setupFailed'] ) ) {
            $retired = self::retire_failed_setup( $pending );
            return is_wp_error( $retired ) ? new WP_Error( 'morawp_setup_storage_failed', self::setup_copy( 'setupLinkError' ) ) : $projection;
        }
        if ( 'uncertain' !== ( $projection['setupRecovery'] ?? null ) ) {
            return $projection;
        }
        if ( empty( $pending['setup_delivery_uncertain'] ) ) {
            $marked = self::change_setup_pending( $pending, array( 'setup_delivery_uncertain' => true, 'setup_approval_pending' => false ) );
            if ( is_wp_error( $marked ) ) {
                return new WP_Error( 'morawp_setup_storage_failed', self::setup_copy( 'setupLinkError' ) );
            }
        }
        $projection['canRetry'] = false;
        $projection['setupApprovalPending'] = false;
        return $projection;
    }

    private static function retire_failed_setup( $pending ) {
        $deleted = self::delete_setup_link( $pending['token_ref'] );
        return is_wp_error( $deleted ) ? $deleted : self::change_setup_pending( $pending, null );
    }

}
