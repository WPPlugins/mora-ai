<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Morawp_REST_Controller {
    public static function init() {
        add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
    }

    public static function load_runtime() {
        require_once __DIR__ . '/class-mcp-runtime.php';
    }

    public static function register_routes() {
        self::load_runtime();
        require_once __DIR__ . '/class-connection-mode.php';
        Morawp_Connection_Mode::current();
        Morawp_Signing_Runtime::register_routes();

        register_rest_route( 'morawp/v1', '/connection/callback', array(
            'methods' => 'POST',
            'callback' => array( __CLASS__, 'connection_callback' ),
            'permission_callback' => array( __CLASS__, 'can_complete_connection' ),
            'allow_batch' => array( 'v1' => false ),
        ) );
        register_rest_route( 'morawp/v1', '/connection/identity', array(
            'methods' => 'POST',
            'callback' => array( __CLASS__, 'connection_identity' ),
            'permission_callback' => array( __CLASS__, 'can_verify_identity' ),
            'allow_batch' => array( 'v1' => false ),
        ) );
    }

    public static function health() {
        return rest_ensure_response( Morawp_Health::get() );
    }

    public static function capabilities() {
        return rest_ensure_response( Morawp_Capabilities::detect() );
    }

    public static function connection_callback( WP_REST_Request $request ) {
        $payload = $request->get_json_params();
        $connection_result = Morawp_Admin::complete_connection_from_callback( is_array( $payload ) ? $payload : array() );

        if ( is_wp_error( $connection_result ) ) {
            $details = $connection_result->get_error_data();
            $status = $details['status'] ?? 400;
            return new WP_REST_Response(
                array(
                    'ok' => false,
                    'code' => $connection_result->get_error_code(),
                    'message' => $connection_result->get_error_message(),
                ),
                $status
            );
        }

        return rest_ensure_response(
            array(
                'ok' => true,
                'message' => __( 'Mora AI connection is ready for confirmation in WordPress.', 'mora-ai' ),
            )
        );
    }

    public static function can_complete_connection( WP_REST_Request $request ) {
        $payload = $request->get_json_params();
        $validated = Morawp_Admin::validate_connection_callback( is_array( $payload ) ? $payload : array() );

        return is_wp_error( $validated ) ? $validated : true;
    }

    public static function can_verify_identity( WP_REST_Request $request ) {
        $proof = Morawp_Connection_Identity::authenticate( $request->get_json_params() );
        return is_wp_error( $proof ) ? $proof : true;
    }

    public static function connection_identity( WP_REST_Request $request ) {
        return rest_ensure_response( Morawp_Connection_Identity::execute( $request->get_json_params() ) );
    }

    public static function status() {
        $plugin_instance_id = Morawp_Gateway_Client::read_plugin_instance_id();
        if ( is_wp_error( $plugin_instance_id ) ) { return $plugin_instance_id; }
        $snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
        if ( is_wp_error( $snapshot ) ) {
            return new WP_Error( 'morawp_connection_status_unavailable', $snapshot->get_error_message(), array( 'status' => 503 ) );
        }
        $settings = is_array( $snapshot['value'] ) ? $snapshot['value'] : array();
        require_once __DIR__ . '/class-health.php';
        list( $state, $secret_error ) = Morawp_Health::connection_state( $snapshot, $settings );
        $profile = Morawp_Directory_Registry::profile();
        return rest_ensure_response(
            $profile + array(
                'ok' => 'ready' === $state,
                'distribution' => $profile,
                'plugin_instance_id' => $plugin_instance_id,
                'site_url' => site_url(),
                'connected' => ! empty( $settings['connected'] ),
                'state' => $state,
                'errorCode' => is_wp_error( $secret_error ) ? $secret_error->get_error_code() : null,
            )
        );
    }
}
