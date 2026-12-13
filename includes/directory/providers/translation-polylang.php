<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/translation-editorial.php';

final class Morawp_Directory_Polylang {
    public static function languages( $args ) {
        $capability = class_exists( '\WP_Syntex\Polylang\Capabilities\Capabilities' ) ? 'manage_languages' : 'manage_options';
        if ( ! current_user_can( $capability ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $native = PLL()->model->get_languages_list( array( 'hide_empty' => false ) );
        if ( ! is_array( $native ) || count( $native ) > Morawp_Directory_Translation_Editorial::LANGUAGE_LIMIT ) {
            return Morawp_Directory_Ability::conflict();
        }
        $default = pll_default_language( 'slug' );
        $records = array();
        foreach ( $native as $language ) {
            $row = Morawp_Directory_Translation_Editorial::language( $language->slug ?? null, $language->locale ?? null, $language->name ?? null, $default );
            if ( $row ) {
                $records[ $row['code'] ] = $row;
            }
        }
        return Morawp_Directory_Translation_Editorial::languages( $args, 'polylang-languages', $records );
    }

    public static function post( $args ) {
        $id = $args['post_id'];
        $post = Morawp_Directory_Translation_Editorial::post( $id );
        if ( ! $post || ! pll_is_translated_post_type( $post->post_type ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        return Morawp_Directory_Translation_Editorial::translations( $post, pll_get_post_language( $id, 'slug' ), pll_get_post_translations( $id ) );
    }
}

return static function () {
    if ( ! defined( 'POLYLANG_VERSION' ) ) {
        return array();
    }
    $handlers = array();
    if ( function_exists( 'PLL' ) && function_exists( 'pll_default_language' )
        && is_callable( array( PLL()->model ?? null, 'get_languages_list' ) ) ) {
        $handlers['morawp/other-polylang-list-languages'] = array( Morawp_Directory_Polylang::class, 'languages' );
    }
    if ( function_exists( 'pll_is_translated_post_type' ) && function_exists( 'pll_get_post_language' ) && function_exists( 'pll_get_post_translations' ) ) {
        $handlers['morawp/other-polylang-get-post-translations'] = array( Morawp_Directory_Polylang::class, 'post' );
    }
    return $handlers;
};
