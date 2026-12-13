<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/editorial.php';

final class Morawp_Directory_Core_Classic_Navigation {
    public static function listing( $args ) {
        return Morawp_Directory_Ability::page( $args, 'classic-menus', static function ( $offset, $number ) {
            return get_terms( array( 'taxonomy' => 'nav_menu', 'hide_empty' => false, 'number' => $number, 'offset' => $offset, 'orderby' => 'term_id' ) );
        }, static function ( $term ) {
            if ( 'nav_menu' !== $term->taxonomy || ! current_user_can( 'edit_term', (int) $term->term_id ) ) {
                return null;
            }
            return array( 'menu_id' => (int) $term->term_id, 'name' => Morawp_Directory_Ability::plain( $term->name ), 'item_count' => (int) $term->count );
        } );
    }

    public static function get( $args ) {
        $menu = self::menu( $args['menu_id'] );
        if ( is_wp_error( $menu ) ) {
            return $menu;
        }
        $item = self::project( $menu['term'], $menu['items'] );
        if ( $item['items'] ) {
            $terms = wp_get_object_terms( array_column( $item['items'], 'item_id' ), 'nav_menu',
                array( 'fields' => 'all_with_object_id', 'cache_results' => false ) );
            if ( is_wp_error( $terms ) ) {
                return Morawp_Directory_Ability::conflict();
            }
            foreach ( array_count_values( array_column( $terms, 'object_id' ) ) as $count ) {
                if ( $count > 1 ) {
                    return self::shared_item_error();
                }
            }
        }
        return array( 'item' => $item );
    }

    private static function menu( $id ) {
        $term = wp_get_nav_menu_object( $id );
        if ( ! $term || (int) $term->term_id !== $id || 'nav_menu' !== $term->taxonomy || ! current_user_can( 'edit_term', $id ) ) {
            return Morawp_Directory_Ability::missing();
        }
        $records = wp_get_nav_menu_items( $id, array( 'nopaging' => false, 'posts_per_page' => 501, 'post_status' => 'any', 'output' => OBJECT ) );
        if ( ! is_array( $records ) || count( $records ) > 500 ) {
            return Morawp_Directory_Ability::conflict();
        }
        $items = array();
        foreach ( $records as $record ) {
            $item_id = (int) $record->ID;
            if ( 'nav_menu_item' !== $record->post_type || ! has_term( $id, 'nav_menu', $item_id ) || ! current_user_can( 'edit_post', $item_id ) ) {
                return Morawp_Directory_Ability::forbidden();
            }
            $kind = $record->type;
            $target = null;
            if ( 'publish' === $record->post_status && 'post_type' === $kind ) {
                $target = Morawp_Directory_Editorial::target( array( 'kind' => 'post', 'post_id' => (int) $record->object_id ) );
            } elseif ( 'publish' === $record->post_status && 'taxonomy' === $kind ) {
                $target = Morawp_Directory_Editorial::target( array( 'kind' => 'term', 'term_id' => (int) $record->object_id, 'taxonomy' => $record->object ) );
            }
            $items[ $item_id ] = array(
                'item_id' => $item_id, 'parent_id' => (int) $record->menu_item_parent,
                'label' => Morawp_Directory_Ability::plain( $record->title ), 'target' => $target,
            );
        }
        return compact( 'term', 'items' );
    }

    private static function shared_item_error() {
        return Morawp_Directory_Ability::error( 'morawp_classic_menu_item_shared',
            __( 'This item belongs to more than one classic menu. Edit the shared item in WordPress.', 'mora-ai' ), 409 );
    }

    private static function project( $term, $items ) {
        $safe = array();
        $positions = array();
        foreach ( $items as $item ) {
            $parent = $item['parent_id'];
            $item['position'] = $positions[ $parent ] ?? 0;
            $positions[ $parent ] = $item['position'] + 1;
            if ( $item['target'] && self::valid_parent( $items, $item['item_id'], $parent ) ) {
                $safe[] = $item;
            }
        }
        return array( 'menu_id' => (int) $term->term_id, 'name' => Morawp_Directory_Ability::plain( $term->name ), 'item_count' => count( $safe ), 'items' => $safe );
    }

    private static function valid_parent( $items, $child, $parent ) {
        $seen = array( $child => true );
        for ( $depth = 0; $parent && $depth < 12; ++$depth ) {
            if ( isset( $seen[ $parent ] ) || empty( $items[ $parent ]['target'] ) ) {
                return false;
            }
            $seen[ $parent ] = true;
            $parent = $items[ $parent ]['parent_id'];
        }
        return 0 === $parent;
    }

