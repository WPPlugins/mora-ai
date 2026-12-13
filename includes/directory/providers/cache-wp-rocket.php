<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

return static function () {
    if ( is_multisite() || ! defined( 'WP_ROCKET_VERSION' ) || version_compare( WP_ROCKET_VERSION, '3.0', '<' )
        || ! function_exists( 'rocket_clean_domain' ) ) {
        return array();
    }

    return array(
        'morawp/performance-wp-rocket-purge-cache' => static function ( $args ) {
            // WP Rocket introduced its dedicated purge capability in 3.4.
            if ( ! current_user_can( 'manage_options' ) || ( version_compare( WP_ROCKET_VERSION, '3.4', '>=' )
                && ! current_user_can( 'rocket_purge_cache' ) ) ) {
                return Morawp_Directory_Ability::forbidden();
            }
            if ( ! $args['dry_run'] ) {
                try {
                    $result = rocket_clean_domain();
                } catch ( Throwable $error ) {
                    return Morawp_Directory_Ability::indeterminate();
                }
                if ( false === $result || is_wp_error( $result ) ) {
                    return Morawp_Directory_Ability::indeterminate();
                }
            }
            return array( 'dry_run' => $args['dry_run'], 'dispatched' => ! $args['dry_run'], 'scope' => 'site', 'eviction_verified' => false );
        },
    );
};
