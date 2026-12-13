<?php

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

// Bulk removal can load multiple copies in one process.
$GLOBALS['morawp_uninstall_dir'] = __DIR__;

/*
 * Copies of the plugin share one connection and its options.
 * WordPress deletes a plugin's folder only after its uninstall
 * script runs, so while another MoraWP install exists on disk this copy
 * leaves the shared state alone. Installs are counted by their real path (a
 * symlink to the same folder is the same install) from a literal directory
 * listing, not WP_UNINSTALL_PLUGIN (WP-CLI keeps the first plugin's value in a
 * bulk uninstall), the cached get_plugins() inventory or folder names. An
 * unreadable main file counts as an install: keep state when unsure. This runs
 * before any helper is declared, so an older copy removed next in the same
 * process can still declare its own helpers.
 */
$morawp_other_install_survives = static function () {
    $plugins_dir = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : dirname( __DIR__ );
    $entries = scandir( $plugins_dir );
    if ( false === $entries ) {
        return true; // The folder cannot be listed: keep shared state when unsure.
    }
    $installs = array();
    foreach ( $entries as $entry ) {
        $main_file = $plugins_dir . '/' . $entry . '/morawp.php';
        if ( '.' === $entry || '..' === $entry || ! file_exists( $main_file ) ) {
            continue;
        }
        // The edition guard precedes the constants; allow room for its bootstrap code.
        $head = is_readable( $main_file ) ? (string) file_get_contents( $main_file, false, null, 0, 16384 ) : null;
        if ( null === $head || false !== strpos( $head, "define( 'MORAWP_VERSION'" ) ) {
            $real = realpath( $plugins_dir . '/' . $entry );
            $installs[ false === $real ? $entry : $real ] = true;
        }
    }
    // Compare against this copy's real folder rather than counting it: a
    // damaged copy may lack the define and still run this uninstaller.
    $running = realpath( __DIR__ );
    unset( $installs[ false === $running ? __DIR__ : $running ] );
    return array() !== $installs;
};
if ( $morawp_other_install_survives() ) {
    return;
}

// Legacy copies leave global helpers with older signatures and cleanup semantics.
// Keep this family independent so the current copy always uses its own contract.

if ( ! function_exists( 'morawp_uninstall_v2_includes' ) ) :

function morawp_uninstall_v2_includes( $file ) {
    return $GLOBALS['morawp_uninstall_dir'] . '/includes/' . $file;
}

endif;

if ( ! function_exists( 'morawp_uninstall_v2_notify_disconnect' ) ) :

/** Notification must never prevent the independent credential and option cleanup below. */
function morawp_uninstall_v2_notify_disconnect( $settings, $deadline = null ) {
    if ( ! is_array( $settings ) || empty( $settings['site_id'] ) || empty( $settings['connection_request_id'] ) ) {
        return;
    }
    // Keep the same signed, best-effort per-site lifecycle notification.
    try {
        $dependencies = array(
            'Morawp_Secret_Box' => 'class-secret-box.php',
            'Morawp_Runtime_Secret_Storage' => 'class-runtime-secret-storage.php',
            'Morawp_Persistence' => 'class-persistence.php',
            'Morawp_Connection_State' => 'class-connection-state.php',
            'Morawp_Gateway_Client' => 'class-gateway-client.php',
        );
        // Check the full closure first, including files loaded by notification.
        $readable_files = array_merge( $dependencies, array(
            'class-secure-random.php',
            'class-signing-connection.php',
            'class-signing-protocol.php',
            'class-direct-lifecycle.php',
        ) );
        foreach ( $readable_files as $file ) {
            if ( ! is_readable( morawp_uninstall_v2_includes( $file ) ) ) {
                return;
            }
        }
        foreach ( $dependencies as $class => $file ) {
            if ( ! class_exists( $class ) ) {
                require_once morawp_uninstall_v2_includes( $file );
            }
            if ( ! class_exists( $class ) ) {
                return;
            }
        }
        $bindings = array();
        if ( Morawp_Connection_State::is_staged_signing_binding( $settings ) ) {
            foreach ( array( 'class-connection-service.php', 'class-connection-access.php' ) as $file ) {
                if ( ! is_readable( morawp_uninstall_v2_includes( $file ) ) ) {
                    return;
                }
            }
            require_once morawp_uninstall_v2_includes( 'class-connection-service.php' );
            $bindings = Morawp_Connection_State::clear( Morawp_Connection_Service::sync_expectation( $settings ), true );
            if ( is_wp_error( $bindings ) ) {
                return;
            }
        }

        $timeout = Morawp_Gateway_Client::SHORT_REQUEST_TIMEOUT_SECONDS;
        if ( null !== $deadline ) {
            $timeout = min( $timeout, max( 0.01, $deadline - microtime( true ) ) );
        }
        Morawp_Gateway_Client::notify_terminal_disconnect(
            $timeout,
            $bindings['candidate'] ?? null,
            $bindings['previous'] ?? null
        );
    } catch ( Throwable $error ) {
        // Offline, damaged, or undecryptable installs still run local uninstall cleanup.
    }
}

