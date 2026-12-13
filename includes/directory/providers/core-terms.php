<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/editorial.php';

final class Morawp_Directory_Core_Terms {
    private static function term_fields( $term ) {
        return array(
            'term_id' => (int) $term->term_id, 'taxonomy' => $term->taxonomy,
            'name' => Morawp_Directory_Ability::plain( $term->name ), 'slug' => $term->slug,
            'description' => $term->description,
            'parent' => (int) $term->parent, 'count' => (int) $term->count,
        );
    }

    private static function bound_description( $item ) {
        $item['description'] = Morawp_Directory_Ability::bounded_html( $item['description'] );
        return $item;
    }

    public static function listing( $args ) {
        $taxonomy = Morawp_Directory_Editorial::taxonomy( $args['taxonomy'] );
        if ( ! $taxonomy || ! Morawp_Directory_Editorial::can_read_term( $taxonomy ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        return Morawp_Directory_Ability::page( $args, 'editorial-terms', static function ( $offset, $number ) use ( $args, $taxonomy ) {
            return get_terms( array(
                'taxonomy' => $taxonomy->name, 'hide_empty' => false, 'offset' => $offset, 'number' => $number,
                'orderby' => 'term_id', 'search' => Morawp_Directory_Ability::plain( $args['search'] ?? '' ),
            ) );
        }, static function ( $term ) use ( $taxonomy ) {
            return $taxonomy->name === $term->taxonomy ? self::bound_description( self::term_fields( $term ) ) : null;
        } );
    }

    public static function get( $args ) {
        $taxonomy = Morawp_Directory_Editorial::taxonomy( $args['taxonomy'] );
        $term = $taxonomy && Morawp_Directory_Editorial::can_read_term( $taxonomy )
            ? Morawp_Directory_Editorial::term( $args['term_id'], $taxonomy->name ) : null;
        return $term ? array( 'item' => self::bound_description( self::term_fields( $term ) ) ) : Morawp_Directory_Ability::missing();
    }

    private static function writable_taxonomy( $name ) {
        return in_array( $name, array( 'category', 'post_tag' ), true ) ? Morawp_Directory_Editorial::taxonomy( $name ) : null;
    }

    public static function save( $args ) {
        $taxonomy = self::writable_taxonomy( $args['taxonomy'] );
        $id = $args['term_id'] ?? 0;
        if ( ! $taxonomy || ( $id ? ! current_user_can( 'edit_term', $id ) : ! current_user_can( $taxonomy->cap->edit_terms ) ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $term = $id ? Morawp_Directory_Editorial::term( $id, $taxonomy->name ) : null;
        if ( $id && ! $term ) {
            return Morawp_Directory_Ability::missing();
        }
        $original = $term ? self::term_fields( $term ) : array(
            'term_id' => 0, 'taxonomy' => $taxonomy->name, 'name' => '', 'slug' => '', 'description' => '', 'parent' => 0, 'count' => 0,
        );
        $item = $original;
        $fields = array();
        if ( isset( $args['name'] ) ) {
            $fields['name'] = Morawp_Directory_Ability::plain( $args['name'] );
        }
        if ( isset( $args['slug'] ) || ! $id ) {
            $fields['slug'] = sanitize_title( Morawp_Directory_Ability::plain( $args['slug'] ?? $fields['name'] ) );
        }
        if ( isset( $args['description'] ) ) {
            $fields['description'] = Morawp_Directory_Ability::inert_text( $args['description'], 'pre_term_description' );
            if ( is_wp_error( $fields['description'] ) ) {
                return $fields['description'];
            }
        }
        if ( isset( $args['parent'] ) ) {
            $parent = $args['parent'];
            if ( $parent && ( ! $taxonomy->hierarchical || $id === $parent || ! Morawp_Directory_Editorial::term( $parent, $taxonomy->name )
                    || ! current_user_can( 'edit_term', $parent ) || ( $id && in_array( $id, get_ancestors( $parent, $taxonomy->name, 'taxonomy' ), true ) ) ) ) {
                return Morawp_Directory_Ability::invalid();
            }
            $fields['parent'] = $parent;
        }
        $item = $fields + $original;
        if ( '' === $item['name'] || '' === $item['slug'] ) {
            return Morawp_Directory_Ability::invalid();
        }
        if ( isset( $fields['slug'] ) && ( $id || $args['dry_run'] ) ) {
            $item['slug'] = Morawp_Directory_Editorial::unique_term_slug( $fields['slug'], (object) array(
                'term_id' => $id, 'taxonomy' => $taxonomy->name, 'parent' => $item['parent'], 'slug' => $original['slug'],
            ) );
            if ( $id ) {
                $fields['slug'] = $item['slug'];
            }
        }
        $changed = ! $id || array_diff_assoc( $item, $original );
        if ( $changed && ! $args['dry_run'] ) {
            $slashed = wp_slash( $fields );
            $result = $id ? wp_update_term( $id, $taxonomy->name, $slashed ) : Morawp_Directory_Editorial::insert_term( $taxonomy->name, $slashed );
            if ( is_wp_error( $result ) && 'morawp_ability_conflict' === $result->get_error_code() ) {
                return $result;
            }
            $saved = is_wp_error( $result ) ? null : Morawp_Directory_Editorial::term( $result['term_id'], $taxonomy->name );
            if ( ! $saved ) {
                return Morawp_Directory_Ability::indeterminate();
            }
            $item = self::term_fields( $saved );
            if ( array_diff_assoc( array_diff_key( $fields, array( 'slug' => true ) ), $item ) ) {
                return Morawp_Directory_Ability::indeterminate();
            }
        }
        return array( 'dry_run' => $args['dry_run'], 'changed' => (bool) $changed, 'item' => ! $args['dry_run'] || ! isset( $fields['description'] ) ? self::bound_description( $item ) : $item );
    }
}

return static function () {
    return array(
        'morawp/wordpress-core-list-editorial-terms' => array( Morawp_Directory_Core_Terms::class, 'listing' ),
        'morawp/wordpress-core-get-editorial-term' => array( Morawp_Directory_Core_Terms::class, 'get' ),
        'morawp/wordpress-core-create-editorial-term' => array( Morawp_Directory_Core_Terms::class, 'save' ),
        'morawp/wordpress-core-update-editorial-term' => array( Morawp_Directory_Core_Terms::class, 'save' ),
    );
};
