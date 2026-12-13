<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}


require_once __DIR__ . '/directory/registry.php';

class Morawp_Capabilities {
    public static function detect() {
        $wordpress = array(
            'version' => get_bloginfo( 'version' ),
            'rest_api' => self::is_rest_api_available(),
            'application_passwords' => false,
            'multisite' => is_multisite(),
        );
        // upload_files belongs to the signed-in user. A WP-Cron sync has none;
        // leaving it out reports it as unknown instead of a false "no".
        if ( get_current_user_id() ) {
            $wordpress['upload_files'] = current_user_can( 'upload_files' );
        }

        $abilities = Morawp_Directory_Registry::abilities();
        $profile = Morawp_Directory_Registry::profile( $abilities );
        return $profile + array(
            'distribution' => $profile,
            'wordpress' => $wordpress,
            'morawpPlugin' => array(
                'callbackRetry24h' => true,
                'mcp' => array(
                    'active' => true,
                    'version' => MORAWP_VERSION,
                    'requestArmor' => 1,
                    'abilityCount' => count( $abilities ),
                ),
            ),
        );
    }

    /**
     * Whether the current user can administer MoraWP.
     *
     * Single source of truth for the MoraWP Plugin capability rule. Network admin
     * surfaces use manage_network_plugins; everywhere else uses manage_options.
     * AJAX handlers accept either, because WordPress dispatches wp_ajax_* to
     * logged-in users without distinguishing the network context.
     */
    public static function current_user_can_manage() {
        foreach ( self::management_capabilities() as $capability ) {
            if ( current_user_can( $capability ) ) {
                return true;
            }
        }
        return false;
    }

    public static function user_can_manage( $user ) {
        foreach ( self::management_capabilities() as $capability ) {
            if ( user_can( $user, $capability ) ) {
                return true;
            }
        }
        return false;
    }

    private static function management_capabilities() {
        if ( wp_doing_ajax() ) {
            return array( 'manage_options', 'manage_network_plugins' );
        }
        return array( is_network_admin() ? 'manage_network_plugins' : 'manage_options' );
    }
    private static function is_rest_api_available() {
        return function_exists( 'rest_url' ) && function_exists( 'rest_get_url_prefix' ) && ! empty( rest_url() );
    }
}
