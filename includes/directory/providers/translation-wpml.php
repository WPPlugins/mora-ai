<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/translation-editorial.php';

final class Morawp_Directory_WPML {
    public static function languages( $args ) {
        global $sitepress;
        if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'wpml_manage_translation_management' ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $native = $sitepress->get_active_languages();
        if ( ! is_array( $native ) || count( $native ) > Morawp_Directory_Translation_Editorial::LANGUAGE_LIMIT ) {
            return Morawp_Directory_Ability::conflict();
        }
        $default = $sitepress->get_default_language();
        $records = array();
        foreach ( $native as $code => $language ) {
            $locale = $language['default_locale'] ?? $sitepress->get_locale( $code );
            $name = $language['display_name'] ?? $language['native_name'] ?? $language['english_name'] ?? null;
            $row = Morawp_Directory_Translation_Editorial::language( $code, $locale, $name, $default );
            if ( $row ) {
                $records[ $code ] = $row;
            }
        }
        return Morawp_Directory_Translation_Editorial::languages( $args, 'wpml-languages', $records );
    }

    public static function post( $args ) {
        $id = $args['post_id'];
        $post = Morawp_Directory_Translation_Editorial::post( $id );
        // These fixed filters are the installed plugin's local object API.
        if ( ! $post || ! apply_filters( 'wpml_is_translated_post_type', false, $post->post_type ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Native WPML API.
            return Morawp_Directory_Ability::forbidden();
        }
        $type = 'post_' . $post->post_type;
        $details = apply_filters( 'wpml_element_language_details', null, array( 'element_id' => $id, 'element_type' => $type ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Native WPML API.
        $trid = $details->trid ?? null;
        if ( ! $trid ) {
            return Morawp_Directory_Translation_Editorial::translations( $post, null, array() );
        }
        $native = apply_filters( 'wpml_get_element_translations', null, (int) $trid, $type ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Native WPML API.
        if ( ! is_array( $native ) || count( $native ) > Morawp_Directory_Translation_Editorial::GROUP_LIMIT ) {
            return Morawp_Directory_Ability::conflict();
        }
        $group = array();
        foreach ( $native as $code => $member ) {
            if ( $code === ( $member->language_code ?? null ) ) {
                $group[ $code ] = $member->element_id ?? null;
            }
        }
        return Morawp_Directory_Translation_Editorial::translations( $post, $details->language_code ?? null, $group );
    }
}

return static function () {
    global $sitepress;
    if ( ! defined( 'ICL_SITEPRESS_VERSION' ) || ! $sitepress instanceof SitePress ) {
        return array();
    }
    $handlers = array();
    if ( is_callable( array( $sitepress, 'get_active_languages' ) ) && is_callable( array( $sitepress, 'get_default_language' ) )
        && is_callable( array( $sitepress, 'get_locale' ) ) ) {
        $handlers['morawp/other-wpml-list-languages'] = array( Morawp_Directory_WPML::class, 'languages' );
    }
    if ( false !== has_filter( 'wpml_is_translated_post_type' ) && false !== has_filter( 'wpml_element_language_details' )
        && false !== has_filter( 'wpml_get_element_translations' ) ) {
        $handlers['morawp/other-wpml-get-post-translations'] = array( Morawp_Directory_WPML::class, 'post' );
    }
    return $handlers;
};
