<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/editorial.php';

final class Morawp_Directory_Core_Block_Navigation {
    public static function listing( $args ) {
        return Morawp_Directory_Ability::page( $args, 'block-navigation', static function ( $offset, $number ) {
            return ( new WP_Query( array(
                'post_type' => 'wp_navigation', 'post_status' => array( 'publish', 'draft', 'private' ), 'offset' => $offset,
                'posts_per_page' => $number, 'orderby' => 'ID', 'order' => 'ASC', 'no_found_rows' => true,
            ) ) )->posts;
        }, static function ( $record ) {
            $menu = self::get( array( 'menu_id' => (int) $record->ID ) );
            if ( is_wp_error( $menu ) ) {
                return null;
            }
            $item = $menu['item'];
            unset( $item['items'] );
            return $item;
        } );
    }

    public static function get( $args ) {
        $post = self::resolve( $args['menu_id'] );
        if ( ! $post ) {
            return Morawp_Directory_Ability::missing();
        }
        $content = $post->post_content;
        if ( strlen( $content ) > self::MAX_BYTES ) {
            return Morawp_Directory_Ability::conflict();
        }
        $budget = self::MAX_BLOCKS;
        $items = self::read_links( parse_blocks( $content ), $budget );
        if ( null === $items ) {
            return Morawp_Directory_Ability::conflict();
        }
        return array(
            'item' => array( 'menu_id' => (int) $post->ID, 'name' => Morawp_Directory_Ability::plain( $post->post_title ), 'item_count' => count( $items ), 'items' => $items ),
            'revision' => hash( 'sha256', $content ),
        );
    }

    private const MAX_BYTES = 262144;
    private const MAX_BLOCKS = 500;
    private const MAX_DEPTH = 12;

    private static function resolve( $id ) {
        $post = get_post( $id );
        $type = get_post_type_object( 'wp_navigation' );
        return $post && $type && 'wp_navigation' === $post->post_type && current_user_can( $type->cap->edit_posts )
            && current_user_can( 'edit_post', $id ) ? $post : null;
    }

    private static function target( $block ) {
        if ( ! in_array( $block['blockName'], array( 'core/navigation-link', 'core/navigation-submenu' ), true ) ) {
            return null;
        }
        $attrs = $block['attrs'];
        if ( ! is_int( $attrs['id'] ?? null ) || $attrs['id'] < 1 || ! is_string( $attrs['type'] ?? null ) ) {
            return null;
        }
        if ( 'post-type' === ( $attrs['kind'] ?? null ) && $attrs['type'] === get_post_type( $attrs['id'] ) ) {
            return Morawp_Directory_Editorial::target( array( 'kind' => 'post', 'post_id' => $attrs['id'] ) );
        }
        if ( 'taxonomy' === ( $attrs['kind'] ?? null ) ) {
            return Morawp_Directory_Editorial::target( array( 'kind' => 'term', 'term_id' => $attrs['id'], 'taxonomy' => $attrs['type'] ) );
        }
        return null;
    }

    private static function target_attributes( $target ) {
        if ( 'post' === $target['kind'] ) {
            $url = get_permalink( $target['post_id'] );
            $attrs = array( 'kind' => 'post-type', 'id' => $target['post_id'], 'type' => get_post_type( $target['post_id'] ) );
        } else {
            $url = get_term_link( $target['term_id'], $target['taxonomy'] );
            $attrs = array( 'kind' => 'taxonomy', 'id' => $target['term_id'], 'type' => $target['taxonomy'] );
        }
        return is_string( $url ) && Morawp_Directory_Editorial::local_url( $url ) ? $attrs + array( 'url' => $url ) : null;
    }

    private static function item( $block, $path, $target ) {
        $parent = $path;
        $position = array_pop( $parent );
        return array(
            'item_path' => $path, 'parent_path' => $parent, 'position' => $position,
            'label' => Morawp_Directory_Ability::plain( $block['attrs']['label'] ?? '' ), 'target' => $target,
        );
    }

    private static function read_links( $blocks, &$budget, $parent = array() ) {
        $items = array();
        $position = 0;
        foreach ( $blocks as $block ) {
            if ( null === $block['blockName'] ) {
                continue;
            }
            if ( --$budget < 0 || count( $parent ) >= self::MAX_DEPTH ) {
                return null;
            }
            $path = array_merge( $parent, array( $position++ ) );
            $target = self::target( $block );
            if ( ! $target ) {
                continue;
            }
            $items[] = self::item( $block, $path, $target );
            if ( $block['innerBlocks'] ) {
                $children = self::read_links( $block['innerBlocks'], $budget, $path );
                if ( null === $children ) {
                    return null;
                }
                $items = array_merge( $items, $children );
            }
        }
        return $items;
    }

