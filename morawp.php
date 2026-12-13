<?php
/**
 * Plugin Name: Mora AI
 * Description: Connect approved AI agents to your WordPress editorial content.
 * Version: 1.0.37
 * Author: MoraWP
 * Author URI: https://morawp.com
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Text Domain: mora-ai
 * Domain Path: /languages
 * License: GPLv3
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

register_activation_hook( __FILE__, static function ( $network_wide ) {
    $direct = 'morawp/morawp.php';
    $network = (array) get_site_option( 'active_sitewide_plugins', array() );
    $conflict = isset( $network[ $direct ] ) || in_array( $direct, (array) get_option( 'active_plugins', array() ), true );
    if ( ! $conflict && $network_wide && is_multisite() ) {
        $sites = get_sites( array( 'network_id' => get_current_network_id(), 'fields' => 'ids', 'number' => 1001 ) );
        if ( count( $sites ) > 1000 ) {
            wp_die( esc_html__( 'Activate Mora AI separately for each website in this network.', 'mora-ai' ) );
        }
        foreach ( $sites as $site_id ) {
            if ( in_array( $direct, (array) get_blog_option( $site_id, 'active_plugins', array() ), true ) ) {
                $conflict = true;
                break;
            }
        }
    }
    if ( $conflict || ( defined( 'MORAWP_FILE' ) && MORAWP_FILE !== __FILE__ ) ) {
        wp_die( esc_html__( 'Deactivate MoraWP before activating Mora AI on the same website.', 'mora-ai' ) );
    }
    if ( class_exists( 'Morawp_Bootstrap', false ) ) {
        Morawp_Bootstrap::on_activation();
    }
} );

if ( ( static function ( $file ) {
    $self = plugin_basename( $file );
    $direct = 'morawp/morawp.php';
    $network = (array) get_site_option( 'active_sitewide_plugins', array() );
    $active = (array) get_option( 'active_plugins', array() );
    $conflict = $direct !== $self && ( isset( $network[ $direct ] ) || ( ! isset( $network[ $self ] ) && in_array( $direct, $active, true ) ) );
    if ( $conflict && ( isset( $network[ $self ] ) || in_array( $self, $active, true ) ) ) {
        $notice = static function () {
            if ( current_user_can( 'activate_plugins' ) ) {
                echo '<div class="notice notice-warning is-dismissible"><p>';
                esc_html_e( 'Mora AI and MoraWP are both active. Only one copy can run. Deactivate the copy you do not want to use on the Plugins screen.', 'mora-ai' );
                echo '</p></div>';
            }
        };
        add_action( 'admin_notices', $notice );
        add_action( 'network_admin_notices', $notice );
    }
    return $conflict || defined( 'MORAWP_FILE' );
} )( __FILE__ ) ) {
    return;
}

define( 'MORAWP_VERSION', '1.0.37' );
define( 'MORAWP_DISTRIBUTION', 'directory' );
define( 'MORAWP_PLUGIN_SLUG', 'mora-ai' );
define( 'MORAWP_ABILITY_MANIFEST_CONTRACT_VERSION', 1 );
define( 'MORAWP_GATEWAY_CONTRACT_MIN', 1 );
define( 'MORAWP_GATEWAY_CONTRACT_MAX', 1 );
define( 'MORAWP_FILE', __FILE__ );
define( 'MORAWP_DIR', plugin_dir_path( __FILE__ ) );
define( 'MORAWP_URL', plugin_dir_url( __FILE__ ) );

if ( ! class_exists( 'Morawp_Bootstrap', false ) ) {
    final class Morawp_Bootstrap {
        private static $integrity_errors = array();

        public static function boot() {
            add_action( 'admin_init', array( __CLASS__, 'activation_redirect' ) );
            $inventory = MORAWP_DIR . 'includes/directory/runtime-files.json';
            $files = is_readable( $inventory ) ? json_decode( file_get_contents( $inventory ), true ) : null;
            if ( ! is_array( $files ) || ! $files ) {
                self::$integrity_errors[] = 'includes/directory/runtime-files.json';
            } else {
                foreach ( $files as $path ) {
                    $file = MORAWP_DIR . $path;
                    if ( ! is_readable( $file ) || ! is_file( $file ) || ! filesize( $file ) ) {
                        self::$integrity_errors[] = $path;
                    }
                }
            }
            if ( self::$integrity_errors ) {
                add_action( 'admin_menu', array( __CLASS__, 'register_integrity_screen' ) );
                return;
            }
            require_once MORAWP_DIR . 'includes/class-runtime-route.php';
            require_once MORAWP_DIR . 'includes/class-plugin.php';
            add_action( 'plugins_loaded', array( 'Morawp_Plugin', 'init' ) );
        }

        public static function register_integrity_screen() {
            add_menu_page( __( 'Mora AI', 'mora-ai' ), __( 'Mora AI', 'mora-ai' ), 'manage_options', 'morawp', array( __CLASS__, 'render_integrity_notice' ) );
        }

        public static function render_integrity_notice() {
            echo '<div class="notice notice-error is-dismissible"><p>';
            esc_html_e( 'Mora AI could not load all its files. Reinstall the plugin to restore the connection screen.', 'mora-ai' );
            echo '</p></div>';
        }

        public static function get_integrity_errors() {
            return self::$integrity_errors;
        }

        public static function on_activation() {
            delete_site_option( 'morawp_uninstall_after' );
            if ( class_exists( 'Morawp_Background_Sync', false ) ) {
                Morawp_Background_Sync::activate();
            }
            // Only the administrator who activated it opens the Mora AI screen, once.
            set_transient( 'morawp_activation_redirect', array( 'user_id' => get_current_user_id() ), 5 * MINUTE_IN_SECONDS );
        }

        // Bulk and network activation, AJAX and other administrators keep their page.
        public static function activation_redirect() {
            $pending = get_transient( 'morawp_activation_redirect' );
            if ( ! is_array( $pending ) || wp_doing_ajax() || get_current_user_id() !== (int) ( $pending['user_id'] ?? 0 ) ) {
                return;
            }
            delete_transient( 'morawp_activation_redirect' );
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check; the user-scoped transient and capability authorize the redirect.
            if ( is_network_admin() || isset( $_GET['activate-multi'] ) || ! current_user_can( 'manage_options' ) ) {
                return;
            }
            wp_safe_redirect( admin_url( 'admin.php?page=morawp' ) );
            exit;
        }

        public static function on_deactivation() {
            try {
                $settings = get_option( 'morawp_settings', array() );
                if ( ! empty( $settings['connected'] ) && class_exists( 'Morawp_Gateway_Client', false ) ) {
                    require_once MORAWP_DIR . 'includes/class-signing-connection.php';
                    if ( Morawp_Signing_Connection::is_binding( $settings ) ) {
                        Morawp_Gateway_Client::notify_deactivate();
                    }
                }
            } catch ( Throwable $error ) {
                // A best-effort notification cannot prevent deactivation.
            } finally {
                if ( class_exists( 'Morawp_Background_Sync', false ) ) {
                    wp_unschedule_hook( Morawp_Background_Sync::RECURRING_EVENT );
                    wp_unschedule_hook( Morawp_Background_Sync::ADDRESS_EVENT );
                }
                wp_unschedule_hook( 'morawp_identity_reconnect' );
                wp_unschedule_hook( 'morawp_retry_connection_cancel' );
            }
        }
    }
}
register_deactivation_hook( __FILE__, array( 'Morawp_Bootstrap', 'on_deactivation' ) );
Morawp_Bootstrap::boot();
