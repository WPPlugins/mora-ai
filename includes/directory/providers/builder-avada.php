<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/builder-structure.php';


return static function () {
    $setup = 'morawp/page-builders-avada-check-setup';
    $structure = 'morawp/page-builders-avada-get-page-structure';
    return Morawp_Directory_Builder_Structure::handlers( $setup, $structure, 'FUSION_BUILDER_VERSION', '3.0', static function ( $post, $view ) {
        if ( ! current_user_can( 'edit_post', $post->ID )
            || ! current_user_can( apply_filters( 'awb_role_manager_access_capability', 'edit_', $post->post_type, 'dashboard_access' ) ) // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Native Avada role policy.
            || ! current_user_can( apply_filters( 'awb_role_manager_access_capability', 'edit_', $post->post_type, 'backend_builder_edit' ) ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Native Avada role policy.
            return Morawp_Directory_Ability::forbidden();
        }
        $active = Morawp_Directory_Builder_Structure::raw_meta( $post->ID, 'fusion_builder_status' );
        if ( is_wp_error( $active ) ) {
            return $active;
        }
        return 'active' === $active ? $view->shortcodes(
            $post->post_content,
            array( 'fusion_builder_container', 'fusion_builder_row', 'fusion_builder_row_inner', 'fusion_builder_column', 'fusion_builder_column_inner' ),
            array( 'fusion_title', 'fusion_text' )
        ) : $view->inactive();
    } );
};