    private static function editable_blocks( $blocks, &$budget, $depth = 0 ) {
        $result = array();
        foreach ( $blocks as $block ) {
            if ( --$budget < 0 || $depth >= self::MAX_DEPTH ) {
                return null;
            }
            foreach ( $block['innerContent'] as $part ) {
                if ( null !== $part && '' !== trim( $part ) ) {
                    return null;
                }
            }
            if ( null === $block['blockName'] && ! $block['innerBlocks'] ) {
                continue;
            }
            $target = self::target( $block );
            $attrs = $block['attrs'];
            $expected = $target ? self::target_attributes( $target ) : null;
            if ( ! $expected || array_diff_key( $attrs, $expected + array( 'label' => '', 'opensInNewTab' => false, 'description' => '' ) )
                || ( array_key_exists( 'url', $attrs ) && $attrs['url'] !== $expected['url'] )
                || ! self::valid_text_attribute( $attrs, 'label' ) || ! self::valid_text_attribute( $attrs, 'description' )
                || ( array_key_exists( 'opensInNewTab', $attrs ) && ! is_bool( $attrs['opensInNewTab'] ) )
                || ( 'core/navigation-link' === $block['blockName'] && $block['innerBlocks'] ) ) {
                return null;
            }
            $children = self::editable_blocks( $block['innerBlocks'], $budget, $depth + 1 );
            if ( null === $children ) {
                return null;
            }
            $result[] = self::block( $block['blockName'], $attrs, $children );
        }
        return $result;
    }

    private static function valid_text_attribute( $attrs, $key ) {
        if ( ! array_key_exists( $key, $attrs ) ) {
            return true;
        }
        $text = $attrs[ $key ];
        return is_string( $text ) && $text === Morawp_Directory_Ability::plain( $text )
            && Morawp_Directory_Ability::literal_markup( $text );
    }

    private static function block( $name, $attrs, $children = array() ) {
        return array(
            'blockName' => $name, 'attrs' => $attrs, 'innerBlocks' => $children,
            'innerHTML' => '', 'innerContent' => array_fill( 0, count( $children ), null ),
        );
    }

