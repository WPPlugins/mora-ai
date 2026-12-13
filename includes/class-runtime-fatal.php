<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
/** Request-local observer; never changes the fatal response or retries a mutation. */
final class Morawp_Runtime_Fatal {
    const OPTION = 'morawp_last_fatal';
    const RETENTION = 3 * DAY_IN_SECONDS;
    const RESERVE_BYTES = 128 * 1024;
    const FATAL_PAGE_FILTER = 'wp_php_error_message';
    const ERROR_TYPES = array( E_ERROR => 'E_ERROR', E_PARSE => 'E_PARSE', E_CORE_ERROR => 'E_CORE_ERROR', E_COMPILE_ERROR => 'E_COMPILE_ERROR' );
    const CATEGORIES = array(
        'Cannot redeclare' => array( 'redeclare', 'Cannot redeclare a function or class.' ),
        'Allowed memory size' => array( 'memory_limit', 'PHP memory limit exhausted.' ),
        'Maximum execution time' => array( 'time_limit', 'PHP execution time limit exceeded.' ),
        'Uncaught ' => array( 'uncaught', 'Uncaught PHP error or exception.' ),
        'syntax error' => array( 'syntax', 'PHP syntax error.' ),
    );
    private static $ability = '';
    private static $reserve;
    private static $recorded = false;
    private static $exception;
    private static $authenticated = false;

    public static function init() {
        // Leave enough room to persist a small record after memory exhaustion.
        if ( self::$authenticated ) { return; }
        self::$authenticated = true;
        self::$reserve = str_repeat( ' ', self::RESERVE_BYTES );
        register_shutdown_function( array( __CLASS__, 'shutdown' ) );
        // Core's earlier shutdown handler can exit via wp_die(), preventing
        // later PHP shutdown callbacks. Observe it without changing its output.
        add_filter( self::FATAL_PAGE_FILTER, array( __CLASS__, 'core_error' ), 0, 2 );
    }

    public static function core_error( $message, $error ) {
        self::record( $error );
        return $message;
    }

    public static function ability( $id ) {
        $previous = self::$ability;
        self::$ability = $id;
        return $previous;
    }

    public static function exception( $error ) {
        // Nested Abilities unwind through each caller; preserve the innermost source.
        if ( null !== self::$exception ) { return; }
        self::$exception = array( 'ability' => self::$ability, 'file' => $error->getFile(), 'line' => $error->getLine() );
    }

    public static function shutdown() {
        self::record( error_get_last() );
    }

    private static function record( $error ) {
        try {
            self::$reserve = null;
            if ( ! self::$authenticated || self::$recorded || ! $error || ! isset( self::ERROR_TYPES[ $error['type'] ] ) ) {
                return;
            }
            self::$recorded = true;
            self::persist( self::summarize( $error ) );
        } catch ( \Throwable $ignored ) {
            // Diagnostics must never replace WordPress's original fatal response.
        }
    }

    private static function summarize( $error ) {
        $ability = self::$ability;
        // finally unwinds the Ability context before an uncaught Throwable
        // becomes E_ERROR. Match its source, without retaining its arguments.
        if ( '' === $ability && self::$exception && 0 === strpos( $error['message'], 'Uncaught ' )
            && self::$exception['file'] === $error['file'] && self::$exception['line'] === $error['line'] ) {
            $ability = self::$exception['ability'];
        }
        $component = self::component( $error['file'] );
        // Error text can contain arguments, SQL, passwords and full stack traces.
        // Persist only a recognized engine category and the relative source location.
        $message = 'PHP fatal error (details omitted for privacy).';
        $category = 'fatal';
        foreach ( self::CATEGORIES as $prefix => $summary ) {
            if ( 0 === strpos( $error['message'], $prefix ) ) {
                list( $category, $message ) = $summary;
                break;
            }
        }
        return array(
            'time' => time(), 'ability' => substr( $ability, 0, 160 ),
            'component' => $component['type'], 'slug' => $component['slug'],
            'type' => self::ERROR_TYPES[ $error['type'] ], 'category' => $category,
            'message' => substr( $message . ' ' . $component['file'] . ':' . absint( $error['line'] ), 0, 320 ),
        );
    }

