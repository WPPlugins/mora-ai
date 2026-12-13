<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/editorial.php';

final class Morawp_Directory_Woo_Terms {
    const MAX_ANCESTORS = 64;

    public static function taxonomy( $name ) {
        $taxonomy = get_taxonomy( $name );
        return $taxonomy && is_object_in_taxonomy( 'product', $name ) ? $taxonomy : null;
    }

    public static function term( $id, $taxonomy, $cap = 'assign_term' ) {
        $term = Morawp_Directory_Editorial::term( $id, $taxonomy );
        return $term && current_user_can( $cap, $id ) ? $term : null;
    }

    public static function default_term( $taxonomy ) {
        return 'product_cat' === $taxonomy
            ? (int) ( get_option( 'default_product_cat' ) ?: get_option( 'default_term_product_cat' ) )
            : (int) get_option( 'default_term_' . $taxonomy );
    }

    public static function image( $id ) {
        return Morawp_Directory_Editorial::image( $id );
    }

    public static function description( $text ) {
        return Morawp_Directory_Ability::inert_text( $text );
    }

    private static function ancestors( $id, $taxonomy, $subject = 0, $cap = 'assign_term' ) {
        $seen = array( $subject => true );
        for ( $depth = 0; $id && $depth < self::MAX_ANCESTORS; ++$depth ) {
            if ( isset( $seen[ $id ] ) ) {
                return false;
            }
            $term = self::term( $id, $taxonomy, $cap );
            if ( ! $term ) {
                return false;
            }
            $seen[ $id ] = true;
            $id = (int) $term->parent;
        }
        return ! $id;
    }

    private static function project( $term, $listing = false ) {
        $id = (int) $term->term_id;
        $item = array(
            'term_id' => $id,
            'name' => Morawp_Directory_Ability::plain( $term->name ),
            'slug' => $term->slug,
            'description' => Morawp_Directory_Ability::bounded_html( $term->description, $listing ? 4000 : 48000 ),
            'count' => (int) $term->count,
        );
        if ( 'product_cat' === $term->taxonomy ) {
            $parent = (int) $term->parent;
            $image = (int) get_term_meta( $id, 'thumbnail_id', true );
            $item['parent'] = self::ancestors( $parent, 'product_cat', $id ) ? $parent : 0;
            $item['image_id'] = $image && self::image( $image ) ? $image : 0;
        }
        return $item;
    }

