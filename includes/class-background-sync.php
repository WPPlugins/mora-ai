<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Report the WordPress address to Gateway without waiting for wp-admin.
 *
 * Gateway identifies a website by its plugin install, so a domain move only
 * keeps the website once a signed sync carries the new address. Every run goes
 * through Morawp_Admin::refresh_connection(), the same fenced reconciliation
 * as Check now. The request-time check reads only autoloaded options and the
 * cron array; all connection state is read inside the cron run.
 */
class Morawp_Background_Sync {
    const RECURRING_EVENT = 'morawp_background_sync';
    const ADDRESS_EVENT = 'morawp_address_sync';
    const REPORTED_ADDRESS_OPTION = 'morawp_reported_address';
    const FAILED_ATTEMPTS_OPTION = 'morawp_address_sync_failures';
    const ADDRESS_SYNC_DELAY = MINUTE_IN_SECONDS;
    const ADDRESS_RETRY_DELAY = 15 * MINUTE_IN_SECONDS;
    const MAX_ADDRESS_RETRY_DELAY = 12 * HOUR_IN_SECONDS;
    const CRON_OVERDUE_MARGIN = 2 * MINUTE_IN_SECONDS;
    const IDENTITY_EVENT = 'morawp_identity_reconnect';
    public static function init() {
        add_action( 'init', array( __CLASS__, 'maybe_schedule' ) );
        add_action( 'update_option_siteurl', array( __CLASS__, 'schedule_address_sync' ), 10, 0 );
        add_action( 'update_option_home', array( __CLASS__, 'schedule_address_sync' ), 10, 0 );
        add_action( self::RECURRING_EVENT, array( Morawp_Admin::class, 'recover_connection_cancellations' ), 5 );
        add_action( self::RECURRING_EVENT, array( __CLASS__, 'run' ) );
        add_action( self::ADDRESS_EVENT, array( __CLASS__, 'run' ) );
    }

    public static function event_overdue( $timestamp, $hook, $event ) {
        // Allow the scheduler a full interval (or the single-job scheduling delay)
        // plus two minutes before competing with system cron/Cavalcade/Cron Control.
        $margin = ! empty( $event['interval'] ) ? (int) $event['interval'] : ( self::ADDRESS_EVENT === $hook ? self::ADDRESS_SYNC_DELAY : 1 );
        return time() - $timestamp > self::CRON_OVERDUE_MARGIN + $margin;
    }

    /** Cron is already an autoloaded option. No connection reads or locks on ordinary traffic. */
    public static function cron_health() {
        $overdue = false;
        foreach ( _get_cron_array() as $timestamp => $hooks ) {
            foreach ( array( self::ADDRESS_EVENT, self::RECURRING_EVENT, self::IDENTITY_EVENT ) as $hook ) {
                foreach ( $hooks[ $hook ] ?? array() as $event ) {
                    $overdue = $overdue || self::event_overdue( (int) $timestamp, $hook, $event );
                }
            }
        }
        return array( 'disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON, 'overdue' => $overdue );
    }

    /**
     * Covers address changes that bypass the option hooks, such as migration
     * tools rewriting the database or a WP_SITEURL constant. The recurring
     * sync is a heartbeat that keeps Gateway's view current between changes.
     */
    public static function maybe_schedule() {
        if ( ! wp_next_scheduled( self::RECURRING_EVENT ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'twicedaily', self::RECURRING_EVENT );
        }
        self::autoload_reported_address();
        if ( ! self::is_reported( self::current_address() ) ) {
            self::schedule_address_sync();
        }
    }

    public static function activate() {
        self::maybe_schedule();
        self::queue_immediate_sync();
    }

    private static function queue_immediate_sync() {
        delete_transient( Morawp_Admin::AUTO_SYNC_COOLDOWN_TRANSIENT );
        wp_clear_scheduled_hook( self::ADDRESS_EVENT );
        self::schedule_address_sync( 0 );
    }

    /** Dispatch outside the handshake response; the cron runner shares the admin sync claim. */
    public static function schedule_connection_sync() {
        wp_clear_scheduled_hook( self::ADDRESS_EVENT );
        self::schedule_address_sync( 0 );
        // spawn_cron uses a nonblocking loopback request, never a Gateway call here.
        if ( ! defined( 'DISABLE_WP_CRON' ) || ! DISABLE_WP_CRON ) {
            add_action( 'shutdown', 'spawn_cron', 10, 0 );
        }
    }

    public static function schedule_address_sync( $delay = self::ADDRESS_SYNC_DELAY ) {
        if ( ! wp_next_scheduled( self::ADDRESS_EVENT ) ) {
            wp_schedule_single_event( time() + $delay, self::ADDRESS_EVENT );
        }
    }

    /**
     * A disconnected site has nothing to report; its next connection request
     * carries the current address, so it counts as reported too.
     */
    public static function run() {
        $address = self::current_address();
        if ( ! self::claim_refresh() ) {
            self::retry_unreported( $address );
            return;
        }
        $result = Morawp_Admin::refresh_connection();
        // A handshake still confirming the connection skipped the sync, so
        // nothing was reported yet.
        if ( 'deferred' === $result['outcome'] ) {
            self::retry_unreported( $address );
            return;
        }
        if ( 'failed' === $result['outcome'] ) {
            self::retry_after_failure( $address );
            return;
        }
        delete_option( self::FAILED_ATTEMPTS_OPTION );
        update_option( self::REPORTED_ADDRESS_OPTION, self::address_fingerprint( $address ), true );
    }

    /**
     * Hosting tools change a domain with a database search-replace, which would
     * also rewrite a stored address and hide the change. A digest survives that,
     * so the next request still sees an unreported address.
     */
    public static function address_fingerprint( $address ) {
        return 'sha256:' . hash( 'sha256', (string) $address );
    }

    /** A missing option costs a query on every request; an autoloaded placeholder costs none. */
    private static function autoload_reported_address() {
        if ( false === get_option( self::REPORTED_ADDRESS_OPTION ) ) {
            add_option( self::REPORTED_ADDRESS_OPTION, '', '', true );
        }
    }

    /** Shares the wp-admin auto-check cooldown so the two never sync together. */
    private static function claim_refresh() {
        return true === Morawp_Admin::claim_sync_cooldown();
    }

    /** Back off from 15 minutes up to the heartbeat interval while Gateway keeps refusing. */
    private static function retry_after_failure( $address ) {
        if ( self::is_reported( $address ) ) {
            return;
        }
        $failures = absint( get_option( self::FAILED_ATTEMPTS_OPTION, 0 ) );
        update_option( self::FAILED_ATTEMPTS_OPTION, $failures + 1, false );
        // Six doublings already pass the cap; bounding the exponent keeps a
        // long outage from overflowing the integer.
        self::schedule_address_sync( min( self::ADDRESS_RETRY_DELAY * 2 ** min( $failures, 6 ), self::MAX_ADDRESS_RETRY_DELAY ) );
    }

    private static function retry_unreported( $address ) {
        if ( ! self::is_reported( $address ) ) {
            self::schedule_address_sync();
        }
    }

    private static function is_reported( $address ) {
        return get_option( self::REPORTED_ADDRESS_OPTION ) === self::address_fingerprint( $address );
    }

    /**
     * Gateway identifies the website by the sync's siteUrl. home_url() is left
     * out: multilingual plugins filter it per request, which would schedule a
     * sync on nearly every page view.
     */
    private static function current_address() {
        return Morawp_Gateway_Client::reported_site_url();
    }
}
