<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Morawp_Admin_Page {
    public static function render() {
        if ( ! Morawp_Capabilities::current_user_can_manage() ) {
            wp_die( esc_html__( 'You do not have permission to manage MoraWP.', 'mora-ai' ) );
        }

        $state = self::connection_state();
        $settings = $state['settings'];
        $capabilities = $state['capabilities'];
        $connected = $state['connected'];
        $site_dashboard_url = $connected ? self::build_site_dashboard_url( $settings ) : '';
        $identity = self::connected_identity( $settings );
        $copy = self::copy();
        if ( ! empty( $state['pendingConnection']['startingNewWebsite'] ) ) {
            $copy['pendingFinishingTitle'] = $state['status']['label'];
            $copy['pendingFinishingDescription'] = $state['verificationMessage'];
        }
        self::expose_bootstrap(
            array(
                'connected' => $connected,
                'accountName' => $connected ? $identity['accountName'] : '',
                'workspaceName' => $connected ? $identity['workspaceName'] : '',
                'workspaceIcon' => $connected ? $identity['workspaceIcon'] : 0,
                'needsReconnect' => $state['needsReconnect'],
                'identityReconnectPending' => $state['identityReconnectPending'],
                'identityReconnectNonce' => $state['identityReconnectNonce'],
                'runtimeSecretUnavailable' => $state['runtimeSecretUnavailable'],
                'runtimeSecretKeysChanged' => $state['runtimeSecretKeysChanged'],
                'runtimeSecretMessage' => $state['runtimeSecretMessage'],
                'diagnostics' => $state['diagnostics'],
                'canStartConnection' => $state['canStartConnection'],
                'status' => $state['status'],
                'verificationMessage' => $state['verificationMessage'],
                'verificationPending' => $state['verificationPending'],
                'setup' => $state['setup'],
                'setupFailureMessage' => $state['setupFailureMessage'],
                'agentAccessBlock' => $state['agentAccessBlock'],
                'copyDecisionPending' => $state['copyDecisionPending'],
                'lastHeardAt' => $state['lastHeardAt'],
                'locale' => self::copy_locale(),
                'dir' => self::copy_direction(),
                'pendingConnection' => $state['pendingConnection'],
                'connectionResolution' => $state['connectionResolution'],
                'setupLink' => Morawp_Admin::setup_link_bootstrap(),
                'pendingExpired' => $state['pendingExpired'],
                'siteAddress' => Morawp_Gateway_Client::reported_site_url(),
                'blockers' => $state['blockers'],
                'notices' => Morawp_Admin_Notices::consume_page_notices(),
                'links' => array(
                    'dashboard' => Morawp_Admin::DASHBOARD_URL,
                    'siteDashboard' => $site_dashboard_url,
                    'documentation' => Morawp_Admin::DOCUMENTATION_URL,
                    'support' => Morawp_Admin::SUPPORT_URL,
                ),
                'assets' => array(
                    'logo' => MORAWP_URL . 'assets/morawp-logo-light-bg.svg',
                ),
                'actions' => array(
                    'url' => admin_url( 'admin-post.php' ),
                    'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                    'startNonce' => wp_create_nonce( 'morawp_start_connection' ),
                    'setupIntakeNonce' => wp_create_nonce( 'morawp_setup_intake' ),
                    'cancelNonce' => wp_create_nonce( 'morawp_cancel_connection' ),
                    'openApprovalNonce' => wp_create_nonce( 'morawp_open_approval' ),
                    'pendingStatusNonce' => wp_create_nonce( 'morawp_pending_connection_status' ),
                    'syncNonce' => wp_create_nonce( 'morawp_sync_status' ),
                    'autoSyncNonce' => wp_create_nonce( 'morawp_auto_sync_status' ),
                    'reconnectNonce' => wp_create_nonce( 'morawp_reconnect' ),
                    'disconnectNonce' => wp_create_nonce( 'morawp_disconnect' ),
                    'dismissNoticeNonce' => wp_create_nonce( 'morawp_dismiss_admin_notice' ),
                    'diagnosticsNonce' => wp_create_nonce( 'morawp_connection_diagnostics' ),
                ),
                'copy' => $copy,
            )
        );
        ?>
        <div class="morawp-page-shell">
            <div id="morawp-admin-root" dir="<?php echo esc_attr( self::copy_direction() ); ?>"></div>
            <noscript><?php esc_html_e( 'Enable JavaScript to manage the MoraWP connection.', 'mora-ai' ); ?></noscript>
        </div>
        <?php
    }

    /** Same authoritative local projection for initial render and refresh. */
    public static function connection_state() {
        $settings = Morawp_Persistence::read_option_value( 'morawp_settings', array() );
        $settings_error = is_wp_error( $settings ) ? $settings : null;
        if ( is_wp_error( $settings ) ) {
            $settings_snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
            $settings = is_wp_error( $settings_snapshot ) || ! is_array( $settings_snapshot['value'] )
                ? array()
                : $settings_snapshot['value'];
        } else {
            $settings_snapshot = array( 'name' => 'morawp_settings', 'value' => $settings );
        }
        $connection_state_known = ! is_wp_error( $settings_snapshot ) && is_array( $settings_snapshot['value'] );
        $recovery = Morawp_Persistence::read_option_value( Morawp_Connection_Service::RECOVERY_OPTION, array() );
        $connected = ! empty( $settings['connected'] );
        $migration_error = class_exists( 'Morawp_Plugin' )
            ? ( Morawp_Plugin::runtime_secret_migration_error() ?: Morawp_Plugin::storage_migration_error() )
            : null;
        $crypto_ready = Morawp_Runtime_Secret_Storage::assert_crypto_available();
        // A snapshot that failed to read has no secret to inspect.
        $snapshot_error = is_wp_error( $settings_snapshot ) ? null : Morawp_Runtime_Secret_Storage::snapshot_error( $settings_snapshot );
        $secret_errors = array_values( array_filter( array(
            $settings_error, $recovery, $settings_snapshot, $snapshot_error, $crypto_ready, $migration_error,
        ), 'is_wp_error' ) );
        $runtime_secret_unavailable = ! empty( $secret_errors );
        $remote_verification = Morawp_Connection_Service::stored_verification( $settings );
        $setup = $connected ? Morawp_Connection_Service::stored_setup( $settings ) : null;
        $identity_reconnect = Morawp_Admin::identity_reconnect_fields();
        $needs_reconnect = $identity_reconnect['identityReconnectPending'] || $runtime_secret_unavailable || Morawp_Connection_Service::requires_reconnect( $settings );
        $capabilities = Morawp_Capabilities::detect();
        $diagnostics = Morawp_Connection_Diagnostics::local_report( $capabilities );
        $connection_blockers = $connected ? array() : Morawp_Admin::connection_blockers( $capabilities );
        $verification = self::verification_status( $settings );
        $blocked = $needs_reconnect || $diagnostics['blockingCount'];
        $status = ! $connected
            ? array( 'label' => __( 'Not connected', 'mora-ai' ), 'tone' => 'warning' )
            : ( $blocked ? array( 'label' => __( 'Connection blocked', 'mora-ai' ), 'tone' => 'warning' ) : $verification['status'] );
        $verification_message = $connected ? $verification['message'] : __( 'This website is not connected to MoraWP.', 'mora-ai' );
        $agent_access_block = $connected && isset( $settings['remote_agent_access_block'] )
            && in_array( $settings['remote_agent_access_block'], Morawp_Connection_Service::AGENT_ACCESS_BLOCKS, true )
            ? $settings['remote_agent_access_block'] : '';
        if ( '' !== $agent_access_block && 'success' === $status['tone'] ) {
            $status = self::paused_status( $agent_access_block );
        }
        // Provisional settings read as connected before Gateway confirms them;
        // keep the screen checking until the handshake lets go.
        $finishing = $connected && Morawp_Admin::settings_handshake_running( $settings );
        $pending_connection = Morawp_Admin::pending_connection_view();
        $starting_new_website = ! empty( $pending_connection['startingNewWebsite'] );
        $setup_unfinished = ! empty( $pending_connection['setupMode'] )
            && ( $finishing || 'staged' === ( $settings['remote_credential_state'] ?? '' ) || ! empty( $pending_connection['completing'] ) );
        if ( $finishing || $setup_unfinished ) {
            $status = array( 'label' => __( 'Finishing connection', 'mora-ai' ), 'tone' => 'warning' );
            $verification_message = __( 'Mora AI is finishing the connection. This page checks again by itself.', 'mora-ai' );
        }
        if ( $starting_new_website ) {
            $status = array( 'label' => __( 'Connecting as a new website', 'mora-ai' ), 'tone' => 'warning' );
            $verification_message = __( 'WordPress is creating the approval request. This page checks again by itself.', 'mora-ai' );
        }
        // An instant, not a formatted date: the screen words it in its own language.
        $heard_at = $connected && null !== $remote_verification && 'healthy' === $remote_verification['state']
            ? strtotime( (string) ( $remote_verification['checkedAt'] ?? '' ) )
            : false;
        if ( ! $connection_state_known ) {
            $status = array( 'label' => __( 'Verification failed', 'mora-ai' ), 'tone' => 'warning' );
            $verification_message = __( 'Could not read the local connection status. Check now to try again.', 'mora-ai' );
        }
        return array(
            'settings' => $settings,
            'capabilities' => $capabilities,
            'connected' => $connected,
            'connectionStateKnown' => $connection_state_known,
            'needsReconnect' => $needs_reconnect,
            'runtimeSecretUnavailable' => $runtime_secret_unavailable,
            // Only changed keys are fixed by disconnecting; other causes need a refresh or support.
            'runtimeSecretKeysChanged' => $runtime_secret_unavailable && Morawp_Runtime_Secret_Storage::keys_changed( $secret_errors[0] ),
            'runtimeSecretMessage' => $runtime_secret_unavailable ? Morawp_Runtime_Secret_Storage::describe_unavailable( $secret_errors[0] ) : '',
            'diagnostics' => $diagnostics,
            'blockers' => $connection_blockers,
            'canStartConnection' => ! $runtime_secret_unavailable && empty( $connection_blockers ) && 0 === $diagnostics['blockingCount'],
            'status' => $status,
            'verificationMessage' => $verification_message,
            'verificationPending' => $starting_new_website || $finishing || $setup_unfinished || ( null !== $remote_verification && self::verification_in_progress( $remote_verification ) ),
            'setup' => $setup,
            'setupFailureMessage' => null !== $setup && null !== $setup['failureReason']
                ? self::verification_failure_reason( $setup['failureReason'] ) : null,
            'agentAccessBlock' => $agent_access_block,
            'copyDecisionPending' => $connected && ! empty( $settings['remote_copy_decision_pending'] ),
            'lastHeardAt' => false === $heard_at ? '' : gmdate( 'c', $heard_at ),
            'pendingConnection' => ! $connected || $setup_unfinished || empty( $pending_connection['setupMode'] )
                ? $pending_connection : null,
            'connectionResolution' => Morawp_Connection_Service::resolution_view(),
            'pendingExpired' => ! $starting_new_website && ! $connected && Morawp_Admin::pending_connection_expired(),
        ) + $identity_reconnect;
    }

    /** Reflect stored failures without aging evidence outside the refreshing MoraWP page. */
    public static function toolbar_verification_status( $settings ) {
        if ( ! empty( $settings['remote_refresh_failed'] ) ) {
            $verification = self::verification_status( $settings );
            return array_merge( $verification['status'], array( 'detail' => $verification['message'] ) );
        }
        // The first setup reads the same in the toolbar as on the MoraWP screen.
        if ( 'setting_up' === ( $settings['remote_setup']['phase'] ?? null ) ) {
            return array( 'label' => __( 'Setting up', 'mora-ai' ), 'tone' => 'neutral' );
        }
        $verification = Morawp_Connection_Service::stored_verification( $settings );
        if ( null !== $verification && in_array( $verification['state'], Morawp_Connection_Service::VERIFICATION_FAILED_STATES, true ) ) {
            return array(
                'label' => __( 'Verification failed', 'mora-ai' ),
                'tone' => 'warning',
                'detail' => self::verification_failure_reason( $verification['failureReason'] ),
            );
        }
        // Same states the MoraWP screen shows, so the toolbar never says Connected over them.
        if ( isset( $settings['remote_agent_access_block'] ) && in_array( $settings['remote_agent_access_block'], Morawp_Connection_Service::AGENT_ACCESS_BLOCKS, true ) ) {
            return self::paused_status( $settings['remote_agent_access_block'] );
        }
        if ( ! empty( $settings['remote_copy_decision_pending'] ) ) {
            return array( 'label' => __( 'Copy found', 'mora-ai' ), 'tone' => 'warning' );
        }
        return array( 'label' => __( 'Connected', 'mora-ai' ), 'tone' => 'success' );
    }

    private static function paused_status( $block ) {
        $label = 'website' === $block ? __( 'Workspace paused this website', 'mora-ai' ) : __( 'Workspace paused Agents', 'mora-ai' );
        return array( 'label' => $label, 'tone' => 'warning' );
    }

    /** True only while Gateway reports a check it has not finished; stale or unknown evidence is not a check. */
    private static function verification_in_progress( $verification ) {
        return $verification['pending'] || 'checking' === $verification['state'];
    }

    public static function verification_status( $settings ) {
        if ( ! empty( $settings['remote_refresh_failed'] ) ) {
            return array( 'status' => array( 'label' => __( 'Verification failed', 'mora-ai' ), 'tone' => 'warning' ), 'message' => __( 'The status refresh failed. Check now to try again; the previous connection check may no longer be current.', 'mora-ai' ) );
        }
        $verification = Morawp_Connection_Service::stored_verification( $settings );
        if ( null === $verification ) {
            return array( 'status' => array( 'label' => __( 'Connected', 'mora-ai' ), 'tone' => 'success' ), 'message' => __( 'Connection verification is not available.', 'mora-ai' ) );
        }
        if ( $verification['pending'] || in_array( $verification['state'], array( 'unknown', 'checking' ), true ) ) {
            return array(
                'status' => array( 'label' => __( 'Verification pending', 'mora-ai' ), 'tone' => 'warning' ),
                'message' => Morawp_Connection_Service::is_reconnect_failure_reason( $verification['failureReason'] )
                    ? sprintf(
                        /* translators: %s: explanation of the last failed connection check. */
                        __( 'The last check failed: %s', 'mora-ai' ),
                        self::verification_failure_reason( $verification['failureReason'] )
                    )
                    : ( self::verification_in_progress( $verification )
                        ? __( 'MoraWP is checking the connection again.', 'mora-ai' )
                        : __( 'MoraWP has not completed a connection check. Use Check now to try again.', 'mora-ai' ) ),
            );
        }
        if ( 'healthy' === $verification['state'] ) {
            $checked_at = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $verification['checkedAt'] ) );
            return array(
                'status' => array( 'label' => __( 'Connected', 'mora-ai' ), 'tone' => 'success' ),
                'message' => sprintf(
                    /* translators: %s: when MoraWP last heard from this site, in the site's timezone and date/time format. */
                    __( 'MoraWP last heard from your site at %s.', 'mora-ai' ),
                    $checked_at
                ),
            );
        }
        $reason = self::verification_failure_reason( $verification['failureReason'] );
        return array(
            'status' => array( 'label' => __( 'Verification failed', 'mora-ai' ), 'tone' => 'warning' ),
            'message' => sprintf(
                /* translators: %s: explanation of the failed connection check. */
                __( "MoraWP can't reach your site: %s", 'mora-ai' ),
                $reason
            ),
        );
    }

    private static function verification_failure_reason( $reason ) {
        $reasons = array(
            'request_blocked' => __( 'A firewall, security plugin, or hosting protection blocked the request. Allow MoraWP requests to /wp-json/morawp/.', 'mora-ai' ),
            'credential_missing' => __( 'The saved credential is missing. Reconnect this website.', 'mora-ai' ),
            'credential_invalid' => __( 'The saved credential was refused. Reconnect this website.', 'mora-ai' ),
            'credential_unchecked' => __( 'The credential has not been checked. Check again to finish verification.', 'mora-ai' ),
            'plugin_unreachable' => __( 'The server or host could not be reached. Check that the website is online.', 'mora-ai' ),
            'plugin_inactive' => __( 'The MoraWP Plugin is inactive. Activate it in WordPress.', 'mora-ai' ),
            'plugin_disconnected' => __( 'The plugin is disconnected. Reconnect this website.', 'mora-ai' ),
            'site_identity_mismatch' => __( 'The connection belongs to a different website. Reconnect from the correct website.', 'mora-ai' ),
            'health_check_failed' => __( 'The connection check was incomplete. Check WordPress and the MoraWP Plugin, then try again.', 'mora-ai' ),
            'probe_error' => __( 'The connection check was interrupted. Try again.', 'mora-ai' ),
            'unknown_failure' => __( 'The connection check could not finish. Try again.', 'mora-ai' ),
        );
        return isset( $reasons[ $reason ] ) ? $reasons[ $reason ] : __( 'The connection check could not finish. Try again.', 'mora-ai' );
    }

    private static function expose_bootstrap( $bootstrap ) {
        wp_localize_script( 'morawp-admin', 'morawpPlugin', $bootstrap );
    }

    /**
     * The language the screen words dates in. A site language only once MoraWP's
     * own sentences are translated, so a date never lands in a sentence of
     * another language.
     */
    private static function copy_locale() {
        // Keep identical to 'lastHeard' in copy(): a mismatch would read as untranslated.
        $sentence = 'MoraWP last heard from your site %s.';
        /* translators: %s: Time since the website last contacted MoraWP. */
        return __( 'MoraWP last heard from your site %s.', 'mora-ai' ) === $sentence ? 'en' : str_replace( '_', '-', determine_locale() );
    }

    /** Right-to-left only once MoraWP's own sentences are in the site's RTL language. */
    public static function copy_direction() {
        return is_rtl() && 'en' !== self::copy_locale() ? 'rtl' : 'ltr';
    }

    private static function copy() {
        require_once __DIR__ . '/class-connection-mode.php';
        return array_merge( self::setup_link_copy(), array(
            'setupTitle' => __( 'Setting up your connection', 'mora-ai' ),
            'setupDescription' => __( 'Mora AI is getting this website ready. This takes a few seconds.', 'mora-ai' ),
            'setupStepConnected' => __( 'Connected to MoraWP', 'mora-ai' ),
            'setupStepDetails' => __( 'Reading your website\'s details', 'mora-ai' ),
            'setupStepReachable' => __( 'Confirming MoraWP can reach your website', 'mora-ai' ),
            'setupStalledTitle' => __( 'Setup needs your attention', 'mora-ai' ),
            'setupTimedOut' => __( 'This step is taking longer than usual. Check that the website is online, then try again.', 'mora-ai' ),
            'setupDone' => __( 'Done:', 'mora-ai' ),
            'setupSlow' => __( 'This is taking longer than usual. MoraWP keeps trying, or you can check now.', 'mora-ai' ),
            'pluginLinks' => __( 'Plugin links', 'mora-ai' ),
            'documentation' => __( 'Documentation', 'mora-ai' ),
            'contactSupport' => __( 'Contact support', 'mora-ai' ),
            'tourStep1Title' => __( 'Let AI agents work on this website', 'mora-ai' ),
            'tourStep1Body' => __( 'MoraWP connects Claude, ChatGPT, Cursor and other agents to this website. They work through MoraWP, only within the rules you set.', 'mora-ai' ),
            'tourStep2Title' => __( 'Sign in and approve this website', 'mora-ai' ),
            'tourStep2Body' => __( 'Select Connect to MoraWP. A new tab opens: sign in, or create an account, and approve this website.', 'mora-ai' ),
            'tourStep3Title' => __( 'Connect your agent', 'mora-ai' ),
            'tourStep3Body' => __( 'In MoraWP, connect your agent and choose what it can do. Then come back here: this page shows when the website is ready.', 'mora-ai' ),
            'tourNext' => __( 'Next', 'mora-ai' ),
            'tourBack' => __( 'Back', 'mora-ai' ),
            'tourSkip' => __( 'Skip', 'mora-ai' ),
            'tourDone' => __( 'Got it', 'mora-ai' ),
            'previewAsk' => __( 'Change the homepage headline to “Spring sale starts today”.', 'mora-ai' ),
            'previewRead' => __( 'Read the homepage', 'mora-ai' ),
            'previewEdit' => __( 'Updated the headline', 'mora-ai' ),
            'previewDone' => __( 'Done. The new headline is live on your homepage.', 'mora-ai' ),
            /* translators: %s: name of the AI app, for example "Claude". */
            'previewReply' => __( 'Reply to %s…', 'mora-ai' ),
            /* translators: %s: this website's address. */
            'previewConnectAsk' => __( 'Connect my website %s to MoraWP.', 'mora-ai' ),
            'previewConnectTool' => __( 'Created a setup link', 'mora-ai' ),
            'previewConnectDone' => __( 'Open the link on your WordPress website and choose Connect. I can work on it once it’s connected.', 'mora-ai' ),
            'sceneApproveTitle' => __( 'Approve connection', 'mora-ai' ),
            'sceneYourWorkspace' => __( 'Your workspace', 'mora-ai' ),
            'sceneConnectWebsite' => __( 'Connect website', 'mora-ai' ),
            'sceneConnecting' => __( 'Connecting…', 'mora-ai' ),
            'sceneKeyNote' => __( 'MoraWP keeps a key for this website, not a WordPress password.', 'mora-ai' ),
            'sceneExpiredTitle' => __( 'This connection request expired', 'mora-ai' ),
            'sceneExpiredBody' => __( 'Open the MoraWP Plugin on your WordPress website to start a new connection.', 'mora-ai' ),
            'sceneWaiting' => __( 'Waiting for WordPress', 'mora-ai' ),
            'fixTitle' => __( 'How to fix it', 'mora-ai' ),
            'fixCheckAgain' => __( 'Come back here and choose Check again.', 'mora-ai' ),
            'fixCheckNow' => __( 'Come back here and choose Check now.', 'mora-ai' ),
            'fixHttpsCertificate' => __( 'Turn on an SSL certificate', 'mora-ai' ),
            'fixHttpsCertificateDetail' => __( 'Do this in your hosting control panel. Most hosts include a free certificate.', 'mora-ai' ),
            'fixHttpsAddress' => __( 'Switch WordPress to https://', 'mora-ai' ),
            'fixHttpsAddressDetail' => __( 'In Settings › General, both addresses must start with https://.', 'mora-ai' ),
            'fixAccountAsk' => __( 'Ask a WordPress administrator to open this page.', 'mora-ai' ),
            'fixAccountConnect' => __( 'They choose Connect to MoraWP and approve this website.', 'mora-ai' ),
            'fixTroubleshoot' => __( 'Open Troubleshoot connection to see what to change.', 'mora-ai' ),
            'fixOnline' => __( 'Make sure the website is online', 'mora-ai' ),
            'fixOnlineDetail' => __( 'It must load for visitors and not be in maintenance mode.', 'mora-ai' ),
            'fixAllow' => __( 'Let MoraWP through', 'mora-ai' ),
            'fixAllowDetail' => __( 'If a firewall, CDN or security plugin protects this website, allow requests with MoraWP’s User-Agent to /wp-json/morawp/v1/.', 'mora-ai' ),
            'fixReconnectStart' => __( 'Choose Reconnect and sign in to MoraWP.', 'mora-ai' ),
            'fixReconnectApprove' => __( 'Approve this website. This page updates by itself.', 'mora-ai' ),
            'fixSecretDisconnect' => __( 'Disconnect this website.', 'mora-ai' ),
            'fixSecretConnect' => __( 'Connect it again with Connect to MoraWP.', 'mora-ai' ),
            'fixSecretSupport' => __( 'Contact support and include the report from Troubleshoot connection.', 'mora-ai' ),
            'fixOpenMoraWP' => __( 'Open this website in MoraWP.', 'mora-ai' ),
            'fixPausedWhy' => __( 'See why Agents are paused, and fix it there.', 'mora-ai' ),
            'fixCopyChoose' => __( 'Choose whether the website moved or the copy is a separate website.', 'mora-ai' ),
            'dismissNotice' => __( 'Dismiss notification', 'mora-ai' ),
            'screenErrorTitle' => __( 'This screen could not be shown', 'mora-ai' ),
            'screenErrorDescription' => __( 'Reload the page to try again. Your connection is not affected.', 'mora-ai' ),
            'screenErrorReload' => __( 'Reload page', 'mora-ai' ),
            'openedInNewTab' => __( 'Opened in a new tab.', 'mora-ai' ),
            'setupRetrying' => __( 'Could not reach your website for a moment. Trying again…', 'mora-ai' ),
            'cancel' => __( 'Cancel', 'mora-ai' ),
            'close' => __( 'Close', 'mora-ai' ),

            'connectTitle' => __( 'Connect your AI agent to this website', 'mora-ai' ),
            'connectDescription' => __( 'Sign in to MoraWP and approve this website. Then connect Claude, ChatGPT, Cursor or another agent, and choose what it can do.', 'mora-ai' ),
            'connect' => __( 'Connect to MoraWP', 'mora-ai' ),
            'connectFineprint' => __( 'No MoraWP account yet? You can create one when you sign in.', 'mora-ai' ),
            'promiseAbilities' => __( 'You choose what agents can do', 'mora-ai' ),
            'promiseSecrets' => __( 'No plugins, users or code', 'mora-ai' ),

            'blockerHttpsTitle' => __( 'This website isn’t using HTTPS', 'mora-ai' ),
            'blockerHttpsDescription' => __( 'MoraWP connects only over HTTPS. Turn it on with your hosting provider, then check again.', 'mora-ai' ),
            'blockerAccountTitle' => __( 'Your WordPress account can’t connect this website', 'mora-ai' ),
            'blockerAccountDescription' => __( 'Ask a WordPress administrator to connect this website.', 'mora-ai' ),
            'checkAgain' => __( 'Check again', 'mora-ai' ),
            'moreToFix' => __( 'There is more than one problem. Troubleshoot lists them all.', 'mora-ai' ),

            'warnRestRestrictions' => __( 'A security plugin may block MoraWP’s requests to this website.', 'mora-ai' ),
            'warnGatewayNetwork' => __( 'This website couldn’t reach MoraWP. Your host may block outgoing connections.', 'mora-ai' ),
            'warnAuthorizationHeader' => __( 'Your host may remove the header MoraWP uses to sign in.', 'mora-ai' ),
            'warnRestLoopback' => __( 'This website’s REST API answered in an unexpected way.', 'mora-ai' ),
            'warnHttps' => __( 'WordPress doesn’t recognize this request as HTTPS.', 'mora-ai' ),

            'pendingTitle' => __( 'Approve this website in MoraWP', 'mora-ai' ),
            /* translators: %s: this website's address. */
            'pendingDescription' => __( 'Approve the request in MoraWP. Check that it shows %s and choose a Workspace. This page updates by itself once you approve.', 'mora-ai' ),
            /* translators: %s: time left before the connection request expires, as minutes:seconds. */
            'pendingTimeLeft' => __( 'Expires in %s', 'mora-ai' ),
            'pendingOpenApproval' => __( 'Open MoraWP again', 'mora-ai' ),
            'pendingFinishingTitle' => __( 'Finishing the connection', 'mora-ai' ),
            'pendingFinishingDescription' => __( 'You approved this website. Mora AI is finishing the connection.', 'mora-ai' ),
            'callbackFailedTitle' => __( 'Approved, but not finished', 'mora-ai' ),
            'callbackFailedDescription' => __( 'MoraWP could not finish setting up this website. Open the request again to retry.', 'mora-ai' ),
            'callbackFailedAction' => __( 'Open the request in MoraWP', 'mora-ai' ),
            'pendingHeldTitle' => __( 'The approval time ran out', 'mora-ai' ),
            'pendingHeldDescription' => __( 'If you already approved this website, go back to the MoraWP tab where you approved it. Choose Check again and return to Mora AI. That works for 24 hours. Otherwise, start again.', 'mora-ai' ),
            'pendingExpiredTitle' => __( 'The request expired', 'mora-ai' ),
            'pendingExpiredDescription' => __( 'Nothing was connected. Start again when you’re ready.', 'mora-ai' ),
            'pendingStaleTitle' => __( 'This request was replaced', 'mora-ai' ),
            'pendingStaleDescription' => __( 'A newer connection attempt started on this website after it. Start again to get a new approval link.', 'mora-ai' ),
            'startAgain' => __( 'Start again', 'mora-ai' ),

            'connectedTitle' => __( 'This website is connected', 'mora-ai' ),
            'connectedReady' => __( 'Agents connected in MoraWP can work on this website.', 'mora-ai' ),
            'help' => __( 'Help', 'mora-ai' ),
            /* translators: %s: how long ago, already in the page language, for example "3 minutes ago". */
            'lastHeard' => __( 'MoraWP last heard from your site %s.', 'mora-ai' ),
            'lastHeardJustNow' => __( 'MoraWP last heard from your site just now.', 'mora-ai' ),
            'checkNow' => __( 'Check now', 'mora-ai' ),
            'openInMoraWP' => __( 'Open in MoraWP', 'mora-ai' ),
            'checkingTitle' => __( 'Checking the connection', 'mora-ai' ),
            'unreachableTitle' => __( 'The last connection check failed', 'mora-ai' ),
            'refreshFailed' => __( 'Verification failed', 'mora-ai' ),
            'refreshFailedDescription' => __( 'Could not refresh the connection status. Check now to try again.', 'mora-ai' ),
            'checkStalled' => __( 'Still checking. Check now to try again.', 'mora-ai' ),
            'repairTitle' => __( 'Reconnect this website', 'mora-ai' ),
            'repairDescription' => Morawp_Connection_Mode::current()->reconnect_notice(),
            'identityRepairDescription' => self::verification_failure_reason( 'site_identity_mismatch' ),
            'reconnect' => __( 'Reconnect', 'mora-ai' ),
            'secretTitle' => __( 'MoraWP can’t open its saved connection', 'mora-ai' ),
            'agentAccessTitle' => __( 'Workspace paused Agents on this website', 'mora-ai' ),
            'agentAccessWorkspace' => __( 'The Workspace paused Agents. Open MoraWP to see why.', 'mora-ai' ),
            'agentAccessWebsite' => __( 'The Workspace paused Agents on this website. Open MoraWP to see why.', 'mora-ai' ),
            'copyDecisionTitle' => __( 'MoraWP found another copy of this website', 'mora-ai' ),
            'copyDecisionDescription' => __( 'The Workspace owner needs to choose in MoraWP whether the website moved or the copy is a separate website.', 'mora-ai' ),

            'disconnect' => __( 'Disconnect website', 'mora-ai' ),
            'disconnectTitle' => __( 'Disconnect this website?', 'mora-ai' ),
            'disconnectDescription' => __( 'This removes the website from your MoraWP Workspace, so you can connect it to another Workspace or account. Agents lose access and the saved signing keys are removed. Its Activity history stays in MoraWP. To pause MoraWP for a while instead, deactivate the plugin.', 'mora-ai' ),

            'troubleshoot' => __( 'Troubleshoot connection', 'mora-ai' ),

            'troubleshootShort' => __( 'Troubleshoot', 'mora-ai' ),
            'diagnosticsDescription' => __( 'These checks show what can stop MoraWP from reaching this website. Running them changes nothing on your website.', 'mora-ai' ),
            'runDiagnostics' => __( 'Run checks again', 'mora-ai' ),
            'copyReport' => __( 'Copy details for MoraWP support', 'mora-ai' ),
            'reportCopied' => __( 'Details copied', 'mora-ai' ),
            'reportCopyFailed' => __( 'Could not copy the report. Try again from a secure browser context.', 'mora-ai' ),
            'diagnosticsFailed' => __( 'The checks could not run. Refresh the page and try again.', 'mora-ai' ),
            'diagnosticsReady' => __( 'Passed', 'mora-ai' ),
            'diagnosticsWarning' => __( 'Review', 'mora-ai' ),
            'diagnosticsUnknown' => __( 'Could not check', 'mora-ai' ),
            'diagnosticsBlock' => __( 'Blocked', 'mora-ai' ),
            'diagnosticsChecking' => __( 'Checking this website…', 'mora-ai' ),
            'diagnosticsFoundTitle' => __( 'Something here can stop MoraWP', 'mora-ai' ),
            'diagnosticsClearTitle' => __( 'Nothing here is stopping MoraWP', 'mora-ai' ),
            'diagnosticsClearDescription' => __( 'If something still does not work, copy the details for MoraWP support and send them to us.', 'mora-ai' ),
            'diagnosticsHostStep' => __( 'Your hosting provider has to make this change. Copy a ready message and send it to them.', 'mora-ai' ),
            /* translators: %s: website address. */
            'diagnosticsHostGreeting' => __( 'Hello, I use the MoraWP plugin on my WordPress website %s. It found a problem that needs a change on your side:', 'mora-ai' ),
            'diagnosticsHostThanks' => __( 'Thank you.', 'mora-ai' ),
            'diagnosticsHostCopy' => __( 'Copy message for your host', 'mora-ai' ),
            'diagnosticsHostCopied' => __( 'Message copied', 'mora-ai' ),
            'diagnosticsOtherChecks' => __( 'Other checks', 'mora-ai' ),
            'reportPrivacy' => __( 'These details include the website address, MoraWP connection IDs, server and PHP versions, and check results, not passwords, tokens, account identities, or raw server responses. Paste them into your message to MoraWP support.', 'mora-ai' ),
        ) );
    }

    /** Also used by the PHP action handlers, so their notices match React's copy. */
    public static function setup_link_copy() {
        return array(
            'setupLinkTitle' => __( 'Connect this website', 'mora-ai' ),
            /* translators: %s: website address the link was made for. */
            'setupLinkBody' => __( 'A MoraWP Workspace asked to connect %s. If you approve, Mora AI will verify signed requests and run approved actions with your WordPress permissions.', 'mora-ai' ),
            'setupLinkWorkspace' => __( 'Workspace', 'mora-ai' ),
            'setupLinkProblemTitle' => __( 'This link can’t be used', 'mora-ai' ),
            'setupLinkDismiss' => __( 'Dismiss', 'mora-ai' ),
            'setupLinkContinue' => __( 'Continue', 'mora-ai' ),
            'setupLinkConsentTitle' => __( 'Review the connection link', 'mora-ai' ),
            'setupLinkConsentBody' => __( 'Continue to send the setup token and your WordPress and home URLs to the configured MoraWP Gateway. You can review the request before approving access.', 'mora-ai' ),
            'setupLinkReading' => __( 'Reading the link…', 'mora-ai' ),
            'setupLinkStandardConnect' => __( 'Connect the standard way', 'mora-ai' ),
            'setupLinkFailedTitle' => __( 'This website wasn’t connected', 'mora-ai' ),
            'setupLinkStartOver' => __( 'Start over', 'mora-ai' ),
            'setupLinkConnect' => __( 'Connect', 'mora-ai' ),
            'setupLinkDecline' => __( 'Not now', 'mora-ai' ),
            'setupLinkDeclineFailed' => __( 'Not now didn’t reach MoraWP. Try again in a moment.', 'mora-ai' ),
            'setupLinkAgent' => __( 'Requesting AI app', 'mora-ai' ),
            'setupLinkWarning' => __( 'Only connect if you or your team asked for this.', 'mora-ai' ),
            'setupLinkWarningDetail' => __( 'This Workspace and its AI apps will be able to read and change this website, within the limits set in MoraWP. If you don’t recognize this Workspace, choose Not now.', 'mora-ai' ),
            'setupLinkInvalid' => __( 'This link expired or was already used. Ask your AI app for a new one.', 'mora-ai' ),
            'setupLinkUnavailable' => __( 'This link is no longer available.', 'mora-ai' ),
            /* translators: %s: the website address requested by the setup link. */
            'setupLinkMismatch' => __( 'This link is for %s, not this website.', 'mora-ai' ),
            'setupLinkMismatchUnknown' => __( 'This link is for another website.', 'mora-ai' ),
            'setupLinkInUse' => __( 'Another connection with this link is in progress.', 'mora-ai' ),
            'setupLinkAccountRefused' => __( "The MoraWP account that sent this link can't add this website right now. Ask them to check MoraWP.", 'mora-ai' ),
            'setupLinkUnsupported' => __( 'This website needs to be connected the standard way.', 'mora-ai' ),
            'setupLinkUncertain' => __( 'MoraWP is checking the connection. Wait a minute, then reload.', 'mora-ai' ),
            'setupLinkAlreadyConnected' => __( 'This website is already connected. Disconnect it before joining another MoraWP account.', 'mora-ai' ),
            'setupLinkNormalPending' => __( 'A standard connection request is already in progress. Finish or cancel it before using this link.', 'mora-ai' ),
            'setupLinkFallback' => __( 'MoraWP needs approval in the standard connection flow. Continue on the approval page.', 'mora-ai' ),
            'confirmConnection' => __( 'Confirm connection', 'mora-ai' ),
            'confirmConnectionTitle' => __( 'Finish connecting this website', 'mora-ai' ),
            'confirmConnectionDescription' => __( 'Agents in this Workspace can use this website once you confirm.', 'mora-ai' ),
            'confirmConnectionRetryDescription' => __( 'The last confirmation did not finish. Confirm again to complete it.', 'mora-ai' ),
            'restoreConnection' => __( 'Restore previous connection', 'mora-ai' ),
            'restoreConnectionTitle' => __( 'Restore the previous connection', 'mora-ai' ),
            'restoreConnectionDescription' => __( 'The new connection did not finish. Agents can keep using this website through the previous one.', 'mora-ai' ),
            'workspaceLabel' => __( 'Workspace', 'mora-ai' ),
            'connectionResolutionError' => __( 'Could not complete the connection action. Reload the page or try again.', 'mora-ai' ),
            'setupLinkError' => __( 'MoraWP could not check this link or finish the connection. Try again in a moment.', 'mora-ai' ),
            'setupLinkWaitingTitle' => __( 'Connecting this website', 'mora-ai' ),
            'setupLinkWaitingDescription' => __( 'Mora AI is finishing the connection. This page updates by itself.', 'mora-ai' ),
            'setupLinkTryAgain' => __( 'Try again', 'mora-ai' ),
        );
    }

    private static function connected_identity( $settings ) {
        $workspace_name = isset( $settings['workspace_name'] ) ? sanitize_text_field( $settings['workspace_name'] ) : '';
        $workspace_icon = $settings['workspace_icon'] ?? 0;
        $account_name = isset( $settings['account_name'] ) ? sanitize_text_field( $settings['account_name'] ) : '';

        return array(
            'accountName' => $account_name ?: ( $workspace_name ?: __( 'MoraWP account', 'mora-ai' ) ),
            'workspaceName' => $workspace_name ?: __( 'MoraWP workspace', 'mora-ai' ),
            'workspaceIcon' => is_int( $workspace_icon ) && $workspace_icon >= 1 && $workspace_icon <= 10 ? $workspace_icon : 0,
        );
    }

    private static function build_site_dashboard_url( $settings ) {
        $site_id = isset( $settings['site_id'] ) ? sanitize_text_field( $settings['site_id'] ) : '';
        if ( ! $site_id ) {
            return Morawp_Admin::DASHBOARD_URL;
        }

        $url = rtrim( Morawp_Admin::SITE_DASHBOARD_URL, '/' ) . '/' . rawurlencode( $site_id );
        $connected_at = isset( $settings['connected_at'] ) ? strtotime( $settings['connected_at'] ) : false;
        // Bootstrap refreshes while setup completes; keep its ready-page link
        // stable through those requests, without adding it to older connections.
        if ( false !== $connected_at && $connected_at <= time() && time() - $connected_at < 5 * MINUTE_IN_SECONDS ) {
            $url = add_query_arg( 'setup', 'new', $url );
        }
        return $url;
    }

}
