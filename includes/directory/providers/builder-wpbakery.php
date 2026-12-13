<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/builder-structure.php';


return static function () {
    $setup = 'morawp/page-builders-wpbakery-check-setup';
    $structure = 'morawp/page-builders-wpbakery-get-page-structure';
    return Morawp_Directory_Builder_Structure::handlers( $setup, $structure, 'WPB_VC_VERSION', '6.0', static function ( $post, $view ) {
        if ( ! function_exists( 'vc_user_access' ) || ! function_exists( 'vc_check_post_type' )
            || ! vc_user_access()->wpAny( array( 'edit_post', $post->ID ) )->get()
            || ! apply_filters( 'vc_is_valid_post_type_be', vc_check_post_type( $post->post_type ), $post->post_type ) // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Native role and post type policy.
            || ! vc_user_access()->part( 'backend_editor' )->can()->get() ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $active = Morawp_Directory_Builder_Structure::raw_meta( $post->ID, '_wpb_vc_js_status' );
        if ( is_wp_error( $active ) ) {
            return $active;
        }
        return 'true' === $active ? $view->shortcodes(
            $post->post_content,
            array( 'vc_row', 'vc_row_inner', 'vc_column', 'vc_column_inner' ),
            array( 'vc_column_text' ),
            'vc_custom_heading'
        ) : $view->inactive();
    } );
};