    private static function persist( $record ) {
        // A fatal in save_post can leave a Core Ability transaction open.
        // Its rollback must not erase this record, and we must never commit it.
        // No option API supports a separate database connection.
        global $wpdb;
        // SQLite and other database replacements do not share MySQL's contract.
        if ( ! is_object( $wpdb ) || 'wpdb' !== get_class( $wpdb ) || ! $wpdb->is_mysql ) { return; }
        require_once __DIR__ . '/class-fatal-wpdb.php';
        $diagnostics_db = new Morawp_Fatal_Wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
        if ( ! $diagnostics_db->ready ) { return; }
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bound a fatal-only write if the abandoned transaction holds an option lock.
            $diagnostics_db->query( 'SET SESSION innodb_lock_wait_timeout = 1' );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Independent fatal-only write; wpdb::replace prepares values. Invalidate the option caches after it succeeds.
            $stored = $diagnostics_db->replace( $wpdb->options, array( 'option_name' => self::OPTION, 'option_value' => maybe_serialize( $record ), 'autoload' => 'no' ), array( '%s', '%s', '%s' ) );
        } finally {
            $diagnostics_db->close();
        }
        if ( $stored ) {
            wp_cache_delete( self::OPTION, 'options' );
            wp_cache_delete( 'notoptions', 'options' );
            wp_cache_delete( 'alloptions', 'options' );
        }
    }

    private static function component( $file ) {
        $file = wp_normalize_path( $file );
        foreach ( (array) ( $GLOBALS['wp_plugin_paths'] ?? array() ) as $virtual => $real ) {
            $real = trailingslashit( wp_normalize_path( $real ) );
            if ( 0 === strpos( $file, $real ) ) {
                $file = trailingslashit( wp_normalize_path( $virtual ) ) . substr( $file, strlen( $real ) );
                break;
            }
        }
        $roots = array( 'mu-plugin' => WPMU_PLUGIN_DIR, 'plugin' => WP_PLUGIN_DIR );
        foreach ( wp_get_themes() as $theme ) {
            $root = $theme->get_theme_root();
            if ( is_string( $root ) && '' !== $root ) {
                $roots[ 'theme:' . $root ] = $root;
            }
        }
        $roots['wp_content'] = WP_CONTENT_DIR;
        $roots['core'] = ABSPATH;
        foreach ( $roots as $kind => $root ) {
            $root = trailingslashit( wp_normalize_path( $root ) );
            if ( 0 !== strpos( $file, $root ) ) { continue; }
            $relative = substr( $file, strlen( $root ) );
            // Unexpected path bytes must not turn an error record into a data channel.
            if ( ! preg_match( '~\A[a-zA-Z0-9_./-]{1,240}\z~', $relative ) || false !== strpos( $relative, '..' ) ) { break; }
            $type = 0 === strpos( $kind, 'theme:' ) ? 'theme' : $kind;
            if ( 'wp_content' === $type && in_array( $relative, array( 'object-cache.php', 'advanced-cache.php', 'db.php', 'db-error.php', 'sunrise.php', 'maintenance.php', 'install.php', 'php-error.php', 'fatal-error-handler.php' ), true ) ) {
                $type = 'drop_in';
            }
            return array( 'type' => $type, 'slug' => 'core' === $type ? 'wordpress' : explode( '/', $relative )[0], 'file' => $type . '/' . $relative );
        }
        return array( 'type' => 'unknown', 'slug' => 'unknown', 'file' => '[external file]' );
    }

    public static function recent() {
        $record = get_option( self::OPTION );
        if ( ! is_array( $record ) ) { return null; }
        if ( empty( $record['time'] ) || $record['time'] < time() - self::RETENTION ) {
            delete_option( self::OPTION );
            return null;
        }
        return $record;
    }
}
