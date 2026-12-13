<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

return static function () {
    if ( is_multisite() || ! defined( 'LSCWP_V' ) || version_compare( LSCWP_V, '5.0', '<' )
        || false === has_action( 'litespeed_purge_all' ) ) {
        return array();
    }

    return array(
        'morawp/performance-litespeed-purge-cache' => static function ( $args ) {
            if ( ! current_user_can( 'manage_options' ) ) {
                return Morawp_Directory_Ability::forbidden();
            }
            if ( ! $args['dry_run'] ) {
                try {
                    do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Native LiteSpeed API.
                } catch ( Throwable $error ) {
                    return Morawp_Directory_Ability::indeterminate();
                }
            }
            return array( 'dry_run' => $args['dry_run'], 'dispatched' => ! $args['dry_run'], 'scope' => 'site', 'eviction_verified' => false );
        },
    );
};
