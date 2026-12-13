<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/directory/registry.php';
class Morawp_Health {
    public static function get() {
        $plugin_instance_id = Morawp_Gateway_Client::read_plugin_instance_id();
        if ( is_wp_error( $plugin_instance_id ) ) { return $plugin_instance_id; }
        $snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
        if ( is_wp_error( $snapshot ) ) {
            return new WP_Error( 'morawp_health_unavailable', $snapshot->get_error_message(), array( 'status' => 503 ) );
        }
        $settings = is_array( $snapshot['value'] ) ? $snapshot['value'] : array();
        list( $state, $secret_error ) = self::connection_state( $snapshot, $settings );
        $profile = Morawp_Directory_Registry::profile();
        return $profile + array(
            'ok' => 'ready' === $state,
            'plugin' => 'morawp',
            'plugin_version' => MORAWP_VERSION,
            'distribution' => $profile,
            'connected' => ! empty( $settings['connected'] ),
            'connection_state' => $state,
            'error_code' => is_wp_error( $secret_error ) ? $secret_error->get_error_code() : null,
            'plugin_instance_id' => $plugin_instance_id,
            'site_url' => site_url(),
            'home_url' => home_url(),
            'wordpress_version' => get_bloginfo( 'version' ),
            'timestamp' => gmdate( 'c' ),
        );
    }

    public static function connection_state( $snapshot, $settings ) {
        require_once __DIR__ . '/class-connection-mode.php';
        $migration_error = class_exists( 'Morawp_Plugin' )
            ? ( Morawp_Plugin::runtime_secret_migration_error() ?: Morawp_Plugin::storage_migration_error() )
            : null;
        $secret_error = Morawp_Runtime_Secret_Storage::snapshot_error( $snapshot );
        if ( ! is_wp_error( $secret_error ) && is_wp_error( $migration_error ) ) {
            $secret_error = $migration_error;
        }
        $recovery = Morawp_Persistence::read_option_value( Morawp_Connection_Service::RECOVERY_OPTION, array() );
        if ( ! is_wp_error( $secret_error ) && is_wp_error( $recovery ) ) {
            $secret_error = $recovery;
        }
        if ( ! is_wp_error( $secret_error ) ) {
            $crypto_ready = Morawp_Runtime_Secret_Storage::assert_crypto_available();
            if ( is_wp_error( $crypto_ready ) ) {
                $secret_error = $crypto_ready;
            }
        }


        if ( is_wp_error( $secret_error ) || ! empty( $snapshot['runtime_secret_needs_migration'] ) ) {
            return array( 'runtime_secret_unavailable', $secret_error );
        }
        $binding = Morawp_Connection_Mode::current()->binding_health( $settings );
        return is_wp_error( $binding ) ? array( $binding->get_error_code(), $binding ) : array( 'ready', null );
    }
}
