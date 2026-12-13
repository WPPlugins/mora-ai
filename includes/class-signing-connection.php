<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Stored binding metadata shared with the direct edition for takeover. */
final class Morawp_Signing_Connection {
    const MODE = 'wordpress_signing_key';
    const NONCE_PREFIX = 'morawp_runtime_nonce_signing_';
    const DIAGNOSTIC_TRANSIENT = 'morawp_signing_request_failure';

    public static function is_binding( $settings ) {
        return self::MODE === ( $settings['credential_mode'] ?? null );
    }

    public static function clear_nonces() {
        global $wpdb;
        $prefix = $wpdb->esc_like( self::NONCE_PREFIX ) . '%';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Complete cleanup also evicts each WordPress option cache entry.
        $rows = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $prefix ) );
        if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
            return self::clear_error();
        }
        foreach ( $rows as $name ) {
            if ( ! delete_option( $name ) && false !== get_option( $name ) ) {
                return self::clear_error();
            }
        }
        delete_transient( self::DIAGNOSTIC_TRANSIENT );
        return true;
    }

    private static function clear_error() {
        return new WP_Error( 'morawp_runtime_nonce_unavailable', __( 'WordPress could not clear the Mora AI request records. Check the site database, then try again.', 'mora-ai' ), array( 'status' => 503 ) );
    }
}
