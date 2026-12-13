<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Hosting indicators are information; they never establish a firewall block. */
final class Morawp_Hosting_Diagnostics {
    const HOSTING_DOCS = 'https://docs.morawp.com/troubleshooting/hosting-firewalls';
    const USER_AGENT = 'MoraWP/1.0 (+https://docs.morawp.com/troubleshooting/hosting-firewalls)';
    const PLUGIN_PATHS = array( '/wp-json/morawp/v1/', '/index.php?rest_route=/morawp/v1/' );

    private static function hosts() {
        return array(
            'cloudflare' => array(
                'plugins' => array(),
                'constants' => array(),
                'classes' => array(),
            ),
            'siteground' => array(
                'plugins' => array( 'sg-security/sg-security.php', 'sg-cachepress/sg-cachepress.php' ),
                'constants' => array( 'SG_Security\\VERSION', 'SiteGround_Optimizer\\VERSION' ),
                'classes' => array(),
            ),
            'sucuri' => array(
                'plugins' => array(),
                'constants' => array(),
                'classes' => array(),
            ),
            'godaddy' => array(
                'plugins' => array( 'gd-system-plugin/gd-system-plugin.php', 'gd-system-plugin.php' ),
                'constants' => array(),
                'classes' => array( 'WPaaS\\Plugin' ),
            ),
            'hostinger' => array(
                'plugins' => array( 'hostinger/hostinger.php', 'hostinger-easy-onboarding/hostinger-easy-onboarding.php' ),
                'constants' => array( 'HOSTINGER_WORDPRESS_PLUGIN_VERSION' ),
                'classes' => array(),
            ),
            'bluehost' => array(
                'plugins' => array( 'bluehost-wordpress-plugin/bluehost-wordpress-plugin.php' ),
                'constants' => array( 'BLUEHOST_PLUGIN_VERSION' ),
                'classes' => array(),
            ),
            'imunify360' => array(
                'plugins' => array(),
                'constants' => array(),
                'classes' => array(),
            ),
            'litespeed' => array(
                'plugins' => array(),
                'constants' => array(),
                'classes' => array(),
            ),
        );
    }

    public static function active_plugin_files() {
        $files = array_merge( (array) get_option( 'active_plugins', array() ), is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array() );
        // MU plugins are loaded from their top-level main files, not directory names.
        if ( function_exists( 'wp_get_mu_plugins' ) ) {
            foreach ( wp_get_mu_plugins() as $file ) {
                $files[] = basename( $file );
            }
        }
        return $files;
    }

    private static function hosting_layers() {
        $hosts = self::hosts();
        $files = self::active_plugin_files();
        // Preserve the existing evidence order in customer messages.
        $layers = array( 'plugins' => array(), 'constants' => array(), 'classes' => array() );
        foreach ( $hosts as $layer => $host ) {
            if ( array_intersect( $host['plugins'], $files ) ) {
                $layers['plugins'][] = $layer;
            }
            foreach ( $host['constants'] as $constant ) {
                if ( defined( $constant ) ) {
                    $layers['constants'][] = $layer;
                }
            }
            foreach ( $host['classes'] as $class ) {
                if ( class_exists( $class, false ) ) {
                    $layers['classes'][] = $layer;
                }
            }
        }
        return array_unique( array_merge( self::hosting_header_layers(), $layers['plugins'], $layers['constants'], $layers['classes'], self::hosting_server_layers() ) );
    }

    private static function hosting_header_layers() {
        $layers = array();
        if ( isset( $_SERVER['HTTP_CF_RAY'] ) || isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
            $layers[] = 'cloudflare';
        }
        foreach ( array_map( 'sanitize_text_field', wp_unslash( array_keys( $_SERVER ) ) ) as $header ) {
            if ( 0 === strpos( $header, 'HTTP_X_SUCURI_' ) ) {
                $layers[] = 'sucuri';
                break;
            }
        }
        return $layers;
    }

    private static function hosting_server_layers() {
        $layers = array();
        $software = isset( $_SERVER['SERVER_SOFTWARE'] ) && is_string( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
        if ( false !== stripos( $software, 'imunify360' ) ) {
            $layers[] = 'imunify360';
        }
        if ( false !== stripos( $software, 'litespeed' ) ) {
            $layers[] = 'litespeed';
        }
        return $layers;
    }

    public static function instructions() {
        return __( 'Please review the matching firewall or CDN event and allow Mora AI’s signed HTTPS GET and POST requests to the plugin REST routes. Preserve the X-MoraWP signing headers and the request body and query string.', 'mora-ai' );
    }

    public static function next_step( $instruction = '' ) {
        return trim( $instruction . ' ' . self::HOSTING_DOCS );
    }

    public static function password_gate( $response ) {
        if ( is_wp_error( $response ) || 401 !== wp_remote_retrieve_response_code( $response ) ) { return false; }
        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( is_array( $body ) && isset( $body['code'], $body['data']['status'] ) && 401 === (int) $body['data']['status'] ) { return false; }
        $challenge = wp_remote_retrieve_header( $response, 'www-authenticate' );
        foreach ( (array) $challenge as $value ) {
            if ( is_string( $value ) && preg_match( '/(?:^|,)\s*(?:Basic|Digest)\s+/i', $value ) ) { return true; }
        }
        return false;
    }

    public static function check( $network ) {
        $layers = self::hosting_layers();
        $message = empty( $layers )
            ? __( 'No hosting firewall or CDN was recognized.', 'mora-ai' )
            /* translators: %s: detected hosting or CDN indicators. */
            : sprintf( __( 'Found: %s. Its bot protection can block MoraWP.', 'mora-ai' ), implode( ', ', $layers ) );
        $next = self::instructions();
        if ( ! empty( $network ) ) {
            /* translators: 1: public MoraWP User-Agent, 2: plugin paths to allow. */
            $next .= ' ' . sprintf( __( 'MoraWP User-Agent: %1$s. Mora AI REST paths: %2$s. Include the namespace index without the trailing slash.', 'mora-ai' ),
                $network['userAgent'], implode( ', ', self::PLUGIN_PATHS ) );
        }
        return array(
            'id' => 'hosting_protection', 'status' => 'unknown', 'title' => __( 'Hosting firewall', 'mora-ai' ),
            'message' => $message, 'next' => self::next_step( $next ), 'repair' => '', 'forHost' => true,
        );
    }

    private static function network_cache_key( $gateway_url ) {
        return 'morawp_public_network_' . hash( 'sha256', $gateway_url );
    }

    public static function public_network( $gateway_url ) {
        $cached = get_transient( self::network_cache_key( $gateway_url ) );
        return is_array( $cached ) ? self::validated_network( $cached ) : array();
    }

    public static function refresh_public_network( $gateway_url, $http_probe ) {
        $key = self::network_cache_key( $gateway_url );
        $cached = get_transient( $key );
        if ( false !== $cached ) {
            return is_array( $cached ) ? self::validated_network( $cached ) : array();
        }
        $response = call_user_func( $http_probe, $gateway_url . '/api/public/network' );
        $body = ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response )
            ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;
        $network = self::validated_network( $body );
        Morawp_Persistence::set_transient( $key, $network, 3600 );
        return $network;
    }

    private static function validated_network( $network ) {
        if ( ! is_array( $network ) || self::USER_AGENT !== ( $network['userAgent'] ?? null ) ) {
            return array();
        }
        // Keep the public projection minimal, including when reading older cached metadata.
        return array( 'userAgent' => self::USER_AGENT );
    }
}
