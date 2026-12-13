<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/builder-structure.php';


return static function () {
    $setup = 'morawp/page-builders-bricks-check-setup';
    $structure = 'morawp/page-builders-bricks-get-page-structure';
    return Morawp_Directory_Builder_Structure::handlers( $setup, $structure, 'BRICKS_VERSION', '2.3', static function ( $post, $view ) {
        if ( ! current_user_can( 'edit_post', $post->ID )
            || ! is_callable( array( '\Bricks\Capabilities', 'current_user_can_use_builder' ) )
            || ! \Bricks\Capabilities::current_user_can_use_builder( $post->ID ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $raw = Morawp_Directory_Builder_Structure::raw_meta( $post->ID, '_bricks_page_content_2' );
        if ( is_wp_error( $raw ) ) {
            return $raw;
        }
        if ( null === $raw ) {
            $mode = Morawp_Directory_Builder_Structure::raw_meta( $post->ID, '_bricks_editor_mode' );
            if ( is_wp_error( $mode ) ) {
                return $mode;
            }
            return 'bricks' === $mode ? $view->truncated() : $view->inactive();
        }

        $records = Morawp_Directory_Builder_Structure::stored_array( $raw );
        return $view->flat( $records, static function ( $node, $position ) {
            $id = $node['id'] ?? null;
            $parent = $node['parent'] ?? null;
            if ( ! is_string( $id ) || '' === $id || ! ( 0 === $parent || is_string( $parent ) ) ) {
                return null;
            }
            $kind = $node['name'] ?? null;
            $type = empty( $node['global'] ) && empty( $node['cid'] )
                && in_array( $kind, array( 'section', 'container', 'block', 'div', 'heading', 'text-basic', 'text' ), true ) ? $kind : null;
            $text = in_array( $type, array( 'heading', 'text-basic', 'text' ), true ) && is_array( $node['settings'] ?? null )
                ? ( $node['settings']['text'] ?? null ) : null;
            return array( 'id' => $id, 'parent' => ( '0' === (string) $parent ? '' : $parent ), 'position' => $position, 'type' => $type, 'text' => $text );
        } );
    } );
};