endif;

if ( ! function_exists( 'morawp_uninstall_v2_site' ) ) :

function morawp_uninstall_v2_site( $deadline = null ) {
    $settings = get_option( 'morawp_settings', array() );
    morawp_uninstall_v2_notify_disconnect( $settings, $deadline );
    // A staged signing disconnect may already have cleared the binding and its credentials.
    $settings = get_option( 'morawp_settings', array() );
    $recovery = get_option( 'morawp_connection_recovery', array() );
    $state_file = morawp_uninstall_v2_includes( 'class-connection-state.php' );
    if ( ! class_exists( 'Morawp_Connection_State' ) && is_readable( $state_file ) ) {
        require_once $state_file;
    }
    $remaining = class_exists( 'Morawp_Connection_State' )
        ? Morawp_Connection_State::revoke_application_password_records( Morawp_Connection_State::application_password_records( $settings, $recovery ) )
        : array();
    if ( $remaining ) {
        update_option( 'morawp_settings', array( 'revocation_pending' => $remaining ), false );
    } else {
        delete_option( 'morawp_settings' );
    }
    // This and the deletes below also clear keys only direct MoraWP writes, so switching editions leaves nothing behind.
    delete_option( 'morawp_admin_access_sessions' );
    delete_option( 'morawp_app_password_policy' );
    delete_option( 'morawp_connection_policy_lock' );
    delete_option( 'morawp_agent_secrets' );

    $identity_receipts = get_option( 'morawp_identity_receipts', array() );
    if ( is_array( $identity_receipts ) ) {
        foreach ( array_keys( $identity_receipts['decisions'] ?? array() ) as $decision_id ) {
            wp_clear_scheduled_hook( 'morawp_identity_reconnect', array( $decision_id ) );
        }
    }
    delete_option( 'morawp_identity_receipts' );
    delete_option( 'morawp_pending_connection' );
    wp_clear_scheduled_hook( 'morawp_retry_connection_cancel' );
    delete_option( 'morawp_pending_connection_cancellation' );
    delete_option( 'morawp_setup_links' );
    delete_option( 'morawp_connection_recovery' );
    delete_option( 'morawp_admin_access_usage_queue' );
    delete_option( 'morawp_admin_access_usage_dropped' );
    delete_option( 'morawp_admin_access_usage_lock' );
    delete_option( 'morawp_instance_id_lock' );
    delete_option( 'morawp_connection_state_lock' );
    delete_option( 'morawp_auto_sync_claim_lock' );
    delete_option( 'morawp_connection_attempt_seq' );
    delete_option( 'morawp_nonce_cleanup_next_at' );
    delete_transient( 'morawp_signing_request_failure' );
    delete_option( 'morawp_security_audit_log' );
    delete_option( 'morawp_security_audit_lock' );
    delete_option( 'morawp_instance_id' );
    delete_option( 'morawp_reported_address' );
    delete_option( 'morawp_address_sync_failures' );
    delete_option( 'morawp_last_fatal' );
    delete_option( 'morawp_cron_fallback_lock' );
    delete_option( 'morawp_wp_cli_jobs' );
    delete_option( 'morawp_gutenberg_batch_ids' );
    delete_option( 'morawp_storage_migrated_v1' );
    delete_option( 'morawp_runtime_secret_storage_v1' );
    delete_option( 'morawp_gutenberg_state_lock' );
    delete_option( 'morawp_wpcore_replace_lock' );
    delete_option( 'morawp_wpcore_user_admin_lock' );
    delete_option( 'mora_connector_settings' );
    delete_option( 'mora_connector_pending_connection' );
    delete_option( 'mora_connector_instance_id' );
    delete_option( 'mora_wp_cli_jobs' );
    delete_option( 'mora_gutenberg_batch_ids' );
    $cached_release = get_site_transient( 'morawp_plugin_release_stable' );
    if ( is_array( $cached_release ) && isset( $cached_release['version'] ) && is_string( $cached_release['version'] ) ) {
        delete_site_transient( 'morawp_plugin_release_' . $cached_release['version'] );
    }
    delete_site_transient( 'morawp_plugin_release_stable' );
    wp_clear_scheduled_hook( 'morawp_flush_admin_access_usage' );
    wp_clear_scheduled_hook( 'morawp_background_sync' );
    wp_clear_scheduled_hook( 'morawp_address_sync' );
    wp_clear_scheduled_hook( 'morawp_theme_drafts_cleanup' );
    delete_transient( 'morawp_wp_cli_runner' );
    delete_transient( 'morawp_auto_sync_cooldown' );
    delete_transient( 'morawp_activation_redirect' );
    delete_transient( 'morawp_connection_request_expired' );
    delete_transient( 'morawp_connection_completing' );
    delete_transient( 'morawp_setup_completing' );
    delete_transient( 'morawp_admin_access_usage_flush' );
    delete_transient( 'mora_connector_activation_redirect' );
    delete_metadata( 'user', 0, '_morawp_admin_notices', '', true );
    delete_metadata( 'user', 0, '_morawp_dismissed_notices', '', true );
    delete_metadata( 'user', 0, '_morawp_degraded_notice_dismissed', '', true );
    delete_metadata( 'user', 0, '_mora_connector_admin_notices', '', true );
    delete_metadata( 'user', 0, '_mora_connector_dismissed_notices', '', true );
    delete_metadata( 'user', 0, '_mora_connector_degraded_notice_dismissed', '', true );

    $option_prefixes = array(
        '_transient_morawp_',
        '_transient_timeout_morawp_',
        '_transient_morawp_diagnostics_',
        '_transient_timeout_morawp_diagnostics_',
        'morawp_diagnostics_',
        '_transient_morawp_admin_access_',
        '_transient_timeout_morawp_admin_access_',
        '_transient_morawp_wp_cli_job_',
        '_transient_timeout_morawp_wp_cli_job_',
        '_transient_morawp_wp_cli_probe_',
        '_transient_timeout_morawp_wp_cli_probe_',
        '_transient_morawp_upload_',
        '_transient_timeout_morawp_upload_',
        '_transient_morawp_gutenberg_batch_',
        '_transient_timeout_morawp_gutenberg_batch_',
        'morawp_one_time_lock_',
        'morawp_one_time_record_',
        'morawp_runtime_nonce_',
        'morawp_callback_lock_',
        '_transient_mora_admin_access_',
        '_transient_timeout_mora_admin_access_',
        '_transient_mora_upload_',
        '_transient_timeout_mora_upload_',
        '_transient_mora_gutenberg_batch_',
        '_transient_timeout_mora_gutenberg_batch_',
        'mora_one_time_lock_',
        'mora_runtime_nonce_',
        'mora_connector_callback_lock_',
    );

    if ( ! is_multisite() ) {
        $option_prefixes[] = '_site_transient_morawp_';
        $option_prefixes[] = '_site_transient_timeout_morawp_';
        $option_prefixes[] = '_site_transient_morawp_plugin_release_';
        $option_prefixes[] = '_site_transient_timeout_morawp_plugin_release_';
        $option_prefixes[] = '_site_transient_morawp_integrity_';
        $option_prefixes[] = '_site_transient_timeout_morawp_integrity_';
        $option_prefixes[] = '_site_transient_mora_connector_integrity_';
        $option_prefixes[] = '_site_transient_timeout_mora_connector_integrity_';
    }

    morawp_uninstall_v2_delete_option_prefixes( $option_prefixes );
}

