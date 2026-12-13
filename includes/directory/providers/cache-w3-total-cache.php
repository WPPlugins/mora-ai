<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/editorial.php';

final class Morawp_Directory_W3_Total_Cache {
    public static function purge_cache( $args ) {
        if ( ! \W3TC\Util_Capability::can_flush_all() ) {
            return Morawp_Directory_Ability::forbidden();
        }
        if ( ! $args['dry_run'] ) {
            try {
                $result = w3tc_flush_all();
            } catch ( Throwable $error ) {
                return Morawp_Directory_Ability::indeterminate();
            }
            if ( false === $result || is_wp_error( $result ) ) {
                return Morawp_Directory_Ability::indeterminate();
            }
        }
        return array( 'dry_run' => $args['dry_run'], 'dispatched' => ! $args['dry_run'], 'scope' => 'site', 'eviction_verified' => false );
    }

    public static function purge_post( $args ) {
        $post_id = $args['post_id'];
        if ( ! \W3TC\Util_Capability::can_flush_post_id( $post_id ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        if ( ! Morawp_Directory_Editorial::post( $post_id, 'edit_post' ) ) {
            return Morawp_Directory_Ability::missing();
        }
        if ( ! $args['dry_run'] ) {
            try {
                $result = w3tc_flush_post( $post_id );
            } catch ( Throwable $error ) {
                return Morawp_Directory_Ability::indeterminate();
            }
            if ( false === $result || is_wp_error( $result ) ) {
                return Morawp_Directory_Ability::indeterminate();
            }
        }
        return array(
            'dry_run' => $args['dry_run'], 'post_id' => $post_id, 'dispatched' => ! $args['dry_run'],
            'scope' => 'post', 'eviction_verified' => false,
        );
    }
}

return static function () {
    if ( is_multisite() || ! defined( 'W3TC_VERSION' ) || version_compare( W3TC_VERSION, '2.10.4', '<' )
        || ! in_array( 'w3-total-cache/w3-total-cache.php', (array) get_option( 'active_plugins', array() ), true ) ) {
        return array();
    }

    $handlers = array();
    if ( function_exists( 'w3tc_flush_all' ) && is_callable( array( '\W3TC\Util_Capability', 'can_flush_all' ) ) ) {
        $handlers['morawp/performance-w3-total-cache-purge-cache'] = array( Morawp_Directory_W3_Total_Cache::class, 'purge_cache' );
    }
    if ( function_exists( 'w3tc_flush_post' ) && is_callable( array( '\W3TC\Util_Capability', 'can_flush_post_id' ) ) ) {
        $handlers['morawp/performance-w3-total-cache-purge-post'] = array( Morawp_Directory_W3_Total_Cache::class, 'purge_post' );
    }
    return $handlers;
};
