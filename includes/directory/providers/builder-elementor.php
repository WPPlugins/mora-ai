<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/builder-structure.php';


return static function () {
    $setup = 'morawp/page-builders-elementor-check-setup';
    $structure = 'morawp/page-builders-elementor-get-page-structure';
    return Morawp_Directory_Builder_Structure::handlers( $setup, $structure, 'ELEMENTOR_VERSION', '4.0', static function ( $post, $view ) {
        $active = Morawp_Directory_Builder_Structure::raw_meta( $post->ID, '_elementor_edit_mode' );
        if ( is_wp_error( $active ) ) {
            return $active;
        }
        if ( 'builder' !== $active ) {
            return $view->inactive();
        }
        if ( ! class_exists( 'Elementor\Plugin' ) || ! current_user_can( 'edit_post', $post->ID ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $document = \Elementor\Plugin::$instance->documents->get( $post->ID, false );
        if ( ! $document || ! $document->is_editable_by_current_user() ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $raw = Morawp_Directory_Builder_Structure::raw_meta( $post->ID, '_elementor_data' );
        $nodes = Morawp_Directory_Builder_Structure::json( $raw );
        return $view->tree( $nodes, static function ( $node ) {
            $type = $node['elType'] ?? null;
            if ( in_array( $type, array( 'section', 'column', 'container' ), true ) ) {
                return array( 'type' => $type, 'children' => $node['elements'] ?? array() );
            }
            $widget = $node['widgetType'] ?? null;
            if ( 'widget' !== $type || ! in_array( $widget, array( 'heading', 'text-editor' ), true ) || ! empty( $node['templateID'] ) ) {
                return null;
            }
            $key = 'heading' === $widget ? 'title' : 'editor';
            return array( 'type' => $widget, 'text' => isset( $node['settings']['__dynamic__'][ $key ] ) ? null : ( $node['settings'][ $key ] ?? null ) );
        } );
    } );
};
