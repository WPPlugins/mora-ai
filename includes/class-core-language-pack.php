<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Both editions install only the requested Core pack. Site language is a separate setting. */
final class Morawp_Core_Language_Pack {
    public static function install( $locale, $dry_run ) {
        if ( ! current_user_can( 'install_languages' ) ) {
            return new WP_Error( 'forbidden', __( 'You cannot install WordPress languages.', 'mora-ai' ) );
        }
        if ( ! is_string( $locale ) || strlen( $locale ) > 32 || ! preg_match( '/^[a-z]{2,3}(?:[_-][A-Za-z0-9]+)*$/D', $locale ) ) {
            return new WP_Error( 'invalid_input', __( 'Supply a WordPress locale such as ar or de_DE.', 'mora-ai' ) );
        }

        $installed = 'en_US' === $locale || in_array( $locale, get_available_languages(), true );
        $result = array( 'locale' => $locale, 'dry_run' => $dry_run, 'already_installed' => $installed, 'filesystem_checked' => false );
        if ( $installed ) {
            return $result + array( 'installed' => true, 'would_install' => false );
        }
        if ( ! wp_is_file_mod_allowed( 'download_language_pack' ) ) {
            return new WP_Error( 'file_mods_disabled', __( 'WordPress does not allow language pack downloads on this website.', 'mora-ai' ) );
        }

        if ( ! function_exists( 'wp_get_available_translations' ) ) {
            require_once ABSPATH . 'wp-admin/includes/translation-install.php';
        }
        $translations = wp_get_available_translations();
        if ( ! $translations ) {
            return new WP_Error( 'directory_failed', __( 'WordPress could not retrieve the list of available language packs. Try again later.', 'mora-ai' ) );
        }
        if ( ( $translations[ $locale ]['language'] ?? null ) !== $locale ) {
            return new WP_Error( 'invalid_input', __( 'This exact locale is unavailable for the installed version of WordPress.', 'mora-ai' ) );
        }
        if ( $dry_run ) {
            return $result + array( 'installed' => false, 'would_install' => true );
        }

        // The upgrader initializes the filesystem and can schedule maintenance. Never start it for a preview.
        if ( ! function_exists( 'request_filesystem_credentials' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if ( ! wp_can_install_language_pack() ) {
            return new WP_Error( 'filesystem_unavailable', __( 'WordPress cannot install language packs automatically. Check filesystem access in wp-admin.', 'mora-ai' ) );
        }
        $result['filesystem_checked'] = true;
        if ( wp_download_language_pack( $locale ) !== $locale || ! in_array( $locale, get_available_languages(), true ) ) {
            return new WP_Error( 'persist_failed', __( 'WordPress did not confirm the language pack installation. Check the installed languages before retrying.', 'mora-ai' ) );
        }
        return $result + array( 'installed' => true, 'would_install' => false );
    }
}
