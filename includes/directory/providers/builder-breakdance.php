<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/builder-structure.php';


return static function () {
    $setup = 'morawp/page-builders-breakdance-check-setup';
    $structure = 'morawp/page-builders-breakdance-get-page-structure';
    return Morawp_Directory_Builder_Structure::handlers( $setup, $structure, '__BREAKDANCE_VERSION', '3.0', static function ( $post, $view ) {
        if ( ! function_exists( 'Breakdance\Permissions\hasMinimumPermission' )
            || ! function_exists( 'Breakdance\Permissions\isPostTypeAllowed' )
            || ! \Breakdance\Permissions\hasMinimumPermission( 'edit' )
            || ! \Breakdance\Permissions\isPostTypeAllowed( $post->post_type ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $raw = Morawp_Directory_Builder_Structure::raw_meta( $post->ID, '_breakdance_data' );
        if ( is_wp_error( $raw ) ) {
            return $raw;
        }
        if ( null === $raw ) {
            return $view->inactive();
        }
        $envelope = Morawp_Directory_Builder_Structure::json( $raw );
        $document = Morawp_Directory_Builder_Structure::json( $envelope['tree_json_string'] ?? null );
        $root = $document['root'] ?? null;
        if ( ! is_array( $root ) || 'root' !== ( $root['data']['type'] ?? null ) ) {
            return $view->truncated();
        }
        return $view->tree( $root['children'] ?? null, static function ( $node ) {
            $type = $node['data']['type'] ?? null;
            if ( in_array( $type, array( 'EssentialElements\Section', 'EssentialElements\Div', 'EssentialElements\Columns', 'EssentialElements\Column' ), true ) ) {
                return array( 'type' => $type, 'children' => $node['children'] ?? array() );
            }
            if ( ! in_array( $type, array( 'EssentialElements\Heading', 'EssentialElements\Text', 'EssentialElements\RichText' ), true ) ) {
                return null;
            }
            $content = $node['data']['properties']['content']['content'] ?? array();
            return array( 'type' => $type, 'text' => isset( $content['text_dynamic_meta'] ) ? null : ( $content['text'] ?? null ) );
        } );
    } );
};