    public static function add( $args ) {
        $lock_name = 'morawp_directory_classic_menu_' . $args['menu_id'];
        $lock = $args['dry_run'] ? null : Morawp_Persistence::acquire_lock( $lock_name );
        if ( is_wp_error( $lock ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        try {
            return self::add_locked( $args );
        } finally {
            if ( null !== $lock ) {
                Morawp_Persistence::release_lock( $lock_name, $lock );
            }
        }
    }

    private static function add_locked( $args ) {
        $menu_id = $args['menu_id'];
        $menu = self::menu( $menu_id );
        if ( is_wp_error( $menu ) ) {
            return $menu;
        }
        $items = $menu['items'];
        $target = Morawp_Directory_Editorial::target( $args['target'] );
        $parent_id = $args['parent_id'];
        if ( ! $target || count( $items ) >= 500 || ! self::valid_parent( $items, 0, $parent_id ) ) {
            return Morawp_Directory_Ability::invalid();
        }

        $label = Morawp_Directory_Ability::plain( $args['label'] );
        if ( '' === $label ) {
            $title = 'post' === $target['kind'] ? get_post_field( 'post_title', $target['post_id'], 'raw' )
                : get_term_field( 'name', $target['term_id'], $target['taxonomy'], 'raw' );
            if ( ! is_string( $title ) ) {
                return Morawp_Directory_Ability::conflict();
            }
            $label = Morawp_Directory_Ability::plain( $title );
        }
        if ( ! Morawp_Directory_Ability::literal_markup( $label ) ) {
            return Morawp_Directory_Ability::invalid();
        }

        $items[0] = array( 'item_id' => 0, 'parent_id' => $parent_id, 'label' => $label, 'target' => $target );
        $item = self::item( $menu['term'], $items, 0 );
        if ( ! $args['dry_run'] ) {
            $position = self::append_order( $menu['term'] );
            if ( null === $position ) {
                return Morawp_Directory_Ability::conflict();
            }
            $new_id = self::insert( $menu_id, $item, $position );
            if ( is_wp_error( $new_id ) || ! $new_id ) {
                return Morawp_Directory_Ability::indeterminate();
            }
            $saved = self::menu( $menu_id );
            $actual = is_wp_error( $saved ) ? null : self::item( $saved['term'], $saved['items'], (int) $new_id );
            if ( ! $actual || $actual['target'] !== $target || $actual['parent_id'] !== $parent_id || $actual['label'] !== $label
                || $position !== (int) get_post_field( 'menu_order', $new_id, 'raw' ) ) {
                return Morawp_Directory_Ability::indeterminate();
            }
            $item = $actual;
        }

        return array( 'dry_run' => $args['dry_run'], 'changed' => true, 'menu_id' => $menu_id, 'item' => $item );
    }

    private static function append_order( $term ) {
        global $wpdb;
        // Core's menu queries omit some stored posts. Read the current term membership under the append lock.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A fresh aggregate of all stored item orders is required.
        $last = $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(MAX(items.menu_order), 0)
            FROM {$wpdb->term_relationships} AS relationships
            INNER JOIN {$wpdb->posts} AS items ON items.ID = relationships.object_id
            WHERE relationships.term_taxonomy_id = %d AND items.post_type = %s",
            (int) $term->term_taxonomy_id,
            'nav_menu_item'
        ) );
        return null === $last ? null : max( 0, (int) $last ) + 1;
    }

    private static function item( $term, $items, $id ) {
        foreach ( self::project( $term, $items )['items'] as $item ) {
            if ( $id === $item['item_id'] ) {
                return $item;
            }
        }
        return null;
    }

    private static function insert( $menu_id, $item, $position ) {
        $target = $item['target'];
        $fields = array(
            'menu-item-title' => $item['label'], 'menu-item-parent-id' => $item['parent_id'],
            'menu-item-position' => $position, 'menu-item-status' => 'publish',
        );
        if ( 'post' === $target['kind'] ) {
            $fields += array( 'menu-item-type' => 'post_type', 'menu-item-object' => get_post_type( $target['post_id'] ), 'menu-item-object-id' => $target['post_id'] );
        } else {
            $fields += array( 'menu-item-type' => 'taxonomy', 'menu-item-object' => $target['taxonomy'], 'menu-item-object-id' => $target['term_id'] );
        }
        return Morawp_Directory_Ability::without_trashed_slug_reclamation(
            static fn() => wp_update_nav_menu_item( $menu_id, 0, wp_slash( $fields ) )
        );
    }
}

return static function () {
    return array(
        'morawp/wordpress-core-list-classic-menus' => array( Morawp_Directory_Core_Classic_Navigation::class, 'listing' ),
        'morawp/wordpress-core-get-classic-menu' => array( Morawp_Directory_Core_Classic_Navigation::class, 'get' ),
        'morawp/wordpress-core-add-classic-menu-item' => array( Morawp_Directory_Core_Classic_Navigation::class, 'add' ),
    );
};