endif;

if ( ! function_exists( 'morawp_uninstall_v2_delete_option_prefixes' ) ) :

function morawp_uninstall_v2_delete_option_prefixes( $prefixes ) {
    global $wpdb;

    foreach ( $prefixes as $prefix ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core has no prefix enumeration API; uninstall reads names once and deletes through the options APIs.
        $names = $wpdb->get_col( $wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like( $prefix ) . '%'
        ) );
        foreach ( (array) $names as $name ) {
            if ( 0 !== strpos( $name, $prefix ) ) continue;
            if ( 0 === strpos( $name, '_site_transient_timeout_' ) ) {
                delete_site_transient( substr( $name, strlen( '_site_transient_timeout_' ) ) );
            } elseif ( 0 === strpos( $name, '_site_transient_' ) ) {
                delete_site_transient( substr( $name, strlen( '_site_transient_' ) ) );
            } elseif ( 0 === strpos( $name, '_transient_timeout_' ) ) {
                delete_transient( substr( $name, strlen( '_transient_timeout_' ) ) );
            } elseif ( 0 === strpos( $name, '_transient_' ) ) {
                delete_transient( substr( $name, strlen( '_transient_' ) ) );
            }
            // External-cache mode can leave an older database transient behind.
            delete_option( $name );
        }
    }
}

endif;

if ( ! function_exists( 'morawp_uninstall_v2_delete_network_transient_prefixes' ) ) :