    public static function change( $args, $operation ) {
        if ( $args['dry_run'] ) {
            return self::change_locked( $args, $operation );
        }
        $lock_name = 'morawp_directory_block_menu_' . $args['menu_id'];
        $lock = Morawp_Persistence::acquire_lock( $lock_name );
        if ( is_wp_error( $lock ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        try {
            return self::change_locked( $args, $operation );
        } finally {
            Morawp_Persistence::release_lock( $lock_name, $lock );
        }
    }

    private static function change_locked( $args, $operation ) {
        $post = self::resolve( $args['menu_id'] );
        if ( ! $post ) {
            return Morawp_Directory_Ability::missing();
        }
        $content = $post->post_content;
        if ( strlen( $content ) > self::MAX_BYTES || ! hash_equals( hash( 'sha256', $content ), $args['revision'] ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        $parsed = parse_blocks( $content );
        // Do not silently repair a malformed document as part of a link edit.
        if ( $content !== serialize_blocks( $parsed ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        $budget = self::MAX_BLOCKS;
        $blocks = self::editable_blocks( $parsed, $budget );
        if ( null === $blocks ) {
            return Morawp_Directory_Ability::conflict();
        }
        $before = $blocks;
        $path = $args['item_path'] ?? array();
        $node = null;
        if ( 'add' !== $operation ) {
            $parent = $path;
            $index = array_pop( $parent );
            $siblings =& self::siblings( $blocks, $parent );
            if ( ! isset( $siblings[ $index ] ) ) {
                return Morawp_Directory_Ability::missing();
            }
            $node = $siblings[ $index ];
        }
        if ( 'remove' === $operation ) {
            if ( $node['innerBlocks'] ) {
                return Morawp_Directory_Ability::conflict();
            }
            array_splice( $siblings, $index, 1 );
        } elseif ( 'update' === $operation ) {
            $attrs = self::updated_attributes( $node['attrs'], $args );
            if ( null === $attrs ) {
                return Morawp_Directory_Ability::invalid();
            }
            $siblings[ $index ]['attrs'] = $node['attrs'] = $attrs;
        } else {
            $destination = $args['parent_path'];
            if ( 'move' === $operation ) {
                if ( array_slice( $destination, 0, count( $path ) ) === $path ) {
                    return Morawp_Directory_Ability::conflict();
                }
                array_splice( $siblings, $index, 1 );
                $depth = count( $parent );
                if ( array_slice( $destination, 0, $depth ) === $parent && ( $destination[ $depth ] ?? -1 ) > $index ) {
                    --$destination[ $depth ];
                }
            } else {
                $attrs = self::updated_attributes( array(), $args );
                if ( null === $attrs ) {
                    return Morawp_Directory_Ability::invalid();
                }
                $node = self::block( 'core/navigation-link', $attrs );
            }
            $siblings =& self::siblings( $blocks, $destination );
            if ( null === $siblings || $args['position'] > count( $siblings ) ) {
                return Morawp_Directory_Ability::conflict();
            }
            array_splice( $siblings, $args['position'], 0, array( $node ) );
            $path = array_merge( $destination, array( $args['position'] ) );
        }
        unset( $siblings );
        self::refresh_slots( $blocks );
        $changed = $before !== $blocks;
        $next = $changed ? serialize_blocks( $blocks ) : $content;
        $budget = self::MAX_BLOCKS;
        if ( strlen( $next ) > self::MAX_BYTES || ( $changed && null === self::editable_blocks( parse_blocks( $next ), $budget ) ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        if ( $changed && ! $args['dry_run'] ) {
            $data = self::filter_update( $post, $next );
            if ( is_wp_error( $data ) ) {
                return $data;
            }
            $next = $data['post_content'];
            $budget = self::MAX_BLOCKS;
            $parsed = parse_blocks( $next );
            $filtered_blocks = self::editable_blocks( $parsed, $budget );
            if ( null === $filtered_blocks || $next !== serialize_blocks( $parsed )
                || ! self::same_tree( $blocks, $filtered_blocks ) ) {
                return Morawp_Directory_Ability::conflict();
            }
            // The menu write keeps its slug, but its Core save hooks can write a revision.
            $saved = Morawp_Directory_Ability::without_trashed_slug_reclamation( static fn() => self::save_revision( $post, $data ) );
            if ( is_wp_error( $saved ) ) {
                return $saved;
            }
        }
        return array(
            'dry_run' => $args['dry_run'], 'changed' => $changed, 'menu_id' => (int) $post->ID,
            'item' => self::item( $node, $path, self::target( $node ) ), 'revision' => hash( 'sha256', $next ),
        );
    }

    private static function same_tree( $expected, $filtered ) {
        if ( count( $expected ) !== count( $filtered ) ) {
            return false;
        }
        foreach ( $expected as $index => $block ) {
            $actual = $filtered[ $index ];
            $expected_attrs = $block['attrs'];
            $actual_attrs = $actual['attrs'];
            ksort( $expected_attrs );
            ksort( $actual_attrs );
            if ( $block['blockName'] !== $actual['blockName'] || $expected_attrs !== $actual_attrs
                || ! self::same_tree( $block['innerBlocks'], $actual['innerBlocks'] ) ) {
                return false;
            }
        }
        return true;
    }

    private static function filter_update( $before, $content ) {
        $postarr = get_object_vars( $before );
        unset( $postarr['filter'] );
        $postarr['post_content'] = $content;
        $postarr['post_modified_gmt'] = current_time( 'mysql', true );
        $postarr['post_modified'] = get_date_from_gmt( $postarr['post_modified_gmt'] );

        $unsanitized = wp_slash( $postarr );
        $sanitized = sanitize_post( $unsanitized, 'db' );
        $data = $sanitized;
        unset( $data['ID'], $data['filter'] );
        // A navigation document may be empty when its last link is removed.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Preserve Core's explicit save veto.
        if ( apply_filters( 'wp_insert_post_empty_content', false, $sanitized ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Run the native post-data filter.
        $filtered = apply_filters( 'wp_insert_post_data', $data, $sanitized, $unsanitized, true );
        if ( ! is_array( $filtered ) || ! is_string( $filtered['post_content'] ?? null ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        $filtered = wp_unslash( $filtered );
        if ( $filtered['post_content'] === $before->post_content || strlen( $filtered['post_content'] ) > self::MAX_BYTES ) {
            return Morawp_Directory_Ability::conflict();
        }
        // This Ability updates the menu content and modification timestamps only.
        unset( $postarr['ID'] );
        $postarr['post_content'] = $filtered['post_content'];
        foreach ( $postarr as $field => $value ) {
            if ( ! array_key_exists( $field, $filtered ) || (string) $value !== $filtered[ $field ] && $value !== $filtered[ $field ] ) {
                return Morawp_Directory_Ability::conflict();
            }
        }
        return count( $postarr ) === count( $filtered ) ? $filtered : Morawp_Directory_Ability::conflict();
    }

    private static function save_revision( $before, $data ) {
        global $wpdb;
        $content = $data['post_content'];
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Preserve the native pre-update hook before attempting the write.
        do_action( 'pre_post_update', $before->ID, $data );
        // The Site Editor does not use our menu lock. Compare the exact stored bytes in the write.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The revision predicate requires SQL and the post cache is invalidated below.
        $updated = $wpdb->query( $wpdb->prepare(
            'UPDATE %i SET post_content = %s, post_modified = %s, post_modified_gmt = %s
            WHERE ID = %d AND post_type = %s AND post_status = %s
                AND post_modified_gmt = %s AND BINARY post_content = %s',
            $wpdb->posts, $content, $data['post_modified'], $data['post_modified_gmt'],
            $before->ID, $before->post_type, $before->post_status, $before->post_modified_gmt, $before->post_content
        ) );
        if ( 0 === $updated ) {
            return Morawp_Directory_Ability::conflict();
        }
        if ( false === $updated ) {
            return Morawp_Directory_Ability::indeterminate();
        }

        clean_post_cache( $before->ID );
        $after = self::resolve( (int) $before->ID );
        if ( ! $after || $after->post_content !== $content || $after->post_status !== $before->post_status ) {
            return Morawp_Directory_Ability::indeterminate();
        }
        wp_transition_post_status( $after->post_status, $before->post_status, $after );
        // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Preserve WordPress's post-update hooks after a successful conditional write.
        do_action( 'edit_post_wp_navigation', $after->ID, $after );
        do_action( 'edit_post', $after->ID, $after );
        do_action( 'post_updated', $after->ID, $after, $before );
        do_action( 'save_post_wp_navigation', $after->ID, $after, true );
        do_action( 'save_post', $after->ID, $after, true );
        do_action( 'wp_insert_post', $after->ID, $after, true );
        // phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        wp_after_insert_post( $after, true, $before );

        $saved = self::resolve( (int) $before->ID );
        return $saved && $saved->post_content === $content && $saved->post_status === $before->post_status
            ? true : Morawp_Directory_Ability::indeterminate();
    }

    private static function updated_attributes( $attrs, $args ) {
        if ( isset( $args['target'] ) ) {
            $target = Morawp_Directory_Editorial::target( $args['target'] );
            $expected = $target ? self::target_attributes( $target ) : null;
            if ( ! $expected ) {
                return null;
            }
            $attrs = array_replace( $attrs, $expected );
        }
        if ( isset( $args['label'] ) ) {
            $attrs['label'] = Morawp_Directory_Ability::plain( $args['label'] );
        }
        return self::valid_text_attribute( $attrs, 'label' ) ? $attrs : null;
    }

    private static function &siblings( &$blocks, $path ) {
        $children =& $blocks;
        foreach ( $path as $index ) {
            if ( 'core/navigation-submenu' !== ( $children[ $index ]['blockName'] ?? null ) ) {
                $missing = null;
                return $missing;
            }
            $children =& $children[ $index ]['innerBlocks'];
        }
        return $children;
    }

    private static function refresh_slots( &$blocks ) {
        foreach ( $blocks as &$block ) {
            self::refresh_slots( $block['innerBlocks'] );
            $block['innerContent'] = array_fill( 0, count( $block['innerBlocks'] ), null );
        }
    }
}

return static function () {
    return array(
        'morawp/wordpress-core-list-block-navigation-menus' => array( Morawp_Directory_Core_Block_Navigation::class, 'listing' ),
        'morawp/wordpress-core-get-block-navigation-menu' => array( Morawp_Directory_Core_Block_Navigation::class, 'get' ),
        'morawp/wordpress-core-add-block-navigation-link' => static function ( $args ) { return Morawp_Directory_Core_Block_Navigation::change( $args, 'add' ); },
        'morawp/wordpress-core-update-block-navigation-link' => static function ( $args ) { return Morawp_Directory_Core_Block_Navigation::change( $args, 'update' ); },
        'morawp/wordpress-core-remove-block-navigation-link' => static function ( $args ) { return Morawp_Directory_Core_Block_Navigation::change( $args, 'remove' ); },
        'morawp/wordpress-core-reorder-block-navigation-link' => static function ( $args ) { return Morawp_Directory_Core_Block_Navigation::change( $args, 'move' ); },
    );
};
