<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * One-time upgrade of legacy mora_connector_* WordPress stored-state keys to
 * the current morawp_* keys. Idempotent: a second run never overwrites a
 * populated new key or resurrects a deleted old key.
 */
class Morawp_Storage_Migration {
    const FLAG_OPTION = 'morawp_storage_migrated_v1';

    /**
     * Legacy option / transient / user-meta renames.
     *
     * Options and transients map old key => new key. User meta uses the same
     * shape. Transient integrity prefixes are handled separately because the
     * versioned suffix is dynamic.
     *
     * @return array{options: array<string,string>, transients: array<string,string>, user_meta: array<string,string>}
     */
    public static function key_map() {
        return array(
            'options' => array(
                'mora_connector_settings' => 'morawp_settings',
                'mora_connector_pending_connection' => 'morawp_pending_connection',
                'mora_connector_instance_id' => 'morawp_instance_id',
            ),
            'transients' => array(
                'mora_connector_activation_redirect' => 'morawp_activation_redirect',
            ),
            'user_meta' => array(
                '_mora_connector_admin_notices' => '_morawp_admin_notices',
                '_mora_connector_dismissed_notices' => '_morawp_dismissed_notices',
                '_mora_connector_degraded_notice_dismissed' => '_morawp_degraded_notice_dismissed',
            ),
        );
    }

    public static function maybe_run() {
        $flag_value = 'autoloaded:' . MORAWP_VERSION;
        $completed = get_option( self::FLAG_OPTION );
        if ( $completed ) {
            if ( $completed !== $flag_value ) {
                // update_option changes autoload only when the stored value changes.
                update_option( self::FLAG_OPTION, $flag_value, true );
            }
            return;
        }

        $migrated = self::run();
        if ( is_wp_error( $migrated ) ) {
            return $migrated;
        }
        update_option( self::FLAG_OPTION, $flag_value, true );
        return true;
    }

    /**
     * Run the migration. Safe to call more than once.
     */
    public static function run() {
        $map = self::key_map();

        foreach ( $map['options'] as $old_key => $new_key ) {
            $migrated = self::migrate_option( $old_key, $new_key );
            if ( is_wp_error( $migrated ) ) {
                return $migrated;
            }
        }

        foreach ( $map['transients'] as $old_key => $new_key ) {
            self::migrate_transient( $old_key, $new_key );
        }

        foreach ( $map['user_meta'] as $old_key => $new_key ) {
            self::migrate_user_meta( $old_key, $new_key );
        }

        $callback_locks_migrated = self::migrate_callback_lock_options();
        if ( is_wp_error( $callback_locks_migrated ) ) {
            return $callback_locks_migrated;
        }
        $integrity_migrated = self::migrate_integrity_transients();
        if ( is_wp_error( $integrity_migrated ) ) {
            return $integrity_migrated;
        }
        return true;
    }

    private static function migrate_option( $old_key, $new_key ) {
        $old_value = get_option( $old_key, null );
        if ( null === $old_value ) {
            return true;
        }

        $new_exists = false;
        if ( Morawp_Runtime_Secret_Storage::owns_option( $new_key ) ) {
            $new_snapshot = Morawp_Persistence::read_option_snapshot( $new_key, null );
            if ( is_wp_error( $new_snapshot ) ) {
                return $new_snapshot;
            }
            $new_exists = ! empty( $new_snapshot['exists'] );
        } else {
            $new_exists = null !== get_option( $new_key, null );
        }
        if ( ! $new_exists ) {
            $stored = Morawp_Persistence::update_option( $new_key, $old_value );
            if ( is_wp_error( $stored ) ) {
                return $stored;
            }
        }

        delete_option( $old_key );
        return true;
    }

    private static function migrate_transient( $old_key, $new_key ) {
        $old_value = get_transient( $old_key );
        if ( false === $old_value ) {
            return;
        }

        if ( false === get_transient( $new_key ) ) {
            set_transient( $new_key, $old_value, 5 * MINUTE_IN_SECONDS );
        }

        delete_transient( $old_key );
    }

    private static function migrate_user_meta( $old_key, $new_key ) {
        $user_ids = get_users(
            array(
                'fields' => 'ID',
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One-time migration must enumerate every user with this legacy meta key; limiting the query would skip stored data.
                'meta_key' => $old_key,
                'number' => -1,
            )
        );
        if ( ! is_array( $user_ids ) ) {
            return;
        }
        foreach ( $user_ids as $user_id ) {
            self::migrate_one_user_meta( absint( $user_id ), $old_key, $new_key );
        }
    }

    private static function migrate_one_user_meta( $user_id, $old_key, $new_key ) {
        if ( $user_id <= 0 ) {
            return;
        }

        $old_value = get_user_meta( $user_id, $old_key, true );
        if ( '' === $old_value || null === $old_value || false === $old_value ) {
            delete_user_meta( $user_id, $old_key );
            return;
        }

        $existing = get_user_meta( $user_id, $new_key, true );
        if ( '' === $existing || null === $existing || false === $existing || array() === $existing ) {
            update_user_meta( $user_id, $new_key, $old_value );
        }

        delete_user_meta( $user_id, $old_key );
    }

    /**
     * Rename mora_connector_callback_lock_* option keys to morawp_callback_lock_*.
     */
    private static function migrate_callback_lock_options() {
        foreach ( self::option_names_with_prefix( 'mora_connector_callback_lock_' ) as $old_name ) {
            $suffix = substr( $old_name, strlen( 'mora_connector_callback_lock_' ) );
            $migrated = self::migrate_option( $old_name, 'morawp_callback_lock_' . $suffix );
            if ( is_wp_error( $migrated ) ) {
                return $migrated;
            }
        }
        return true;
    }

    /**
     * Copy versioned integrity site-transients from the legacy prefix to the
     * current morawp_integrity_ prefix, then drop the legacy keys.
     */
    private static function migrate_integrity_transients() {
        $pairs = array(
            '_site_transient_mora_connector_integrity_' => '_site_transient_morawp_integrity_',
            '_site_transient_timeout_mora_connector_integrity_' => '_site_transient_timeout_morawp_integrity_',
        );

        foreach ( $pairs as $old_prefix => $new_prefix ) {
            foreach ( self::option_names_with_prefix( $old_prefix ) as $old_name ) {
                $suffix = substr( $old_name, strlen( $old_prefix ) );
                $migrated = self::migrate_option( $old_name, $new_prefix . $suffix );
                if ( is_wp_error( $migrated ) ) {
                    return $migrated;
                }
            }
        }
        return true;
    }

    /**
     * @return string[]
     */
    private static function option_names_with_prefix( $prefix ) {
        global $wpdb;

        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->options ) || ! method_exists( $wpdb, 'get_col' ) ) {
            return array();
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $names = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like( $prefix ) . '%'
            )
        );

        return is_array( $names ) ? array_map( 'strval', $names ) : array();
    }
}
