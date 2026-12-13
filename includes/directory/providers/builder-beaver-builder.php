<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/builder-structure.php';


return static function () {
    $setup = 'morawp/page-builders-beaver-builder-check-setup';
    $structure = 'morawp/page-builders-beaver-builder-get-page-structure';
    return Morawp_Directory_Builder_Structure::handlers( $setup, $structure, 'FL_BUILDER_VERSION', '2.0', static function ( $post, $view ) {
        if ( ! current_user_can( 'edit_post', $post->ID )
            || ! is_callable( array( 'FLBuilderUserAccess', 'current_user_can' ) )
            || ! is_callable( array( 'FLBuilderModel', 'get_post_types' ) )
            || ! FLBuilderUserAccess::current_user_can( 'builder_access' )
            || ! in_array( $post->post_type, FLBuilderModel::get_post_types(), true ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $active = Morawp_Directory_Builder_Structure::raw_meta( $post->ID, '_fl_builder_enabled' );
        if ( is_wp_error( $active ) ) {
            return $active;
        }
        if ( '1' !== $active ) {
            return $view->inactive();
        }
        $raw = Morawp_Directory_Builder_Structure::raw_meta( $post->ID, '_fl_builder_data' );
        $records = Morawp_Directory_Builder_Structure::stored_array( $raw, array( 'stdClass' ) );
        return $view->flat( $records, static function ( $node, $key ) {
            if ( ! $node instanceof stdClass || '' === (string) $key || (string) $key !== ( $node->node ?? null )
                || ! property_exists( $node, 'parent' ) || ( null !== $node->parent && ! is_string( $node->parent ) )
                || ! is_int( $node->position ?? null ) || $node->position < 0 ) {
                return null;
            }
            $type = null;
            $text = null;
            if ( empty( $node->template_id ) && empty( $node->template_node_id ) ) {
                $kind = $node->type ?? null;
                if ( in_array( $kind, array( 'row', 'column-group', 'column' ), true ) ) {
                    $type = $kind;
                } elseif ( 'module' === $kind && ( $node->settings ?? null ) instanceof stdClass && empty( $node->settings->connections ) ) {
                    $module = $node->settings->type ?? null;
                    if ( 'heading' === $module ) {
                        $type = 'heading';
                        $text = $node->settings->heading ?? null;
                    } elseif ( 'rich-text' === $module ) {
                        $type = 'rich-text';
                        $text = $node->settings->text ?? null;
                    }
                }
            }
            return array( 'id' => $key, 'parent' => $node->parent ?? '', 'position' => $node->position, 'type' => $type, 'text' => $text );
        } );
    } );
};
