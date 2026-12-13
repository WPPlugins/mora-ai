<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Morawp_Directory_Editorial {
    public static function type( $name ) {
        $type = get_post_type_object( $name );
        if ( ! $type || ! $type->public || ! $type->show_ui ) {
            return null;
        }
        if ( in_array( $name, array( 'post', 'page' ), true ) ) {
            return $type;
        }
        // Require an ordinary public WordPress editor and the Core posts REST
        // controller. Vendor-owned object APIs use their dedicated providers.
        if ( array_intersect( array( 'product_type', 'product_visibility' ), get_object_taxonomies( $name ) ) ) {
            return null;
        }
        return ! $type->_builtin && $type->publicly_queryable && $type->show_in_rest
            && in_array( $type->rest_controller_class, array( false, null, 'WP_REST_Posts_Controller' ), true )
            && post_type_supports( $name, 'editor' ) ? $type : null;
    }

    public static function post( $id, $capability = 'read_post', $body = false ) {
        $post = get_post( $id );
        if ( ! $post || ! self::type( $post->post_type ) || self::service_page( $post ) || ! current_user_can( $capability, $id ) ) {
            return null;
        }
        if ( $body && ( self::builder_document( $post ) || ( '' !== $post->post_password && ! current_user_can( 'edit_post', $id ) ) ) ) {
            return null;
        }
        return $post;
    }

    private static function service_page( $post ) {
        if ( 'page' !== $post->post_type ) {
            return false;
        }
        return self::option_references_post( (int) $post->ID, self::SERVICE_PAGE_OPTIONS );
    }

    private const SERVICE_PAGE_OPTIONS = array(
        'wp_page_for_privacy_policy',
        'woocommerce_shop_page_id',
        'woocommerce_cart_page_id',
        'woocommerce_checkout_page_id',
        'woocommerce_myaccount_page_id',
        'woocommerce_terms_page_id',
    );

    public static function site_post( $id ) {
        return self::option_references_post( $id, array_merge( self::SERVICE_PAGE_OPTIONS, array(
            'page_on_front',
            'page_for_posts',
            'elementor_active_kit',
            'elementor_maintenance_mode_template_id',
            'elementor_woocommerce_purchase_summary_page_id',
        ) ) );
    }

    public static function site_menu_item_for( $id, $kind, $taxonomy = '' ) {
        // Core permanently deletes these items when their linked object is deleted.
        foreach ( wp_get_associated_nav_menu_items( $id, $kind, $taxonomy ) as $item_id ) {
            if ( self::site_post( (int) $item_id ) ) {
                return true;
            }
        }
        return false;
    }

    public static function site_attachment( $id ) {
        if ( self::site_post( $id ) || self::option_references_post( $id, array( 'site_icon', 'site_logo', 'woocommerce_placeholder_image' ) )
            || $id === (int) get_theme_mod( 'custom_logo' ) || self::site_menu_item_for( $id, 'post_type' ) ) {
            return true;
        }
        foreach ( array( 'widget_media_image', 'widget_media_audio', 'widget_media_video', 'widget_media_gallery' ) as $option ) {
            foreach ( (array) get_option( $option, array() ) as $widget ) {
                if ( is_array( $widget ) && ( $id === (int) ( $widget['attachment_id'] ?? 0 )
                    || in_array( $id, array_map( 'intval', (array) ( $widget['ids'] ?? array() ) ), true ) ) ) {
                    return true;
                }
            }
        }
        // Core also clears header and background theme mods by matching URLs.
        $url = wp_get_attachment_url( $id );
        $header = get_theme_mod( 'header_image_data' );
        return ( $url && in_array( $url, array( get_header_image(), get_background_image() ), true ) )
            || $id === (int) ( ( (array) $header )['attachment_id'] ?? 0 );
    }

    private static function option_references_post( $id, $options ) {
        foreach ( $options as $option ) {
            if ( $id === (int) get_option( $option ) ) {
                return true;
            }
        }
        return false;
    }

    public static function builder_document( $post, $fresh = false ) {
        $id = (int) $post->ID;
        $meta = static function ( $key ) use ( $id ) {
            return get_post_meta( $id, $key, true );
        };
        if ( $fresh ) {
            $fresh_meta = self::fresh_post_meta( $id );
            if ( null === $fresh_meta ) {
                return true;
            }
            $meta = static function ( $key ) use ( $fresh_meta ) {
                return maybe_unserialize( $fresh_meta[ $key ][0] ?? '' );
            };
        }
        return (bool) ( $meta( '_elementor_edit_mode' )
            || $meta( '_et_pb_use_builder' ) === 'on'
            || $meta( '_fl_builder_enabled' )
            || $meta( '_bricks_editor_mode' )
            || $meta( '_bricks_page_content_2' )
            || $meta( '_breakdance_data' )
            || $meta( '_wpb_vc_js_status' )
            || preg_match( '/\[(?:vc_|et_pb_|fusion_|av_)|<!--\s+wp:(?!core\/)[a-z0-9-]+\//i', $post->post_content ) );
    }

    public static function fresh_post_meta( $id ) {
        global $wpdb;
        wp_cache_delete( $id, 'post_meta' );
        $meta = update_meta_cache( 'post', array( $id ) );
        if ( '' !== $wpdb->last_error || ! is_array( $meta[ $id ] ?? null ) ) {
            // Core can cache an empty result even if the read failed.
            wp_cache_delete( $id, 'post_meta' );
            return null;
        }
        return $meta[ $id ];
    }

    public static function taxonomy( $name ) {
        $taxonomy = get_taxonomy( $name );
        if ( ! $taxonomy || ! $taxonomy->public || ! $taxonomy->show_ui || ! $taxonomy->object_type ) {
            return null;
        }
        foreach ( $taxonomy->object_type as $type ) {
            if ( ! self::type( $type ) ) {
                return null;
            }
        }
        return $taxonomy;
    }

    public static function can_read_term( $taxonomy ) {
        return current_user_can( 'read' ) && ( current_user_can( $taxonomy->cap->assign_terms ) || current_user_can( $taxonomy->cap->edit_terms ) );
    }

    public static function term( $id, $name ) {
        $term = get_term( $id, $name );
        return $term && ! is_wp_error( $term ) && $name === $term->taxonomy ? $term : null;
    }

    public static function image( $id, $publishing_parent_id = 0, $fresh = false ) {
        $attachment = $fresh ? self::fresh_post( $id ) : get_post( $id );
        if ( ! $attachment || 'attachment' !== $attachment->post_type
            || ! in_array( $attachment->post_status, array( 'inherit', 'publish' ), true )
            || '' !== $attachment->post_password || ! current_user_can( 'read_post', $id )
            || ! in_array( $attachment->post_mime_type, array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif' ), true )
            || ! wp_attachment_is_image( $fresh ? $attachment : $id ) ) {
            return false;
        }
        if ( ! $attachment->post_parent ) {
            return true;
        }
        $parent = $fresh ? self::fresh_post( $attachment->post_parent ) : get_post( $attachment->post_parent );
        return $parent && ( self::public_post( $parent )
            || ( (int) $attachment->post_parent === $publishing_parent_id
                && '' === $parent->post_password && is_post_type_viewable( $parent->post_type ) ) );
    }

    private static function fresh_post( $id ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Use the current attachment or parent state in the final publication check.
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT ID, post_type, post_status, post_password, post_parent, post_mime_type FROM %i WHERE ID = %d',
            $wpdb->posts, $id
        ) );
        return $row && '' === $wpdb->last_error ? new WP_Post( $row ) : null;
    }

    public static function raw_thumbnail_id( $post_id ) {
        return (int) get_post_meta( $post_id, '_thumbnail_id', true );
    }

    public static function exposure_conflict() {
        return Morawp_Directory_Ability::error( 'morawp_ability_conflict',
            __( 'The saved content or images prevent this change. Fix them while the record is a draft, then try again.', 'mora-ai' ), 409 );
    }

    public static function stored_body_allowed( $post ) {
        return ! self::builder_document( $post )
            && $post->post_content === self::editorial_content( $post->post_content, true )
            && $post->post_excerpt === self::editorial_content( $post->post_excerpt, true );
    }

    public static function content( $value ) {
        return self::editorial_content( Morawp_Directory_Ability::without_styles( $value ), false );
    }

    private static function editorial_content( $value, $stored ) {
        $blocks = ( new WP_Block_Parser() )->parse( $value );
        $budget = 250;
        return self::editorial_blocks( $blocks, $budget, $stored );
    }

    private static function editorial_blocks( $blocks, &$budget, $stored, $depth = 0 ) {
        if ( $depth > 12 ) {
            return Morawp_Directory_Ability::invalid();
        }
        $html = '';
        $static = array( 'core/paragraph', 'core/heading', 'core/list', 'core/list-item', 'core/quote',
            'core/code', 'core/preformatted', 'core/separator', 'core/verse' );
        foreach ( $blocks as $block ) {
            if ( --$budget < 0 ) {
                return Morawp_Directory_Ability::invalid();
            }
            $body = '';
            $child = 0;
            foreach ( $block['innerContent'] as $part ) {
                if ( null === $part && isset( $block['innerBlocks'][ $child ] ) ) {
                    $nested = self::editorial_blocks( array( $block['innerBlocks'][ $child++ ] ), $budget, $stored, $depth + 1 );
                    if ( is_wp_error( $nested ) ) {
                        return $nested;
                    }
                    $body .= $nested;
                } elseif ( is_string( $part ) ) {
                    $part = preg_replace( '/<!--.*?-->/s', '', $part );
                    $clean = $stored ? Morawp_Directory_Ability::stored_html( $part ) : Morawp_Directory_Ability::remote_html( $part );
                    // Both Core KSES parsers preserve these hex entities; they normalize decimal padding differently.
                    $body .= str_replace( array( '[', ']' ), array( '&#x5B;', '&#x5D;' ), $clean );
                }
            }
            $name = $block['blockName'];
            if ( in_array( $name, $static, true ) ) {
                $attrs = self::editorial_block_attributes( $name, (array) $block['attrs'], $stored );
                $body = get_comment_delimited_block_content( $name, $attrs, $body );
            }
            $html .= $body;
        }
        return $html;
    }

    private static function editorial_block_attributes( $name, $attrs, $stored ) {
        $safe = array();
        if ( 'core/heading' === $name && in_array( $attrs['level'] ?? null, array( 1, 2, 3, 4, 5, 6 ), true ) ) {
            $safe['level'] = $attrs['level'];
        }
        if ( 'core/list' === $name && is_bool( $attrs['ordered'] ?? null ) ) {
            $safe['ordered'] = $attrs['ordered'];
        }
        if ( in_array( $name, array( 'core/paragraph', 'core/heading' ), true )
            && in_array( $attrs['align'] ?? null, array( 'left', 'center', 'right' ), true ) ) {
            $safe['align'] = $attrs['align'];
        }
        if ( $stored ) {
            $safe += self::saved_style_attributes( $attrs );
            // Preserve the native attribute order for the stored-content comparison.
            return array_intersect_key( array_replace( $attrs, $safe ), $safe );
        }
        return $safe;
    }

    private static function saved_style_attributes( $attrs ) {
        $safe = array();
        foreach ( array( 'fontSize', 'fontFamily', 'textColor', 'backgroundColor', 'gradient', 'borderColor' ) as $preset ) {
            if ( is_string( $attrs[ $preset ] ?? null ) && preg_match( '/\A[a-zA-Z0-9_-]+\z/', $attrs[ $preset ] ) ) {
                $safe[ $preset ] = $attrs[ $preset ];
            }
        }
        if ( isset( $attrs['style'] ) && self::saved_block_style_allowed( $attrs['style'] ) ) {
            $safe['style'] = $attrs['style'];
        }
        return $safe;
    }

    private static function saved_block_style_allowed( $style ) {
        if ( ! is_array( $style ) ) {
            return false;
        }
        foreach ( $style as $group => $values ) {
            if ( 'elements' === $group ? ! self::saved_element_styles_allowed( $values )
                : ! self::generated_styles_allowed( array( $group => $values ) ) ) {
                return false;
            }
        }
        return true;
    }

    private static function saved_element_styles_allowed( $elements ) {
        // Core renders these separately from the block's own declarations.
        if ( ! is_array( $elements ) ) {
            return false;
        }
        foreach ( $elements as $element => $style ) {
            if ( ! in_array( $element, array( 'link', 'button', 'heading', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ), true ) || ! is_array( $style ) ) {
                return false;
            }
            if ( array_key_exists( ':hover', $style ) ) {
                if ( 'link' !== $element || ! self::generated_styles_allowed( $style[':hover'] ) ) {
                    return false;
                }
                unset( $style[':hover'] );
            }
            if ( $style && ! self::generated_styles_allowed( $style ) ) {
                return false;
            }
        }
        return true;
    }

    private static function generated_styles_allowed( $style ) {
        if ( ! is_array( $style ) ) {
            return false;
        }
        try {
            $generated = wp_style_engine_get_styles( $style );
        } catch ( TypeError $error ) {
            return false;
        }
        // The engine's CSS string is already filtered. Check each original declaration.
        return ! empty( $generated['declarations'] )
            && Morawp_Directory_Ability::stored_css_allowed( $generated['declarations'] );
    }

    public static function public_post( $post ) {
        return 'publish' === $post->post_status && '' === $post->post_password && is_post_publicly_viewable( $post );
    }

    public static function target( $input ) {
        $kind = $input['kind'];
        if ( 'post' === $kind ) {
            $post = self::post( $input['post_id'] );
            return $post && self::public_post( $post ) && self::local_url( get_permalink( $post->ID ) )
                ? array( 'kind' => 'post', 'post_id' => (int) $post->ID ) : null;
        }
        if ( 'term' === $kind ) {
            $taxonomy = self::taxonomy( $input['taxonomy'] );
            $term = $taxonomy && self::can_read_term( $taxonomy ) ? self::term( $input['term_id'], $input['taxonomy'] ) : null;
            return $term && $taxonomy->publicly_queryable && self::local_url( get_term_link( $term ) )
                ? array( 'kind' => 'term', 'term_id' => (int) $term->term_id, 'taxonomy' => $term->taxonomy ) : null;
        }
        return null;
    }

    public static function local_url( $url ) {
        if ( ! is_string( $url ) || ! Morawp_Directory_Ability::url( $url ) ) {
            return false;
        }
        $target = wp_parse_url( $url );
        $home = wp_parse_url( home_url( '/' ) );
        return strcasecmp( $target['host'], $home['host'] ?? '' ) === 0
            && $target['scheme'] === ( $home['scheme'] ?? '' )
            && ( $target['port'] ?? null ) === ( $home['port'] ?? null );
    }

    public static function preview_post_slug( $slug, $title, $id, $post ) {
        if ( empty( $slug ) ) {
            if ( in_array( $post['status'], array( 'draft', 'pending' ), true ) ) {
                return '';
            }
            $slug = sanitize_title( $title, $id ? (string) $id : '' );
            if ( '' === $slug ) {
                return null;
            }
        }
        return wp_unique_post_slug( $slug, $id, $post['status'], $post['post_type'], $post['parent'] );
    }

    public static function insert_term( $taxonomy, $fields ) {
        // Core passes extra arguments through to created_term. Use an in-memory
        // marker so a nested insert from another hook cannot supply the proof.
        $marker = new stdClass();
        $fields['_morawp_insert_marker'] = $marker;
        $created = null;
        $record_creation = static function ( $term_id, $tt_id, $created_taxonomy, $args ) use ( $taxonomy, $marker, &$created ) {
            if ( $taxonomy === $created_taxonomy && $marker === ( $args['_morawp_insert_marker'] ?? null ) ) {
                $created = array( (int) $term_id, (int) $tt_id );
            }
        };
        add_action( 'created_term', $record_creation, PHP_INT_MIN, 4 );
        try {
            $result = wp_insert_term( $fields['name'], $taxonomy, $fields );
        } finally {
            remove_action( 'created_term', $record_creation, PHP_INT_MIN );
        }
        if ( is_wp_error( $result ) ) {
            return 'term_exists' === $result->get_error_code() ? Morawp_Directory_Ability::conflict() : $result;
        }
        // The duplicate race check can return an existing ID without firing created_term.
        return $created === array( (int) $result['term_id'], (int) $result['term_taxonomy_id'] )
            ? $result : Morawp_Directory_Ability::conflict();
    }

    public static function unique_term_slug( $slug, $term ) {
        return $slug === ( $term->slug ?? null ) ? $slug : wp_unique_term_slug( $slug, $term );
    }

    public static function date( $value ) {
        if ( ! preg_match( '/\A\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)\z/', $value ) ) {
            return null;
        }
        try {
            $date = new DateTimeImmutable( $value );
        } catch ( Exception $error ) {
            return null;
        }
        $errors = DateTimeImmutable::getLastErrors();
        return $errors && ( $errors['warning_count'] || $errors['error_count'] ) ? null : $date;
    }

    public static function local_date( $value ) {
        return '0000-00-00 00:00:00' !== $value ? mysql_to_rfc3339( $value ) : null;
    }
}
