<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Build MoraWP's server-to-server REST URLs. */
final class Morawp_Runtime_Route {
    /** Build server-to-server URLs with Core's REST formatting and the configured home path. */
    public static function endpoint_url( $route = '' ) {
        $home_path = self::home_path();
        if ( null === $home_path ) {
            return rest_url( $route );
        }

        // Let Core select the permalink form and apply rest_url filters after substituting the home path.
        $use_home_path = static function ( $url, $path, $scheme, $blog_id ) use ( $home_path ) {
            if ( 'rest' !== $scheme || null !== $blog_id || ! preg_match( '~^https?://[^/?#]+~i', $url, $origin ) ) {
                return $url;
            }
            return $origin[0] . $home_path . ( '' === $path ? '' : '/' . ltrim( $path, '/' ) );
        };
        add_filter( 'home_url', $use_home_path, PHP_INT_MAX, 4 );
        try {
            return rest_url( $route );
        } finally {
            remove_filter( 'home_url', $use_home_path, PHP_INT_MAX );
        }
    }

    /** Remove only a filter-added slash from the outbound connection callback. */
    public static function callback_url() {
        $route = '/morawp/v1/connection/callback';
        $fragment = explode( '#', self::endpoint_url( ltrim( $route, '/' ) ), 2 );
        $target = explode( '?', $fragment[0], 2 );
        $query_route = false;
        if ( isset( $target[1] ) ) {
            $parameters = explode( '&', $target[1] );
            foreach ( $parameters as $index => $parameter ) {
                list( $key, $value ) = array_pad( explode( '=', $parameter, 2 ), 2, '' );
                if ( 'rest_route' === rawurldecode( $key ) ) {
                    $query_route = true;
                    if ( $route . '/' === rawurldecode( $value ) ) {
                        $parameters[ $index ] = preg_replace( '~(?:/|%2f)\z~i', '', $parameter );
                    }
                }
            }
            $target[1] = implode( '&', $parameters );
        }
        if ( ! $query_route && substr( $target[0], -strlen( $route . '/' ) ) === $route . '/' ) {
            $target[0] = substr( $target[0], 0, -1 );
        }
        $fragment[0] = implode( '?', $target );
        return implode( '#', $fragment );
    }

    private static function home_path() {
        global $wpdb;
        static $paths = array();

        // switch_to_blog() changes the options table within the same request.
        $table = $wpdb->options;
        if ( ! array_key_exists( $table, $paths ) ) {
            $paths[ $table ] = self::resolve_home_path();
        }
        return $paths[ $table ];
    }

    private static function resolve_home_path() {
        // Gateway uses the stored home path. Filters such as WPML can add a language directory.
        $home = defined( 'WP_HOME' ) ? WP_HOME : self::stored_url( 'home' );
        if ( null === $home || '' === $home ) {
            // Use Core's siteurl fallback for an empty or missing home option.
            $home = defined( 'WP_SITEURL' ) ? WP_SITEURL : self::stored_url( 'siteurl' );
        }
        if ( ! is_string( $home ) || '' === $home ) {
            return null;
        }
        $path = wp_parse_url( $home, PHP_URL_PATH );
        return false === $path ? null : rtrim( (string) $path, '/' );
    }

    private static function stored_url( $option ) {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bypass URL option filters. home_path() caches the result per site for this request.
        return $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $option ) );
    }
}