function morawp_uninstall_v2_delete_network_transient_prefixes() {
    global $wpdb;

    if ( ! is_multisite() ) {
        return;
    }

    foreach ( array( '_site_transient_morawp_', '_site_transient_timeout_morawp_', '_site_transient_mora_connector_integrity_', '_site_transient_timeout_mora_connector_integrity_' ) as $prefix ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core has no prefix enumeration API; uninstall reads names once and deletes through the options APIs.
        $names = $wpdb->get_col( $wpdb->prepare(
            "SELECT meta_key FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key LIKE %s",
            get_current_network_id(),
            $wpdb->esc_like( $prefix ) . '%'
        ) );
        foreach ( (array) $names as $name ) {
            if ( 0 !== strpos( $name, $prefix ) ) continue;
            $base = 0 === strpos( $name, '_site_transient_timeout_' ) ? '_site_transient_timeout_' : '_site_transient_';
            delete_site_transient( substr( $name, strlen( $base ) ) );
            delete_site_option( $name );
        }
    }
}

endif;

if ( ! function_exists( 'morawp_uninstall_v2_deadline' ) ) :

/** Reserve cleanup time without changing the host's execution limit. */
function morawp_uninstall_v2_deadline() {
    $limit = (int) ini_get( 'max_execution_time' );
    $started = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) && is_scalar( $_SERVER['REQUEST_TIME_FLOAT'] ) ? filter_var( wp_unslash( (string) $_SERVER['REQUEST_TIME_FLOAT'] ), FILTER_VALIDATE_FLOAT ) : false;
    $started = false !== $started && $started > 0 ? $started : microtime( true );
    $remaining = $limit > 0 ? max( 0, $limit - ( microtime( true ) - $started ) ) : 20;

    return microtime( true ) + min( 15, $remaining - min( 5, $remaining / 2 ) );
}

endif;

if ( ! function_exists( 'morawp_uninstall_v2_network' ) ) :

/** Bound each uninstall request; core retains the plugin files when we abort. */
function morawp_uninstall_v2_network() {
    $deadline = morawp_uninstall_v2_deadline();
    $after = (int) get_site_option( 'morawp_uninstall_after', 0 );
    $completed = 0;
    add_filter( 'sites_clauses', 'morawp_uninstall_v2_sites_after', 10, 2 );
    try {
        do {
            $site_ids = get_sites(
                array(
                    'fields' => 'ids',
                    'number' => 100,
                    'orderby' => 'id',
                    'order' => 'ASC',
                    'morawp_uninstall_after' => $after,
                )
            );
            foreach ( $site_ids as $site_id ) {
                if ( $completed > 0 && microtime( true ) >= $deadline ) {
                    wp_die( esc_html__( 'MoraWP network uninstall paused at its time budget. Retry uninstall to continue.', 'mora-ai' ) );
                }
                switch_to_blog( $site_id );
                try {
                    morawp_uninstall_v2_site( $deadline );
                } finally {
                    restore_current_blog();
                }
                $after = (int) $site_id;
                ++$completed;
                update_site_option( 'morawp_uninstall_after', $after );
                if ( $after !== (int) get_site_option( 'morawp_uninstall_after', 0 ) ) {
                    wp_die( esc_html__( 'MoraWP could not save uninstall progress. Retry uninstall to continue.', 'mora-ai' ) );
                }
            }
        } while ( count( $site_ids ) === 100 );
        morawp_uninstall_v2_delete_network_transient_prefixes();
        delete_site_option( 'morawp_uninstall_after' );
    } finally {
        remove_filter( 'sites_clauses', 'morawp_uninstall_v2_sites_after', 10 );
    }
}

endif;

if ( ! function_exists( 'morawp_uninstall_v2_sites_after' ) ) :

/** Keyset pagination tolerates deleted sites between uninstall attempts. */
function morawp_uninstall_v2_sites_after( $clauses, $query ) {
    global $wpdb;
    if ( isset( $query->query_vars['morawp_uninstall_after'] ) ) {
        $clauses['where'] .= ( empty( $clauses['where'] ) ? '' : ' AND ' ) . $wpdb->prepare( "{$wpdb->blogs}.blog_id > %d", $query->query_vars['morawp_uninstall_after'] );
    }
    return $clauses;
}

endif;

if ( is_multisite() && function_exists( 'get_sites' ) && function_exists( 'switch_to_blog' ) ) {
    morawp_uninstall_v2_network();
} else {
    morawp_uninstall_v2_site();
}

// Keep uninstall independent of the active plugin bootstrap.
delete_site_option( 'morawp_plugin_visibility' );
delete_option( 'morawp_plugin_visibility_lock' );