    public static function listing( $args, $taxonomy ) {
        $object = self::taxonomy( $taxonomy );
        if ( ! $object || ! Morawp_Directory_Editorial::can_read_term( $object ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        return Morawp_Directory_Ability::page( $args, $taxonomy, static function ( $offset, $number ) use ( $args, $taxonomy ) {
            return get_terms( array(
                'taxonomy' => $taxonomy, 'hide_empty' => false, 'offset' => $offset, 'number' => $number,
                'orderby' => 'term_id', 'order' => 'ASC', 'update_term_meta_cache' => 'product_cat' === $taxonomy,
                'search' => Morawp_Directory_Ability::plain( $args['search'] ?? '' ),
            ) );
        }, static function ( $term ) use ( $taxonomy ) {
            return $taxonomy === $term->taxonomy && current_user_can( 'assign_term', $term->term_id ) ? self::project( $term, true ) : null;
        } );
    }

    public static function get( $args, $taxonomy ) {
        $object = self::taxonomy( $taxonomy );
        $term = $object && Morawp_Directory_Editorial::can_read_term( $object ) ? self::term( $args['term_id'], $taxonomy ) : null;
        return $term ? array( 'item' => self::project( $term ) ) : Morawp_Directory_Ability::missing();
    }

    public static function save( $args, $taxonomy ) {
        $object = self::taxonomy( $taxonomy );
        $id = $args['term_id'] ?? 0;
        $term = $id ? self::term( $id, $taxonomy, 'edit_term' ) : null;
        if ( ! $object || ( $id ? ! $term : ! current_user_can( $object->cap->edit_terms ) ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $category = 'product_cat' === $taxonomy;
        if ( $id && $category && $id === self::default_term( $taxonomy ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        $before = $term ? self::project( $term ) : array(
            'term_id' => 0, 'name' => '', 'slug' => '', 'description' => '', 'count' => 0,
        ) + ( $category ? array( 'parent' => 0, 'image_id' => 0 ) : array() );
        $fields = array();
        if ( isset( $args['name'] ) ) {
            $fields['name'] = Morawp_Directory_Ability::plain( $args['name'] );
            if ( '' === $fields['name'] ) {
                return Morawp_Directory_Ability::invalid();
            }
        }
        if ( isset( $args['description'] ) ) {
            $fields['description'] = Morawp_Directory_Ability::inert_text( $args['description'], 'pre_term_description' );
            if ( is_wp_error( $fields['description'] ) || strlen( $fields['description'] ) > 48000 ) {
                return Morawp_Directory_Ability::invalid();
            }
        }
        if ( $category && isset( $args['parent'] ) ) {
            if ( ! self::ancestors( $args['parent'], $taxonomy, $id, 'edit_term' ) ) {
                return Morawp_Directory_Ability::invalid();
            }
            $fields['parent'] = $args['parent'];
        }
        $parent = $fields['parent'] ?? (int) ( $term->parent ?? 0 );
        if ( $category && ! self::ancestors( $parent, $taxonomy, $id ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        if ( isset( $args['slug'] ) || ! $id ) {
            $slug = sanitize_title( Morawp_Directory_Ability::plain( $args['slug'] ?? '' ) );
            if ( '' === $slug ) {
                $slug = sanitize_title( $fields['name'] ?? $before['name'] );
            }
            if ( '' === $slug ) {
                return Morawp_Directory_Ability::invalid();
            }
            $slug = Morawp_Directory_Editorial::unique_term_slug( $slug, (object) array(
                'term_id' => $id, 'taxonomy' => $taxonomy, 'parent' => $parent, 'slug' => $before['slug'],
            ) );
            if ( strlen( $slug ) > 200 ) {
                return Morawp_Directory_Ability::invalid();
            }
            $fields['slug'] = $slug;
        }
        $item = array_replace( $before, $fields );
        $image = $category ? (int) ( $args['image_id'] ?? ( $id ? get_term_meta( $id, 'thumbnail_id', true ) : 0 ) ) : 0;
        if ( $image && ! self::image( $image ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        if ( $category ) {
            $item['image_id'] = $image;
        }
        // Compare the edited values to storage, including a hidden old thumbnail.
        $changed = ! $id || ( $category && isset( $args['image_id'] ) && $image !== (int) get_term_meta( $id, 'thumbnail_id', true ) );
        foreach ( $fields as $field => $value ) {
            $stored = 'parent' === $field ? (int) ( $term->parent ?? 0 ) : ( $term->$field ?? null );
            $changed = $changed || $value !== $stored;
        }
        if ( $changed && ! $args['dry_run'] ) {
            $slashed = wp_slash( $fields );
            $result = $id ? wp_update_term( $id, $taxonomy, $slashed ) : Morawp_Directory_Editorial::insert_term( $taxonomy, $slashed );
            if ( is_wp_error( $result ) && 'morawp_ability_conflict' === $result->get_error_code() ) {
                return $result;
            }
            if ( is_wp_error( $result ) || empty( $result['term_id'] ) ) {
                return Morawp_Directory_Ability::indeterminate();
            }
            $saved_id = (int) $result['term_id'];
            if ( $category && isset( $args['image_id'] ) ) {
                if ( $image ) {
                    update_term_meta( $saved_id, 'thumbnail_id', $image );
                } else {
                    delete_term_meta( $saved_id, 'thumbnail_id' );
                }
            }
            $saved = self::term( $saved_id, $taxonomy, 'edit_term' );
            if ( ! $saved || ( $category && (int) get_term_meta( $saved_id, 'thumbnail_id', true ) !== $image ) ) {
                return Morawp_Directory_Ability::indeterminate();
            }
            foreach ( $fields as $field => $value ) {
                if ( 'slug' !== $field && ( 'parent' === $field ? (int) $saved->parent : $saved->$field ) !== $value ) {
                    return Morawp_Directory_Ability::indeterminate();
                }
            }
            $item = self::project( $saved );
        } elseif ( ! $args['dry_run'] ) {
            $item = $before;
        }
        return array( 'dry_run' => $args['dry_run'], 'changed' => $changed, 'item' => $item );
    }
}

return static function () {
    return function_exists( 'wc_get_product' ) ? array(
        'morawp/ecommerce-woocommerce-list-product-categories' => static function ( $args ) { return Morawp_Directory_Woo_Terms::listing( $args, 'product_cat' ); },
        'morawp/ecommerce-woocommerce-get-product-category' => static function ( $args ) { return Morawp_Directory_Woo_Terms::get( $args, 'product_cat' ); },
        'morawp/ecommerce-woocommerce-create-editorial-product-category' => static function ( $args ) { return Morawp_Directory_Woo_Terms::save( $args, 'product_cat' ); },
        'morawp/ecommerce-woocommerce-update-editorial-product-category' => static function ( $args ) { return Morawp_Directory_Woo_Terms::save( $args, 'product_cat' ); },
        'morawp/ecommerce-woocommerce-list-product-tags' => static function ( $args ) { return Morawp_Directory_Woo_Terms::listing( $args, 'product_tag' ); },
        'morawp/ecommerce-woocommerce-get-product-tag' => static function ( $args ) { return Morawp_Directory_Woo_Terms::get( $args, 'product_tag' ); },
        'morawp/ecommerce-woocommerce-create-editorial-product-tag' => static function ( $args ) { return Morawp_Directory_Woo_Terms::save( $args, 'product_tag' ); },
        'morawp/ecommerce-woocommerce-update-editorial-product-tag' => static function ( $args ) { return Morawp_Directory_Woo_Terms::save( $args, 'product_tag' ); },
    ) : array();
};
