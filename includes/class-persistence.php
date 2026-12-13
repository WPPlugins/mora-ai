<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$morawp_includes_dir = defined( 'MORAWP_DIR' )
    ? rtrim( MORAWP_DIR, '/\\' ) . '/includes/'
    : __DIR__ . '/';
if ( is_readable( $morawp_includes_dir . 'class-secret-box.php' ) ) {
    require_once $morawp_includes_dir . 'class-secret-box.php';
}
require_once $morawp_includes_dir . 'class-runtime-secret-storage.php';

class Morawp_Persistence {
    const LOCK_POLL_MICROSECONDS = 50000;
    const DEFAULT_LOCK_TTL_SECONDS = 30;
    const DEFAULT_LOCK_WAIT_MILLISECONDS = 2000;
    const MAX_FUTURE_LOCK_SKEW_SECONDS = 300;
    const LOCK_VALUE_PATTERN = '/^([0-9a-f]{32}):(\d+)$/';
    private const ONE_TIME_OPTION_PREFIX = 'morawp_one_time_record_';

    public static function update_option( $option_name, $value ) {
        if ( \Morawp_Runtime_Secret_Storage::owns_option( $option_name ) ) {
            return self::update_runtime_secret_option( $option_name, $value );
        }

        $updated = update_option( $option_name, $value, false );

        if ( $updated || $value === get_option( $option_name, null ) ) {
            return true;
        }

        return new WP_Error(
            'morawp_option_write_failed',
            __( 'MoraWP could not save required state.', 'mora-ai' )
        );
    }

    public static function set_transient( $transient_name, $value, $expiration ) {
        $stored = set_transient( $transient_name, $value, $expiration );

        if ( $stored || $value === get_transient( $transient_name ) ) {
            return true;
        }

        return new WP_Error(
            'morawp_transient_write_failed',
            __( 'MoraWP could not save temporary state.', 'mora-ai' )
        );
    }

    /**
     * Drop this request's cached copy of a database-stored transient, so a
     * read under a lock sees what other requests wrote since. An external
     * object cache is the store itself, so nothing is dropped there.
     */
    public static function forget_cached_transient( $transient_name ) {
        if ( wp_using_ext_object_cache() ) {
            return;
        }
        self::invalidate_option_caches( '_transient_' . $transient_name );
        self::invalidate_option_caches( '_transient_timeout_' . $transient_name );
    }

    /** Per-site options survive eviction and never need to be loaded through the option cache. */
    public static function store_one_time_option( $key, $payload, $expires_at ) {
        self::delete_expired_one_time_options();
        $raw = $expires_at . ':' . maybe_serialize( $payload );
        $inserted = self::insert_nonautoloaded_option( self::ONE_TIME_OPTION_PREFIX . $key, $raw );
        return false === $inserted ? self::concurrent_write_error() : $inserted;
    }

