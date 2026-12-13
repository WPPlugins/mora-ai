<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/builder-structure.php';


return static function () {
    $setup = 'morawp/page-builders-divi-check-setup';
    $structure = 'morawp/page-builders-divi-get-page-structure';
    return Morawp_Directory_Builder_Structure::handlers( $setup, $structure, 'ET_BUILDER_VERSION', '4.27.6', static function ( $post, $view ) {
        if ( ! function_exists( 'et_pb_is_allowed' ) || ! et_pb_is_allowed( 'use_visual_builder' ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $active = Morawp_Directory_Builder_Structure::raw_meta( $post->ID, '_et_pb_use_builder' );
        if ( is_wp_error( $active ) ) {
            return $active;
        }
        if ( 'on' !== $active ) {
            return $view->inactive();
        }
        $content = $post->post_content;
        if ( strlen( $content ) > Morawp_Directory_Builder_Structure::MAX_RAW ) {
            return $view->truncated();
        }
        $divi5 = Morawp_Directory_Builder_Structure::raw_meta( $post->ID, '_et_pb_use_divi_5' );
        if ( is_wp_error( $divi5 ) ) {
            return $divi5;
        }
        if ( 'on' !== $divi5 ) {
            return $view->shortcodes(
                $content,
                array( 'et_pb_section', 'et_pb_row', 'et_pb_row_inner', 'et_pb_column', 'et_pb_column_inner' ),
                array( 'et_pb_text' )
            );
        }

        // Use the Core block tokenizer directly. Do not invoke Divi's renderer
        // or a site-selected block parser over the stored document.
        if ( ! str_contains( $content, '<!-- wp:divi/' ) || substr_count( $content, '<!-- wp:' ) > Morawp_Directory_Builder_Structure::MAX_NODES ) {
            return $view->truncated();
        }
        return $view->tree( ( new WP_Block_Parser() )->parse( $content ), static function ( $block ) {
            $type = $block['blockName'];
            if ( in_array( $type, array( 'divi/section', 'divi/row', 'divi/column', 'divi/group' ), true ) ) {
                return array( 'type' => $type, 'children' => $block['innerBlocks'] );
            }
            if ( ! in_array( $type, array( 'divi/text', 'divi/heading' ), true ) ) {
                return null;
            }
            $value = $block['attrs']['module']['content']['text']['desktop']['value'] ?? null;
            return array( 'type' => $type, 'text' => $value );
        } );
    } );
};
