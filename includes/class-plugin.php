<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once MORAWP_DIR . 'includes/class-secret-box.php';
require_once MORAWP_DIR . 'includes/class-runtime-secret-storage.php';
require_once MORAWP_DIR . 'includes/class-persistence.php';
require_once MORAWP_DIR . 'includes/class-storage-migration.php';
require_once MORAWP_DIR . 'includes/class-connection-state.php';
require_once MORAWP_DIR . 'includes/class-connection-access.php';
require_once MORAWP_DIR . 'includes/class-gateway-client.php';
require_once MORAWP_DIR . 'includes/class-connection-service.php';
require_once MORAWP_DIR . 'includes/class-admin-notices.php';
require_once MORAWP_DIR . 'includes/class-admin-page.php';
require_once MORAWP_DIR . 'includes/class-admin.php';
require_once MORAWP_DIR . 'includes/class-background-sync.php';
require_once MORAWP_DIR . 'includes/class-rest-controller.php';
require_once MORAWP_DIR . 'includes/class-capabilities.php';
require_once MORAWP_DIR . 'includes/class-connection-diagnostics.php';
require_once MORAWP_DIR . 'includes/class-health.php';

class Morawp_Plugin {
    private static $storage_migration_error;
    private static $runtime_secret_migration_error;

    public static function init() {
        self::$storage_migration_error = Morawp_Storage_Migration::maybe_run();
        self::$runtime_secret_migration_error = Morawp_Runtime_Secret_Storage::bootstrap();
        if ( ! is_wp_error( self::$storage_migration_error ) ) {
            add_action( 'admin_init', array( 'Morawp_Gateway_Client', 'get_plugin_instance_id' ) );
        }
        Morawp_Connection_Diagnostics::init();
        Morawp_Admin_Notices::init();
        Morawp_Admin::init();
        Morawp_Background_Sync::init();
        Morawp_REST_Controller::init();
    }

    public static function runtime_secret_migration_error() {
        return self::$runtime_secret_migration_error;
    }

    public static function storage_migration_error() {
        return self::$storage_migration_error;
    }

}