    private static function delete_expired_one_time_options() {
        global $wpdb;

        // Use the indexed namespace and the expiration stored before the payload.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- These internal options are never read through the option cache.
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) <= %d",
                $wpdb->esc_like( self::ONE_TIME_OPTION_PREFIX ) . '%',
                time()
            )
        );
    }

    public static function read_one_time_option( $key ) {
        $name = self::ONE_TIME_OPTION_PREFIX . $key;
        $row = self::read_option_row( $name );
        if ( is_wp_error( $row ) || null === $row ) {
            return $row;
        }

        $raw = $row->option_value;
        $parts = explode( ':', $raw, 2 );
        if ( ! isset( $parts[1] ) || 1 !== preg_match( '/^[0-9]+$/D', $parts[0] ) || (int) $parts[0] <= time() ) {
            return null;
        }

        $payload = maybe_unserialize( $parts[1] );
        return is_array( $payload )
            ? array( 'name' => $name, 'raw' => $raw, 'expires_at' => (int) $parts[0], 'payload' => $payload )
            : null;
    }

    /** Only the request that deletes the exact row under the current lock can use it. */
    public static function consume_one_time_option_owned( $record, $lock_name, $lock_handle ) {
        if ( $record['expires_at'] <= time() ) {
            return false;
        }

        $deleted = self::delete_owned_option_row( $record, $lock_name, $lock_handle );
        if ( 1 !== $deleted ) {
            return false;
        }

        self::invalidate_option_caches( $record['name'], false );
        return $record['expires_at'] > time();
    }

    /**
     * Acquire a cooperative option-backed lock. Returns the owner-bound
     * handle (the exact stored lock value) or a WP_Error when the wait
     * limit is reached or a secure token cannot be generated.
     *
     * The lock value is "<random 32-hex owner token>:<acquired time>" in a
     * non-autoloaded option row. Creation is INSERT IGNORE — never
     * add_option(), which WordPress executes as an upsert and reports
     * success for every concurrent racer. Stale or corrupt holders are
     * taken over with a single compare-and-swap UPDATE on the exact
     * previous value, and release is a compare-and-delete, so an expired
     * holder's late release can never delete a newer holder and token
     * uniqueness rules out same-second ABA. Lock reads bypass the
     * per-request option and notoptions caches with direct $wpdb reads;
     * every write invalidates the option, alloptions, and notoptions
     * caches.
     *
     * Locks are non-reentrant, must never be held across network calls,
     * and must be released with the acquired handle in a finally block.
     */
    public static function acquire_lock( $name, $ttl_seconds = self::DEFAULT_LOCK_TTL_SECONDS, $wait_milliseconds = self::DEFAULT_LOCK_WAIT_MILLISECONDS ) {
        $wait_deadline_ns = hrtime( true ) + ( (int) $wait_milliseconds * 1000000 );

        while ( true ) {
            $holder = self::read_lock_value( $name );
            if ( is_wp_error( $holder ) ) {
                return $holder;
            }

            if ( ! self::holder_is_live( $holder, $ttl_seconds ) ) {
                $handle = self::new_lock_value();
                if ( is_wp_error( $handle ) ) {
                    return $handle;
                }

                $acquired = null === $holder
                    ? self::insert_lock( $name, $handle )
                    : self::compare_and_swap_lock( $name, $holder['value'], $handle );
                if ( is_wp_error( $acquired ) ) {
                    return $acquired;
                }

                if ( $acquired ) {
                    return $handle;
                }
            }

            if ( hrtime( true ) >= $wait_deadline_ns ) {
                return new WP_Error(
                    'morawp_lock_busy',
                    __( 'MoraWP is already updating this state in another request. Please try again.', 'mora-ai' )
                );
            }

            usleep( self::LOCK_POLL_MICROSECONDS );
        }
    }

    /**
     * Release a lock with its acquired handle. Only the exact stored value
     * deletes; an expired or replaced holder releases nothing.
     */
    public static function release_lock( $name, $lock_handle ) {
        if ( ! is_string( $lock_handle ) || 1 !== preg_match( self::LOCK_VALUE_PATTERN, $lock_handle ) ) {
            return;
        }

        self::compare_and_delete_lock( $name, $lock_handle );
    }

    /** Coordinate shared user/network state without changing the caller's site context. */
    public static function with_shared_lock( $name, $callback ) {
        $lock_site = is_multisite() ? get_main_site_id( get_main_network_id() ) : get_current_blog_id();
        $switched = get_current_blog_id() !== (int) $lock_site;
        if ( $switched ) { switch_to_blog( $lock_site ); }
        try {
            $lock = self::acquire_lock( $name, self::DEFAULT_LOCK_TTL_SECONDS, 200 );
        } finally {
            if ( $switched ) { restore_current_blog(); }
        }
        if ( is_wp_error( $lock ) ) {
            if ( 'morawp_lock_busy' === $lock->get_error_code() ) {
                $lock->add_data( array( 'may_have_executed' => false, 'outcome_known' => true, 'retry_safe' => true ) );
            }
            return $lock;
        }
        try {
            return $callback();
        } finally {
            if ( $switched ) { switch_to_blog( $lock_site ); }
            try {
                self::release_lock( $name, $lock );
            } finally {
                if ( $switched ) { restore_current_blog(); }
            }
        }
    }

    /** Read the exact database value and its WordPress-filtered view. */
    public static function read_option_snapshot( $name, $default = false ) {
        self::invalidate_option_caches( $name );
        $row = self::read_option_row( $name );
        if ( is_wp_error( $row ) ) {
            return $row;
        }

        $exists = is_object( $row );
        $raw = $exists ? (string) $row->option_value : null;
        $autoload = $exists ? (string) $row->autoload : null;
        $value = self::snapshot_value( $name, $default, $exists, $raw );
        $projection = \Morawp_Runtime_Secret_Storage::decode_option_value( $name, $value );

        $snapshot = array(
            'autoload' => $autoload,
            'exists' => $exists,
            'name' => $name,
            'raw' => $raw,
            'value' => $projection['value'],
        );
        if ( isset( $projection['runtime_secret_error'] ) ) {
            $snapshot['runtime_secret_error'] = $projection['runtime_secret_error'];
        }
        if ( ! empty( $projection['runtime_secret_needs_migration'] ) ) {
            $snapshot['runtime_secret_needs_migration'] = true;
        }

        return $snapshot;
    }

    /** Read stored bytes without touching the shared option cache or running migrations. */
    public static function read_stored_option( $name, $default = false ) {
        $row = self::read_option_row( $name );
        if ( is_wp_error( $row ) ) {
            return $row;
        }
        return null === $row ? $default : maybe_unserialize( (string) $row->option_value );
    }

    private static function read_option_row( $name ) {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic owner predicates and fresh snapshots require SQL; option caches are maintained explicitly.
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
                $name
            )
        );
        if ( false === $row || ( null === $row && ! empty( $wpdb->last_error ) ) ) {
            return self::option_read_error();
        }

        if ( is_object( $row ) && ( ! property_exists( $row, 'option_value' ) || ! property_exists( $row, 'autoload' ) ) ) {
            return self::option_read_error();
        }

        return $row;
    }

    public static function read_option_value( $name, $default = false ) {
        $snapshot = self::read_option_snapshot( $name, $default );
        if ( is_wp_error( $snapshot ) ) {
            return $snapshot;
        }
        $secret_error = \Morawp_Runtime_Secret_Storage::snapshot_error( $snapshot );
        if ( is_wp_error( $secret_error ) && 'morawp_runtime_secret_migration_required' === $secret_error->get_error_code() ) {
            $migrated = \Morawp_Runtime_Secret_Storage::migrate_legacy_options( 0 );
            if ( is_wp_error( $migrated ) ) {
                return $migrated;
            }

            $snapshot = self::read_option_snapshot( $name, $default );
            if ( is_wp_error( $snapshot ) ) {
                return $snapshot;
            }
            $secret_error = \Morawp_Runtime_Secret_Storage::snapshot_error( $snapshot );
        }
        if ( is_wp_error( $secret_error ) ) {
            return $secret_error;
        }

        return $snapshot['value'];
    }

    public static function get_fresh_option( $name, $default = false ) {
        return self::read_option_value( $name, $default );
    }

    /** Insert a missing option without WordPress's duplicate-key upsert. */
    public static function insert_option_owned( $snapshot, $value, $lock_name, $lock_handle ) {
        if ( ! is_array( $snapshot ) || ! empty( $snapshot['exists'] ) ) {
            return self::concurrent_write_error();
        }

        return self::insert_option_value_owned( $snapshot, $value, $lock_name, $lock_handle );
    }

    /** Write an option only if both its prior bytes and lock owner still match. */
    public static function update_option_owned( $snapshot, $value, $lock_name, $lock_handle ) {
        $write = self::prepare_option_update( $snapshot, $value );
        if ( is_wp_error( $write ) ) {
            return $write;
        }

        if ( ! $write['changed'] ) {
            return self::snapshot_is_current( $snapshot, $lock_name, $lock_handle );
        }

        if ( ! $snapshot['exists'] ) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Mirror core option lifecycle hooks for guarded atomic writes; these hook names belong to WordPress.
            $default_value = apply_filters( 'default_option_' . $snapshot['name'], false, $snapshot['name'], false );
            if ( ! \Morawp_Runtime_Secret_Storage::owns_option( $snapshot['name'] ) && $default_value !== $write['old_value'] ) {
                return self::snapshot_is_current( $snapshot, $lock_name, $lock_handle );
            }
            return self::insert_option_value_owned( $snapshot, $write['value'], $lock_name, $lock_handle );
        }

        global $wpdb;
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Mirror core option lifecycle hooks for guarded atomic writes; these hook names belong to WordPress.
        do_action( 'update_option', $snapshot['name'], $write['old_value'], $write['value'] );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic owner predicates and fresh snapshots require SQL; option caches are maintained explicitly.
        $updated = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$wpdb->options} AS target_option INNER JOIN {$wpdb->options} AS owner_option ON owner_option.option_name = %s AND BINARY owner_option.option_value = BINARY %s SET target_option.option_value = %s, target_option.autoload = %s WHERE target_option.option_name = %s AND BINARY target_option.option_value = BINARY %s",
                $lock_name,
                $lock_handle,
                $write['serialized'],
                self::disabled_autoload_value( $snapshot['name'], $write['storage_value'], $write['serialized'] ),
                $snapshot['name'],
                $snapshot['raw']
            )
        );

        if ( 1 !== (int) $updated ) {
            self::invalidate_option_caches( $snapshot['name'] );
            return false === $updated ? self::option_write_error() : self::concurrent_write_error();
        }

        self::invalidate_option_caches( $snapshot['name'] );
        wp_cache_set( $snapshot['name'], $write['serialized'], 'options' );
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Mirror core option lifecycle hooks for guarded atomic writes; these hook names belong to WordPress.
        do_action( 'update_option_' . $snapshot['name'], $write['old_value'], $write['value'], $snapshot['name'] );
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Mirror core option lifecycle hooks for guarded atomic writes; these hook names belong to WordPress.
        do_action( 'updated_option', $snapshot['name'], $write['old_value'], $write['value'] );
        return true;
    }

    /** Delete only when the stored bytes and lock owner still match. */
    public static function delete_option_owned( $snapshot, $lock_name, $lock_handle ) {
        if ( ! $snapshot['exists'] ) {
            return self::snapshot_is_current( $snapshot, $lock_name, $lock_handle );
        }

        if ( function_exists( 'wp_protect_special_option' ) ) {
            wp_protect_special_option( $snapshot['name'] );
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Mirror core option lifecycle hooks for guarded atomic writes; these hook names belong to WordPress.
        do_action( 'delete_option', $snapshot['name'] );
        $deleted = self::delete_owned_option_row( $snapshot, $lock_name, $lock_handle );

        if ( 1 !== (int) $deleted ) {
            self::invalidate_option_caches( $snapshot['name'] );
            return false === $deleted ? self::option_write_error() : self::concurrent_write_error();
        }

        self::invalidate_option_caches( $snapshot['name'] );
        $notoptions = wp_cache_get( 'notoptions', 'options' );
        $notoptions = is_array( $notoptions ) ? $notoptions : array();
        $notoptions[ $snapshot['name'] ] = true;
        wp_cache_set( 'notoptions', $notoptions, 'options' );
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Mirror core option lifecycle hooks for guarded atomic writes; these hook names belong to WordPress.
        do_action( 'delete_option_' . $snapshot['name'], $snapshot['name'] );
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Mirror core option lifecycle hooks for guarded atomic writes; these hook names belong to WordPress.
        do_action( 'deleted_option', $snapshot['name'] );
        return true;
    }

    private static function delete_owned_option_row( $snapshot, $lock_name, $lock_handle ) {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic owner predicates and fresh snapshots require SQL; option caches are maintained explicitly.
        return $wpdb->query(
            $wpdb->prepare(
                "DELETE target_option FROM {$wpdb->options} AS target_option INNER JOIN {$wpdb->options} AS owner_option ON owner_option.option_name = %s AND BINARY owner_option.option_value = BINARY %s WHERE target_option.option_name = %s AND BINARY target_option.option_value = BINARY %s",
                $lock_name,
                $lock_handle,
                $snapshot['name'],
                $snapshot['raw']
            )
        );
    }

    /** Atomically update multiple existing options under one owner predicate. */
    public static function update_options_owned( $changes, $lock_name, $lock_handle ) {
        $entries = array();
        $updates = array();
        foreach ( $changes as $name => $change ) {
            $snapshot = $change['snapshot'];
            if ( $name !== $snapshot['name'] || ! $snapshot['exists'] ) {
                return new WP_Error( 'morawp_option_snapshot_invalid', __( 'MoraWP could not save required state.', 'mora-ai' ) );
            }

            $write = self::prepare_option_update( $snapshot, $change['value'] );
            if ( is_wp_error( $write ) ) {
                return $write;
            }
            $entry = array( 'snapshot' => $snapshot, 'write' => $write );
            $entries[] = $entry;
            if ( $write['changed'] ) {
                $updates[] = $entry;
            }
        }

        if ( empty( $updates ) ) {
            foreach ( $entries as $entry ) {
                $current = self::snapshot_is_current( $entry['snapshot'], $lock_name, $lock_handle );
                if ( is_wp_error( $current ) ) {
                    return $current;
                }
                if ( ! $current ) {
                    return self::concurrent_write_error();
                }
            }
            return true;
        }

        global $wpdb;
        $joins = array( "{$wpdb->options} AS target_option_0" );
        $sets = array();
        $join_arguments = array();
        $set_arguments = array();
        $where_arguments = array();
        foreach ( $entries as $index => $entry ) {
            $alias = 'target_option_' . $index;
            $snapshot = $entry['snapshot'];
            if ( $index > 0 ) {
                $joins[] = "INNER JOIN {$wpdb->options} AS {$alias} ON {$alias}.option_name = %s AND BINARY {$alias}.option_value = BINARY %s";
                $join_arguments[] = $snapshot['name'];
                $join_arguments[] = $snapshot['raw'];
            }
            if ( $entry['write']['changed'] ) {
                $sets[] = $alias . '.option_value = %s';
                $set_arguments[] = $entry['write']['serialized'];
                $sets[] = $alias . '.autoload = %s';
                $set_arguments[] = self::disabled_autoload_value( $snapshot['name'], $entry['write']['storage_value'], $entry['write']['serialized'] );
            }
        }
        $joins[] = "INNER JOIN {$wpdb->options} AS owner_option ON owner_option.option_name = %s AND BINARY owner_option.option_value = BINARY %s";
        $join_arguments[] = $lock_name;
        $join_arguments[] = $lock_handle;
        $where = array(
            'target_option_0.option_name = %s',
            'BINARY target_option_0.option_value = BINARY %s',
        );
        $where_arguments[] = $entries[0]['snapshot']['name'];
        $where_arguments[] = $entries[0]['snapshot']['raw'];
        $sql = 'UPDATE ' . implode( ' ', $joins ) . ' SET ' . implode( ', ', $sets ) . ' WHERE ' . implode( ' AND ', $where );
        foreach ( $updates as $update ) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Mirror core option lifecycle hooks for guarded atomic writes; these hook names belong to WordPress.
            do_action( 'update_option', $update['snapshot']['name'], $update['snapshot']['value'], $update['write']['value'] );
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Atomic owner predicates and fresh snapshots require SQL; option caches are maintained explicitly. SQL structure uses fixed fragments and integer-generated aliases; all values pass through wpdb::prepare() here.
        $updated = $wpdb->query( $wpdb->prepare( $sql, array_merge( $join_arguments, $set_arguments, $where_arguments ) ) );

        if ( false === $updated || (int) $updated < count( $updates ) ) {
            foreach ( $entries as $entry ) {
                self::invalidate_option_caches( $entry['snapshot']['name'] );
            }
            return false === $updated ? self::option_write_error() : self::concurrent_write_error();
        }

        foreach ( $updates as $update ) {
            $snapshot = $update['snapshot'];
            self::invalidate_option_caches( $snapshot['name'] );
            wp_cache_set( $snapshot['name'], $update['write']['serialized'], 'options' );
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Mirror core option lifecycle hooks for guarded atomic writes; these hook names belong to WordPress.
            do_action( 'update_option_' . $snapshot['name'], $snapshot['value'], $update['write']['value'], $snapshot['name'] );
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Mirror core option lifecycle hooks for guarded atomic writes; these hook names belong to WordPress.
            do_action( 'updated_option', $snapshot['name'], $snapshot['value'], $update['write']['value'] );
        }
        return true;
    }

    private static function prepare_option_update( $snapshot, $value ) {
        $name = $snapshot['name'];
        $old_value = $snapshot['exists']
            ? $snapshot['value']
            : ( \Morawp_Runtime_Secret_Storage::owns_option( $name ) ? false : get_option( $name ) );
        if ( function_exists( 'wp_protect_special_option' ) ) {
            wp_protect_special_option( $name );
        }
        if ( is_object( $value ) ) {
            $value = clone $value;
        }
        $value = sanitize_option( $name, $value );
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Mirror core option lifecycle hooks for guarded atomic writes; these hook names belong to WordPress.
        $value = apply_filters( 'pre_update_option_' . $name, $value, $old_value, $name );
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Mirror core option lifecycle hooks for guarded atomic writes; these hook names belong to WordPress.
        $value = apply_filters( 'pre_update_option', $value, $name, $old_value );
        if ( is_wp_error( $value ) ) {
            return $value;
        }

        $logical_changed = $value !== $old_value && (string) maybe_serialize( $value ) !== (string) maybe_serialize( $old_value );
        if ( ! \Morawp_Runtime_Secret_Storage::owns_option( $name ) ) {
            $serialized = maybe_serialize( $value );
            return array(
                'changed' => $logical_changed,
                'old_value' => $old_value,
                'serialized' => $serialized,
                'storage_value' => $value,
                'value' => $value,
            );
        }
        if ( ! $snapshot['exists'] ) {
            return array(
                'changed' => $logical_changed,
                'old_value' => $old_value,
                'serialized' => maybe_serialize( $value ),
                'storage_value' => $value,
                'value' => $value,
            );
        }
        if ( ! $logical_changed && empty( $snapshot['runtime_secret_needs_migration'] ) ) {
            return array(
                'changed' => false,
                'old_value' => $old_value,
                'serialized' => $snapshot['raw'],
                'storage_value' => maybe_unserialize( $snapshot['raw'] ),
                'value' => $value,
            );
        }

        $storage_value = \Morawp_Runtime_Secret_Storage::encode_option_value( $snapshot, $value );
        if ( is_wp_error( $storage_value ) ) {
            return $storage_value;
        }
        $serialized = maybe_serialize( $storage_value );

        return array(
            'changed' => (string) $serialized !== (string) $snapshot['raw'],
            'old_value' => $old_value,
            'serialized' => $serialized,
            'storage_value' => $storage_value,
            'value' => $value,
        );
    }

    private static function insert_option_value_owned( $snapshot, $value, $lock_name, $lock_handle ) {
        $name = $snapshot['name'];
        if ( function_exists( 'wp_protect_special_option' ) ) {
            wp_protect_special_option( $name );
        }
        if ( is_object( $value ) ) {
            $value = clone $value;
        }
        $value = sanitize_option( $name, $value );
        if ( is_wp_error( $value ) ) {
            return $value;
        }
        $notoptions = wp_cache_get( 'notoptions', 'options' );
        if ( ! \Morawp_Runtime_Secret_Storage::owns_option( $name ) && ( ! is_array( $notoptions ) || ! isset( $notoptions[ $name ] ) ) ) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Mirror core option lifecycle hooks for guarded atomic writes; these hook names belong to WordPress.
            if ( apply_filters( 'default_option_' . $name, false, $name, false ) !== $snapshot['value'] ) {
                return self::concurrent_write_error();
            }
        }

        $storage_value = \Morawp_Runtime_Secret_Storage::encode_option_value( $snapshot, $value );
        if ( is_wp_error( $storage_value ) ) {
            return $storage_value;
        }
        $serialized = maybe_serialize( $storage_value );
        $autoload = self::disabled_autoload_value( $name, $storage_value, $serialized );
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Mirror core option lifecycle hooks for guarded atomic writes; these hook names belong to WordPress.
        do_action( 'add_option', $name, $value );
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic owner predicates and fresh snapshots require SQL; option caches are maintained explicitly.
        $inserted = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) SELECT %s, %s, %s FROM {$wpdb->options} AS owner_option WHERE owner_option.option_name = %s AND BINARY owner_option.option_value = BINARY %s AND NOT EXISTS (SELECT 1 FROM {$wpdb->options} AS target_option WHERE target_option.option_name = %s)",
                $name,
                $serialized,
                $autoload,
                $lock_name,
                $lock_handle,
                $name
            )
        );

        if ( 1 !== (int) $inserted ) {
            self::invalidate_option_caches( $name );
            return false === $inserted ? self::option_write_error() : self::concurrent_write_error();
        }

        self::invalidate_option_caches( $name );
        wp_cache_set( $name, $serialized, 'options' );
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Mirror core option lifecycle hooks for guarded atomic writes; these hook names belong to WordPress.
        do_action( 'add_option_' . $name, $name, $value );
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Mirror core option lifecycle hooks for guarded atomic writes; these hook names belong to WordPress.
        do_action( 'added_option', $name, $value );
        return true;
    }

    private static function update_runtime_secret_option( $option_name, $value ) {
        $lock = self::acquire_lock( \Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }

        try {
            $snapshot = self::read_option_snapshot( $option_name, false );
            if ( is_wp_error( $snapshot ) ) {
                return $snapshot;
            }
            $stored = ! empty( $snapshot['exists'] )
                ? self::update_option_owned( $snapshot, $value, \Morawp_Connection_State::STATE_LOCK, $lock )
                : self::insert_option_owned( $snapshot, $value, \Morawp_Connection_State::STATE_LOCK, $lock );
            return is_wp_error( $stored ) || $stored ? $stored : self::concurrent_write_error();
        } finally {
            self::release_lock( \Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    private static function snapshot_value( $name, $default, $exists, $raw ) {
        if ( ! \Morawp_Runtime_Secret_Storage::owns_option( $name ) ) {
            return get_option( $name, $default );
        }
        if ( $exists ) {
            wp_cache_set( $name, $raw, 'options' );
            return maybe_unserialize( $raw );
        }

        get_option( $name, $default );
        self::remember_missing_option( $name );
        return $default;
    }

    private static function remember_missing_option( $name ) {
        $notoptions = wp_cache_get( 'notoptions', 'options' );
        $notoptions = is_array( $notoptions ) ? $notoptions : array();
        $notoptions[ $name ] = true;
        wp_cache_set( 'notoptions', $notoptions, 'options' );
    }

    private static function snapshot_is_current( $snapshot, $lock_name, $lock_handle ) {
        global $wpdb;
        if ( $snapshot['exists'] ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic owner predicates and fresh snapshots require SQL; option caches are maintained explicitly.
            $current = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT target_option.option_name FROM {$wpdb->options} AS target_option INNER JOIN {$wpdb->options} AS owner_option ON owner_option.option_name = %s AND BINARY owner_option.option_value = BINARY %s WHERE target_option.option_name = %s AND BINARY target_option.option_value = BINARY %s LIMIT 1",
                    $lock_name,
                    $lock_handle,
                    $snapshot['name'],
                    $snapshot['raw']
                )
            );
            if ( ! empty( $wpdb->last_error ) ) {
                return self::option_read_error();
            }
            $matches = is_string( $current ) && $current === $snapshot['name'];
            if ( ! $matches ) {
                self::invalidate_option_caches( $snapshot['name'] );
            }
            return $matches;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic owner predicates and fresh snapshots require SQL; option caches are maintained explicitly.
        $current = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT owner_option.option_name FROM {$wpdb->options} AS owner_option WHERE owner_option.option_name = %s AND BINARY owner_option.option_value = BINARY %s AND NOT EXISTS (SELECT 1 FROM {$wpdb->options} AS target_option WHERE target_option.option_name = %s) LIMIT 1",
                $lock_name,
                $lock_handle,
                $snapshot['name']
            )
        );
        if ( ! empty( $wpdb->last_error ) ) {
            return self::option_read_error();
        }
        $matches = is_string( $current ) && $current === $lock_name;
        if ( ! $matches ) {
            self::invalidate_option_caches( $snapshot['name'] );
        }
        return $matches;
    }

    private static function disabled_autoload_value( $name, $value, $serialized ) {
        if ( function_exists( 'wp_determine_option_autoload_value' ) ) {
            return wp_determine_option_autoload_value( $name, $value, $serialized, false );
        }

        return 'no';
    }

    private static function option_read_error() {
        return new WP_Error( 'morawp_option_read_failed', __( 'MoraWP could not read required state.', 'mora-ai' ) );
    }

    private static function option_write_error() {
        return new WP_Error( 'morawp_option_write_failed', __( 'MoraWP could not save required state.', 'mora-ai' ) );
    }

    public static function concurrent_write_error() {
        return new WP_Error(
            'morawp_concurrent_write',
            __( 'MoraWP could not save because the stored state changed concurrently. Please try again.', 'mora-ai' )
        );
    }

    /**
     * Fast pre-write ownership check. Correctness comes from the guarded
     * writes above; this only avoids starting expensive work with a stale
     * lock.
     */
    public static function verify_lock( $name, $lock_handle ) {
        if ( ! is_string( $lock_handle ) || '' === $lock_handle ) {
            return false;
        }

        $holder = self::read_lock_value( $name );

        return ! is_wp_error( $holder ) && null !== $holder && empty( $holder['corrupt'] ) && $holder['value'] === $lock_handle;
    }

    /**
     * Whether a live holder owns the lock, by the rules acquire_lock() uses
     * to take one over. It only reads, so it never contends with the holder.
     */
    public static function is_lock_held( $name, $ttl_seconds ) {
        $holder = self::read_lock_value( $name );
        return is_wp_error( $holder ) ? $holder : self::holder_is_live( $holder, $ttl_seconds );
    }

    /**
     * A holder is live unless it is missing, corrupt, implausibly far in the
     * future, or older than the lock's TTL; any other holder may be replaced.
     */
    private static function holder_is_live( $holder, $ttl_seconds ) {
        if ( null === $holder || ! empty( $holder['corrupt'] ) ) {
            return false;
        }
        $now = time();
        if ( $holder['acquired_at'] > $now + self::MAX_FUTURE_LOCK_SKEW_SECONDS ) {
            return false;
        }
        return $now < $holder['acquired_at'] || ( $now - $holder['acquired_at'] ) < $ttl_seconds;
    }

    /**
     * Direct database read. get_option() caches misses in the per-request
     * notoptions cache, so polling through it would never observe another
     * process creating the lock row.
     */
    private static function read_lock_value( $name ) {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic owner predicates and fresh snapshots require SQL; option caches are maintained explicitly.
        $raw = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
                $name
            )
        );

        if ( ! empty( $wpdb->last_error ) ) {
            return self::option_read_error();
        }

        if ( null === $raw || false === $raw ) {
            return null;
        }

        if ( 1 !== preg_match( self::LOCK_VALUE_PATTERN, (string) $raw, $match ) ) {
            return array(
                'value'   => (string) $raw,
                'corrupt' => true,
            );
        }

        return array(
            'value'       => (string) $raw,
            'acquired_at' => (int) $match[2],
            'corrupt'     => false,
        );
    }

    private static function new_lock_value() {
        try {
            $token = bin2hex( random_bytes( 16 ) );
        } catch ( Exception $exception ) {
            return new WP_Error(
                'morawp_lock_token_failed',
                __( 'MoraWP could not generate a secure lock token.', 'mora-ai' )
            );
        }

        return $token . ':' . time();
    }

    public static function insert_lock( $name, $handle ) {
        return self::insert_nonautoloaded_option( $name, $handle );
    }

    private static function insert_nonautoloaded_option( $name, $raw ) {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic owner predicates and fresh snapshots require SQL; option caches are maintained explicitly.
        $inserted = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
                $name,
                $raw
            )
        );

        if ( false === $inserted ) {
            return self::option_write_error();
        }

        if ( 1 === (int) $inserted ) {
            self::invalidate_option_caches( $name, false );
            return true;
        }

        return false;
    }

    private static function compare_and_swap_lock( $name, $previous_value, $handle ) {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic owner predicates and fresh snapshots require SQL; option caches are maintained explicitly.
        $updated = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s",
                $handle,
                $name,
                $previous_value
            )
        );

        if ( false === $updated ) {
            return self::option_write_error();
        }

        if ( 1 === (int) $updated ) {
            self::invalidate_option_caches( $name, false );
            return true;
        }

        return false;
    }

    private static function compare_and_delete_lock( $name, $previous_value ) {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic owner predicates and fresh snapshots require SQL; option caches are maintained explicitly.
        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name = %s AND BINARY option_value = BINARY %s",
                $name,
                $previous_value
            )
        );

        if ( false === $deleted ) {
            return self::option_write_error();
        }

        if ( 1 === (int) $deleted ) {
            self::invalidate_option_caches( $name, false );
        }
    }

    private static function invalidate_option_caches( $name, $autoloaded = true ) {
        wp_cache_delete( $name, 'options' );
        if ( $autoloaded ) {
            wp_cache_delete( 'alloptions', 'options' );
        }

        $notoptions = wp_cache_get( 'notoptions', 'options' );
        if ( is_array( $notoptions ) && isset( $notoptions[ $name ] ) ) {
            unset( $notoptions[ $name ] );
            wp_cache_set( 'notoptions', $notoptions, 'options' );
        }
    }
}
