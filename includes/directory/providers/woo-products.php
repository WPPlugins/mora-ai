<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Morawp_Directory_Woo_Products {
    const STATUSES = array( 'draft', 'pending', 'private', 'publish' );
    const CHILD_STATUSES = array( 'private', 'publish' );
    const TYPES = array( 'simple', 'variable', 'grouped', 'external' );
    private const FAMILY_VARIATION_LIMIT = 100;

    private static function record( $id, $cap, $parent_id = null ) {
        $post = get_post( $id );
        if ( ! $post || ( null === $parent_id ? 'product' : 'product_variation' ) !== $post->post_type
            || ! current_user_can( $cap, $id ) || ( '' !== $post->post_password && ! current_user_can( 'edit_post', $id ) ) ) {
            return null;
        }
        if ( null === $parent_id ) {
            $product = wc_get_product( $id );
            return $product instanceof WC_Product && (int) $product->get_id() === (int) $id
                && in_array( $product->get_type(), self::TYPES, true )
                && in_array( $product->get_status( 'edit' ), self::STATUSES, true ) ? array( $product, null ) : null;
        }
        if ( $parent_id !== (int) $post->post_parent || ! in_array( $post->post_status, self::CHILD_STATUSES, true ) ) {
            return null;
        }
        $parent = self::record( $parent_id, $cap );
        if ( ! $parent || ! $parent[0]->is_type( 'variable' ) ) {
            return null;
        }
        $variation = self::read_product( $id );
        return $variation instanceof WC_Product_Variation && (int) $variation->get_id() === (int) $id
            && (int) $variation->get_parent_id( 'edit' ) === $parent_id
            && in_array( $variation->get_status( 'edit' ), self::CHILD_STATUSES, true ) ? array( $variation, $parent[0] ) : null;
    }

    private static function term_ids( $ids, $taxonomy ) {
        $visible = array();
        if ( Morawp_Directory_Woo_Terms::taxonomy( $taxonomy ) ) {
            foreach ( array_slice( $ids, 0, 50 ) as $id ) {
                if ( Morawp_Directory_Woo_Terms::term( (int) $id, $taxonomy ) ) {
                    $visible[] = (int) $id;
                }
            }
        }
        sort( $visible, SORT_NUMERIC );
        return $visible;
    }

    private static function project( $product, $parent, $variation, $listing = false ) {
        return self::bound_text( self::product_fields( $product, $parent, $variation ), $listing );
    }

    private static function product_fields( $product, $parent, $variation, $publishing_parent_id = 0 ) {
        $catalogue = $parent ?? $product;
        $images = array_merge( array( (int) $catalogue->get_image_id( 'edit' ) ), $catalogue->get_gallery_image_ids( 'edit' ) );
        if ( $parent && $product->get_image_id( 'edit' ) ) {
            $images = array( (int) $product->get_image_id( 'edit' ) );
        }
        $images = array_values( array_filter( array_slice( array_unique( array_map( 'intval', $images ) ), 0, 20 ), static function ( $id ) use ( $publishing_parent_id ) {
            return $id && Morawp_Directory_Editorial::image( $id, $publishing_parent_id );
        } ) );
        $quantity = $product->get_stock_quantity( 'edit' );
        $type = $variation
            ? array( 'variation_id' => (int) $product->get_id(), 'parent_id' => (int) $parent->get_id() )
            : array( 'product_id' => (int) $product->get_id(), 'type' => $product->get_type(), 'slug' => $product->get_slug( 'edit' ) );
        return $type + array(
            'name' => $catalogue->get_name( 'edit' ),
            'description' => $product->get_description( 'edit' ),
            'short_description' => $catalogue->get_short_description( 'edit' ),
            'sku' => $product->get_sku( 'edit' ),
            'regular_price' => (string) $product->get_regular_price( 'edit' ),
            'sale_price' => (string) $product->get_sale_price( 'edit' ),
            'stock_quantity' => null === $quantity || '' === $quantity ? null : (int) $quantity,
            'stock_status' => $product->get_stock_status( 'edit' ),
            'category_ids' => self::term_ids( $catalogue->get_category_ids( 'edit' ), 'product_cat' ),
            'tag_ids' => self::term_ids( $catalogue->get_tag_ids( 'edit' ), 'product_tag' ),
            'image_ids' => $images,
            'status' => $product->get_status( 'edit' ),
        );
    }

    private static function bound_text( $item, $listing = false ) {
        $item['name'] = Morawp_Directory_Ability::plain( wp_check_invalid_utf8( substr( $item['name'], 0, 1000 ), true ) );
        $item['sku'] = Morawp_Directory_Ability::plain( wp_check_invalid_utf8( substr( $item['sku'], 0, 400 ), true ) );
        $item['description'] = Morawp_Directory_Ability::bounded_html( $item['description'], $listing ? 4500 : 240000 );
        $item['short_description'] = Morawp_Directory_Ability::bounded_html( $item['short_description'], $listing ? 1500 : 48000 );
        return $item;
    }

    private static function search_ids( $ids, $search ) {
        global $wpdb;
        if ( ! $ids || '' === $search ) {
            return $ids;
        }
        $like = '%' . $wpdb->esc_like( $search ) . '%';
        $placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
        $query = 'SELECT p.ID FROM %i AS p WHERE p.ID IN (' . $placeholders . ')'
            . ' AND (p.post_title LIKE %s OR EXISTS (SELECT 1 FROM %i AS sku WHERE sku.post_id = p.ID AND sku.meta_key = %s AND sku.meta_value LIKE %s))';
        $values = array_merge( array( $wpdb->posts ), array_map( 'intval', $ids ), array( $like, $wpdb->postmeta, '_sku', $like ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The only generated SQL is one %d placeholder per bounded ID, then every value is prepared.
        $prepared = $wpdb->prepare( $query, $values );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above using one placeholder per bounded ID. Fresh title/SKU matching over the authorized IDs must include direct metadata edits.
        $matches = $wpdb->get_col( $prepared );
        return $wpdb->last_error || ! is_array( $matches ) ? Morawp_Directory_Ability::conflict() : $matches;
    }

    public static function listing( $args ) {
        $type = get_post_type_object( 'product' );
        $parent_id = $args['parent_id'] ?? null;
        $status = $args['status'] ?? 'publish';
        if ( ! $type || ! current_user_can( 'read' ) || ! current_user_can( $type->cap->edit_posts )
            || ( 'private' === $status && ! current_user_can( $type->cap->read_private_posts ) ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        if ( $parent_id ) {
            $parent = self::record( $parent_id, 'read_post' );
            if ( ! $parent || ! $parent[0]->is_type( 'variable' ) ) {
                return Morawp_Directory_Ability::missing();
            }
        }
        $query = array( 'status' => $status, 'return' => 'ids', 'orderby' => 'ID', 'order' => 'ASC', 'paginate' => false );
        $query += $parent_id ? array( 'type' => 'variation', 'parent' => $parent_id ) : array( 'type' => self::TYPES );
        $search = trim( Morawp_Directory_Ability::plain( $args['search'] ?? '' ) );
        $matched = array();
        return Morawp_Directory_Ability::page( $args, 'woo-products', static function ( $offset, $limit ) use ( $query, $search, $parent_id, $status, &$matched ) {
            $ids = wc_get_products( $query + array( 'offset' => $offset, 'limit' => $limit ) );
            if ( ! is_array( $ids ) || count( $ids ) > $limit ) {
                return Morawp_Directory_Ability::conflict();
            }
            $authorized = array();
            foreach ( $ids as $id ) {
                $record = self::record( (int) $id, 'read_post', $parent_id );
                if ( $record && $record[0]->get_status( 'edit' ) === $status && (bool) $record[1] === (bool) $parent_id ) {
                    $authorized[ $id ] = $record;
                }
            }
            $matches = self::search_ids( array_keys( $authorized ), $search );
            if ( is_wp_error( $matches ) ) {
                return $matches;
            }
            $matched = array_intersect_key( $authorized, array_fill_keys( $matches, true ) );
            return $ids;
        }, static function ( $id ) use ( $parent_id, &$matched ) {
            return isset( $matched[ $id ] ) ? self::project( $matched[ $id ][0], $matched[ $id ][1], (bool) $parent_id, true ) : null;
        } );
    }

    public static function get( $args ) {
        $type = get_post_type_object( 'product' );
        if ( ! $type || ! current_user_can( 'read' ) || ! current_user_can( $type->cap->edit_posts ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $variation = isset( $args['variation_id'] );
        $record = self::record( $variation ? $args['variation_id'] : $args['product_id'], 'read_post', $args['parent_id'] ?? null );
        return $record ? array( 'item' => self::project( $record[0], $record[1], $variation ) ) : Morawp_Directory_Ability::missing();
    }

    private static function price( $price ) {
        if ( null === $price || '' === $price ) {
            return '';
        }
        $precision = (int) wc_get_price_decimals();
        if ( $precision < 0 || $precision > 24 || ! preg_match( '/\A(0|[1-9][0-9]{0,11})(?:\.([0-9]{1,6}))?\z/', $price, $parts ) ) {
            return null;
        }
        $fraction = rtrim( $parts[2] ?? '', '0' );
        if ( strlen( $fraction ) > $precision ) {
            return null;
        }
        return $parts[1] . ( $precision ? '.' . str_pad( $fraction, $precision, '0' ) : '' );
    }

    private static function compare_price( $a, $b ) {
        return strcmp( str_pad( $a, 40, '0', STR_PAD_LEFT ), str_pad( $b, 40, '0', STR_PAD_LEFT ) );
    }

    private static function apply_catalogue( $product, $args ) {
        if ( isset( $args['name'] ) ) {
            $name = Morawp_Directory_Ability::plain( $args['name'] );
            if ( '' === $name ) {
                return Morawp_Directory_Ability::invalid();
            }
            $product->set_name( $name );
        }
        if ( isset( $args['short_description'] ) ) {
            $description = Morawp_Directory_Woo_Terms::description( $args['short_description'] );
            if ( is_wp_error( $description ) || strlen( $description ) > 48000 ) {
                return Morawp_Directory_Ability::invalid();
            }
            $product->set_short_description( $description );
        }
        if ( isset( $args['category_ids'] ) ) {
            $ids = $args['category_ids'];
            if ( ! $ids ) {
                // WC assigns the site's default category when no others exist.
                $default = Morawp_Directory_Woo_Terms::default_term( 'product_cat' );
                $ids = $default ? array( $default ) : array();
            }
            if ( ! self::may_assign( $ids, 'product_cat' ) ) {
                return Morawp_Directory_Ability::forbidden();
            }
            $product->set_category_ids( $ids );
        }
        if ( isset( $args['tag_ids'] ) ) {
            if ( ! self::may_assign( $args['tag_ids'], 'product_tag' ) ) {
                return Morawp_Directory_Ability::forbidden();
            }
            $product->set_tag_ids( $args['tag_ids'] );
        }
        return true;
    }

    private static function may_assign( $ids, $taxonomy ) {
        $object = Morawp_Directory_Woo_Terms::taxonomy( $taxonomy );
        if ( ! $object || ! current_user_can( $object->cap->assign_terms ) ) {
            return false;
        }
        foreach ( $ids as $id ) {
            if ( ! Morawp_Directory_Woo_Terms::term( $id, $taxonomy ) ) {
                return false;
            }
        }
        return true;
    }

    private static function apply_prices( $product, $args ) {
        $regular = self::price( $args['regular_price'] ?? $product->get_regular_price( 'edit' ) );
        $sale = self::price( array_key_exists( 'sale_price', $args ) ? $args['sale_price'] : $product->get_sale_price( 'edit' ) );
        if ( null === $regular || null === $sale || ( '' !== $sale && ( '' === $regular || self::compare_price( $sale, $regular ) >= 0 ) ) ) {
            return Morawp_Directory_Ability::invalid();
        }
        if ( isset( $args['regular_price'] ) ) {
            $product->set_regular_price( $regular );
        }
        if ( array_key_exists( 'sale_price', $args ) ) {
            $product->set_sale_price( $sale );
        }
        // Keep the native active price in sync while preserving sale dates.
        $product->set_price( $product->is_on_sale( 'edit' ) ? $sale : $regular );
        return true;
    }

    private static function apply_fields( $product, $parent, $args, $type ) {
        $creating = ! $product->get_id();
        $status = $args['status'] ?? ( $creating ? ( $parent ? 'private' : 'draft' ) : $product->get_status( 'edit' ) );
        if ( ( $creating || $status !== $product->get_status( 'edit' ) ) && in_array( $status, array( 'publish', 'private' ), true )
            && ! current_user_can( $type->cap->publish_posts ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        if ( ! $creating && $status !== $product->get_status( 'edit' ) && Morawp_Directory_Editorial::site_post( (int) $product->get_id() ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        $product->set_status( $status );

        if ( ! $parent ) {
            if ( $creating && ! isset( $args['category_ids'] ) ) {
                $args['category_ids'] = array();
            }
            $result = self::apply_catalogue( $product, $args );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
        }
        if ( isset( $args['description'] ) ) {
            $description = Morawp_Directory_Woo_Terms::description( $args['description'] );
            if ( is_wp_error( $description ) || strlen( $description ) > 240000 ) {
                return Morawp_Directory_Ability::invalid();
            }
            $product->set_description( $description );
        }
        if ( isset( $args['sku'] ) ) {
            $sku = Morawp_Directory_Ability::plain( $args['sku'] );
            if ( '' !== $sku && ! wc_product_has_unique_sku( $product->get_id(), $sku ) ) {
                return Morawp_Directory_Ability::conflict();
            }
            $product->set_sku( $sku );
        }
        if ( ( $creating || $parent ) && ( isset( $args['regular_price'] ) || array_key_exists( 'sale_price', $args ) ) ) {
            $result = self::apply_prices( $product, $args );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
        }
        $images = $parent
            ? ( isset( $args['image_id'] ) ? array_filter( array( $args['image_id'] ) ) : null )
            : ( $args['image_ids'] ?? null );
        if ( null !== $images ) {
            $product->set_image_id( $images[0] ?? 0 );
            if ( ! $parent ) {
                $product->set_gallery_image_ids( array_slice( $images, 1 ) );
            }
        }
        if ( array_key_exists( 'stock_quantity', $args ) ) {
            $product->set_manage_stock( null !== $args['stock_quantity'] );
            $product->set_stock_quantity( $args['stock_quantity'] ?? '' );
        }
        if ( isset( $args['stock_status'] ) ) {
            $product->set_stock_status( $args['stock_status'] );
        }
        $product->validate_props();
        if ( isset( $args['stock_status'] ) && $product->get_stock_status( 'edit' ) !== $args['stock_status'] ) {
            return Morawp_Directory_Ability::invalid();
        }
        return true;
    }

    private static function image_ids( $product ) {
        return array_filter( array_merge( array( $product->get_image_id( 'edit' ) ), $product->get_gallery_image_ids( 'edit' ) ) );
    }

    private static function check_saved_state( $args, $variation, $id, $fresh = false ) {
        $family_id = $variation ? $args['parent_id'] : $id;
        if ( ! $family_id ) {
            return 0;
        }

        if ( $fresh ) {
            self::clear_product_caches( $family_id );
            if ( $variation && $id ) {
                self::clear_product_caches( $id );
            }
        }
        // Check native post scope before inspecting saved content or hydrating WooCommerce objects.
        $family = get_post( $family_id );
        if ( ! $family || 'product' !== $family->post_type || ! in_array( $family->post_status, self::STATUSES, true )
            || ! current_user_can( 'edit_post', $family_id ) ) {
            return Morawp_Directory_Ability::missing();
        }
        $target = $family;
        if ( $variation ) {
            $target = $id ? get_post( $id ) : null;
        }
        if ( $variation && $id && ( ! $target || 'product_variation' !== $target->post_type || (int) $target->post_parent !== $family_id
            || ! in_array( $target->post_status, self::CHILD_STATUSES, true ) || ! current_user_can( 'edit_post', $id ) ) ) {
            return Morawp_Directory_Ability::missing();
        }

        $status = $args['status'] ?? ( $target->post_status ?? 'private' );
        $exposing = $target && $status !== $target->post_status && in_array( $status, array( 'publish', 'private' ), true );
        $publishing = ! $variation && $exposing && 'publish' === $status;
        $publishing_parent_id = $publishing && '' === $family->post_password ? $family_id : 0;
        $check_all = 'publish' === $family->post_status || $publishing;

        if ( ! $exposing && ! $check_all ) {
            return 0;
        }
        if ( $variation && ! $check_all ) {
            return self::saved_variation_allowed( $id, 0, $fresh ) ? 0 : Morawp_Directory_Editorial::exposure_conflict();
        }
        $meta = Morawp_Directory_Editorial::fresh_post_meta( $family_id );
        if ( null === $meta || ! Morawp_Directory_Ability::stored_inert_text_allowed( $family->post_content )
            || ! Morawp_Directory_Ability::stored_inert_text_allowed( $family->post_excerpt )
            || ! self::saved_images_allowed( maybe_unserialize( $meta['_product_image_gallery'][0] ?? '' ),
                (int) ( $meta['_thumbnail_id'][0] ?? 0 ), $publishing_parent_id, $fresh ) ) {
            return Morawp_Directory_Editorial::exposure_conflict();
        }
        $variations = self::check_variations( $family_id, $publishing_parent_id, $check_all, $args['dry_run'], $fresh );
        return is_wp_error( $variations ) ? $variations : $publishing_parent_id;
    }

    private static function check_variations( $parent_id, $publishing_parent_id, $all_statuses, $dry_run, $fresh ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the stored family under its lock, without storefront or query filters.
        $ids = $wpdb->get_col( $wpdb->prepare(
            'SELECT ID FROM %i WHERE post_parent = %d AND post_type = %s AND (%d = 1 OR post_status = %s) LIMIT %d',
            $wpdb->posts, $parent_id, 'product_variation', (int) $all_statuses, 'publish', self::FAMILY_VARIATION_LIMIT + 1
        ) );
        if ( $wpdb->last_error || ! is_array( $ids ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        if ( count( $ids ) > self::FAMILY_VARIATION_LIMIT ) {
            return Morawp_Directory_Ability::error(
                'morawp_ability_conflict',
                /* translators: %d: Maximum number of variations that can be checked. */
                sprintf( __( 'This product family is too large to validate. Review it in WooCommerce. The limit is %d variations.', 'mora-ai' ), self::FAMILY_VARIATION_LIMIT ),
                409
            );
        }
        if ( ! $ids ) {
            return true;
        }
        if ( ! $dry_run ) {
            foreach ( $ids as $id ) {
                wp_cache_delete( (int) $id, 'post_meta' );
            }
        }
        $meta = update_meta_cache( 'post', $ids );
        if ( $wpdb->last_error || ! is_array( $meta ) || array_diff_key( array_flip( $ids ), $meta ) ) {
            // Core can populate the cache with empty metadata if the query fails.
            foreach ( $ids as $id ) {
                wp_cache_delete( (int) $id, 'post_meta' );
            }
            return Morawp_Directory_Editorial::exposure_conflict();
        }
        foreach ( $ids as $id ) {
            if ( ! self::saved_variation_allowed( (int) $id, $publishing_parent_id, $fresh ) ) {
                return Morawp_Directory_Editorial::exposure_conflict();
            }
        }
        return true;
    }

    private static function saved_variation_allowed( $id, $publishing_parent_id, $fresh ) {
        $description = get_post_meta( $id, '_variation_description', true );
        return is_string( $description ) && Morawp_Directory_Ability::stored_inert_text_allowed( $description )
            && self::saved_images_allowed( get_post_meta( $id, '_product_image_gallery', true ),
                Morawp_Directory_Editorial::raw_thumbnail_id( $id ), $publishing_parent_id, $fresh );
    }

    private static function saved_images_allowed( $gallery, $thumbnail, $publishing_parent_id, $fresh ) {
        if ( ! is_string( $gallery ) ) {
            return false;
        }
        $images = array_merge( array( $thumbnail ), wp_parse_id_list( explode( ',', $gallery ) ) );
        return self::images_allowed( $images, $publishing_parent_id, $fresh );
    }

    private static function read_product( $id ) {
        // Some WooCommerce versions repair stale variation titles as a side effect of reading.
        $keep_title = static function ( $title, $variation ) use ( $id ) {
            return (int) $id === $variation->get_id() ? get_post_field( 'post_title', $id, 'raw' ) : $title;
        };
        add_filter( 'woocommerce_product_variation_title', $keep_title, PHP_INT_MAX, 2 );
        try {
            return wc_get_product( $id );
        } finally {
            remove_filter( 'woocommerce_product_variation_title', $keep_title, PHP_INT_MAX );
        }
    }

    private static function images_allowed( $ids, $publishing_parent_id, $fresh = false ) {
        foreach ( array_unique( array_filter( $ids ) ) as $id ) {
            if ( ! Morawp_Directory_Editorial::image( (int) $id, $publishing_parent_id, $fresh ) ) {
                return false;
            }
        }
        return true;
    }

    private static function wildcard( $parent ) {
        global $wpdb;
        // Include trashed and otherwise hidden children when testing sole ownership.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check all statuses under the variation creation lock using fresh native rows.
        $existing = $wpdb->get_var( $wpdb->prepare(
            'SELECT ID FROM %i WHERE post_parent = %d AND post_type = %s LIMIT 1',
            $wpdb->posts, $parent->get_id(), 'product_variation'
        ) );
        $axes = array();
        $attributes = $parent->get_attributes( 'edit' );
        if ( $wpdb->last_error || null !== $existing || count( $attributes ) > 100 ) {
            return array();
        }
        foreach ( $attributes as $attribute ) {
            if ( $attribute instanceof WC_Product_Attribute && $attribute->get_variation() && $attribute->get_options() ) {
                $axes[ sanitize_title( $attribute->get_name() ) ] = '';
            }
        }
        return $axes;
    }

    public static function create_variation( $args ) {
        return self::save( $args, true );
    }

    public static function save( $args, $variation = false ) {
        global $wpdb;
        $type = get_post_type_object( 'product' );
        $id = $args['variation_id'] ?? $args['product_id'] ?? 0;
        if ( ! $type || ! current_user_can( 'read' ) || ! current_user_can( $type->cap->edit_posts ) || ( ! $id && ! current_user_can( $type->cap->create_posts ) ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $family_id = $variation ? $args['parent_id'] : $id;
        if ( ! $family_id ) {
            return $args['dry_run'] ? self::preview_product( $args, $variation, $id, $type ) : self::save_product( $args, $variation, $id, $type );
        }
        // A parent save and a variation save must validate against the same serialized product family.
        $lock = 'morawp-woo-' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->posts . ':' . $family_id ), 0, 48 );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Acquire a live connection-scoped database lock.
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 1)', $lock ) ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        try {
            if ( $args['dry_run'] ) {
                return self::preview_product( $args, $variation, $id, $type );
            }
            self::clear_product_caches( $family_id );
            if ( $variation && $id && $id !== $family_id ) {
                self::clear_product_caches( $id );
            }
            return self::save_product( $args, $variation, $id, $type );
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the live lock owned by this database connection.
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }

    private static function preview_product( $args, $variation, $id, $type ) {
        global $wp_object_cache;
        $shared_cache = $wp_object_cache;
        $using_ext_cache = (bool) wp_using_ext_object_cache();
        // Route transient reads and writes through the local cache even on sites using database transients.
        $wp_object_cache = new Morawp_Directory_Woo_Preview_Cache( $shared_cache );
        wp_using_ext_object_cache( true );
        try {
            return self::save_product( $args, $variation, $id, $type );
        } finally {
            wp_using_ext_object_cache( $using_ext_cache );
            $wp_object_cache = $shared_cache;
        }
    }

    private static function clear_product_caches( $id ) {
        wp_cache_delete( $id, 'posts' );
        wp_cache_delete( $id, 'post_meta' );
        WC_Cache_Helper::invalidate_cache_group( 'product_' . $id );
        $product_cache = \Automattic\WooCommerce\Internal\Caches\ProductCache::class;
        if ( class_exists( $product_cache ) ) {
            wc_get_container()->get( $product_cache )->remove( $id );
        }
    }

    private static function product_snapshot( $product ) {
        // Freeze the loaded values before native callbacks run, including typed date and attribute objects.
        $data = $product->get_data();
        unset( $data['date_modified'], $data['meta_data'] );
        return array_map( 'serialize', array( 'type' => $product->get_type() ) + $data );
    }

    private static function untouched_fields_match( $before, $fresh, $product, $args ) {
        $requested = $args;
        if ( isset( $args['image_id'] ) || isset( $args['image_ids'] ) ) {
            $requested['image_id'] = $requested['gallery_image_ids'] = true;
        }
        if ( array_key_exists( 'stock_quantity', $args ) ) {
            $requested['manage_stock'] = true;
        }

        // WooCommerce can persist unchanged properties alongside the requested changes.
        $changed = array_intersect_key( $product->get_changes(), $requested );
        return array_diff_key( $before, $changed ) === array_diff_key( self::product_snapshot( $fresh ), $changed );
    }

    private static function save_product( $args, $variation, $id, $type ) {
        $publishing_parent_id = self::check_saved_state( $args, $variation, $id );
        if ( is_wp_error( $publishing_parent_id ) ) {
            return $publishing_parent_id;
        }
        $parent = null;
        $before = null;
        if ( $id ) {
            $record = self::record( $id, 'edit_post', $args['parent_id'] ?? null );
            if ( ! $record || $variation !== (bool) $record[1] || ( ! $record[1] && ! in_array( $record[0]->get_type(), array( 'simple', 'variable' ), true ) ) ) {
                return Morawp_Directory_Ability::missing();
            }
            $product = clone $record[0];
            if ( ! $args['dry_run'] ) {
                $before = self::product_snapshot( $record[0] );
            }
            $parent = $record[1];
        } elseif ( $variation ) {
            $record = self::record( $args['parent_id'], 'edit_post' );
            if ( ! $record || ! $record[0]->is_type( 'variable' ) ) {
                return Morawp_Directory_Ability::missing();
            }
            $parent = $record[0];
            $axes = self::wildcard( $parent );
            if ( ! $axes ) {
                return Morawp_Directory_Ability::conflict();
            }
            $product = new WC_Product_Variation();
            $product->set_parent_id( $parent->get_id() );
            $product->set_attributes( $axes );
        } else {
            $product = new WC_Product_Simple();
        }

        try {
            $result = self::apply_fields( $product, $parent, $args, $type );
        } catch ( WC_Data_Exception $error ) {
            return Morawp_Directory_Ability::invalid();
        }
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        $changed = ! $id || (bool) $product->get_changes();
        $new_images = isset( $args['image_id'] ) || isset( $args['image_ids'] ) ? self::image_ids( $product ) : array();
        if ( ! self::images_allowed( $new_images, $publishing_parent_id ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $preview = self::product_fields( $product, $parent, $variation, $publishing_parent_id );
        if ( $args['dry_run'] && $changed && ! $variation ) {
            $preview['slug'] = Morawp_Directory_Editorial::preview_post_slug( $preview['slug'], $preview['name'], $id, array(
                'status' => $preview['status'], 'post_type' => 'product', 'parent' => 0,
            ) );
        }
        if ( $args['dry_run'] || ! $changed ) {
            return array( 'dry_run' => $args['dry_run'], 'changed' => $changed, 'item' => self::bound_text( $preview ) );
        }
        try {
            $saved_id = Morawp_Directory_Ability::without_trashed_slug_reclamation( static function () use ( $args, $variation, $id, $before, $product, $new_images ) {
                $final_args = array( 'status' => $product->get_status( 'edit' ) ) + $args;
                $publishing_parent_id = self::check_saved_state( $final_args, $variation, $id, true );
                if ( is_wp_error( $publishing_parent_id ) || ! self::images_allowed( $new_images, $publishing_parent_id, true ) ) {
                    return Morawp_Directory_Editorial::exposure_conflict();
                }
                if ( $before ) {
                    $current = self::record( $id, 'edit_post', $args['parent_id'] ?? null );
                    if ( ! $current || ! self::untouched_fields_match( $before, $current[0], $product, $args ) ) {
                        return Morawp_Directory_Ability::conflict();
                    }
                }
                return $product->save();
            } );
            if ( is_wp_error( $saved_id ) ) {
                return $saved_id;
            }
            $fresh = $saved_id ? self::record( $saved_id, 'edit_post', $args['parent_id'] ?? null ) : null;
            if ( ! $fresh || ( isset( $axes ) && ( ( array_diff_assoc( $fresh[0]->get_attributes( 'edit' ), $axes ) || array_diff_assoc( $axes, $fresh[0]->get_attributes( 'edit' ) ) ) || ! self::sole_child( $parent->get_id(), $saved_id ) ) ) ) {
                return Morawp_Directory_Ability::indeterminate();
            }
            $actual = self::product_fields( $fresh[0], $fresh[1], $variation );
        } catch ( Throwable $error ) {
            return Morawp_Directory_Ability::indeterminate();
        }
        $preview[ $variation ? 'variation_id' : 'product_id' ] = (int) $saved_id;
        if ( array_diff_key( $preview, array( 'slug' => true ) ) !== array_diff_key( $actual, array( 'slug' => true ) ) ) {
            return Morawp_Directory_Ability::indeterminate();
        }
        return array( 'dry_run' => false, 'changed' => true, 'item' => self::bound_text( $actual ) );
    }

    private static function sole_child( $parent_id, $saved_id ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify the exact children on disk immediately after the native save.
        $ids = $wpdb->get_col( $wpdb->prepare(
            'SELECT ID FROM %i WHERE post_parent = %d AND post_type = %s LIMIT 2',
            $wpdb->posts, $parent_id, 'product_variation'
        ) );
        return ! $wpdb->last_error && array( (int) $saved_id ) === array_map( 'intval', $ids );
    }
}

/**
 * Isolate preview transients and the caches used to hydrate products and related objects.
 * Authentication, options and unrelated groups still use the site's cache.
 */
final class Morawp_Directory_Woo_Preview_Cache {
    private $shared;
    private $local = array();

    public function __construct( $shared ) {
        $this->shared = $shared;
    }

    private static function isolated( $group ) {
        return in_array( $group, array( 'posts', 'post_meta', 'post-queries', 'terms', 'term_meta', 'term-queries', 'products', 'product_objects', 'transient' ), true )
            || str_starts_with( $group, 'product_' ) || str_ends_with( $group, '_relationships' );
    }

    public function get( $key, $group = '', $force = false, &$found = null ) {
        if ( ! self::isolated( $group ) ) {
            return $this->shared->get( $key, $group, $force, $found );
        }
        $entries = $this->local[ get_current_blog_id() ][ $group ] ?? array();
        $found = array_key_exists( $key, $entries );
        $cached = $found ? $entries[ $key ] : false;
        return is_object( $cached ) ? clone $cached : $cached;
    }

    public function get_multiple( $keys, $group = '', $force = false ) {
        if ( ! self::isolated( $group ) && method_exists( $this->shared, 'get_multiple' ) ) {
            return $this->shared->get_multiple( $keys, $group, $force );
        }
        $entries = array();
        foreach ( $keys as $key ) {
            $entries[ $key ] = $this->get( $key, $group, $force );
        }
        return $entries;
    }

    public function set( $key, $value, $group = '', $expire = 0 ) {
        if ( ! self::isolated( $group ) ) {
            return $this->shared->set( $key, $value, $group, $expire );
        }
        $this->local[ get_current_blog_id() ][ $group ][ $key ] = is_object( $value ) ? clone $value : $value;
        return true;
    }

    public function add( $key, $value, $group = '', $expire = 0 ) {
        if ( ! self::isolated( $group ) ) {
            return $this->shared->add( $key, $value, $group, $expire );
        }
        $this->get( $key, $group, false, $found );
        return ! wp_suspend_cache_addition() && ! $found && $this->set( $key, $value, $group, $expire );
    }

    public function delete( $key, $group = '' ) {
        if ( ! self::isolated( $group ) ) {
            return $this->shared->delete( $key, $group );
        }
        $this->get( $key, $group, false, $found );
        unset( $this->local[ get_current_blog_id() ][ $group ][ $key ] );
        return $found;
    }

    public function __call( $method, $args ) {
        if ( 'replace' === $method && self::isolated( $args[2] ?? '' ) ) {
            $this->get( $args[0], $args[2], false, $found );
            return $found && $this->set( ...$args );
        }
        if ( in_array( $method, array( 'add_multiple', 'set_multiple', 'delete_multiple' ), true )
            && self::isolated( $args[1] ?? '' ) ) {
            return $this->change_multiple( $method, $args );
        }
        return $this->shared->$method( ...$args );
    }

    private function change_multiple( $method, $args ) {
        $group = $args[1];
        $results = array();
        foreach ( $args[0] as $key => $value ) {
            if ( 'delete_multiple' === $method ) {
                $results[ $value ] = $this->delete( $value, $group );
            } else {
                $write = 'add_multiple' === $method ? 'add' : 'set';
                $results[ $key ] = $this->$write( $key, $value, $group, $args[2] ?? 0 );
            }
        }
        return $results;
    }
}

return static function () {
    return function_exists( 'wc_get_products' ) && function_exists( 'wc_get_product' ) && function_exists( 'wc_product_has_unique_sku' )
        && class_exists( 'WC_Product_Simple' ) && class_exists( 'WC_Product_Variation' ) ? array(
        'morawp/ecommerce-woocommerce-list-editorial-products' => array( Morawp_Directory_Woo_Products::class, 'listing' ),
        'morawp/ecommerce-woocommerce-get-editorial-product' => array( Morawp_Directory_Woo_Products::class, 'get' ),
        'morawp/ecommerce-woocommerce-create-editorial-product' => array( Morawp_Directory_Woo_Products::class, 'save' ),
        'morawp/ecommerce-woocommerce-update-editorial-product' => array( Morawp_Directory_Woo_Products::class, 'save' ),
        'morawp/ecommerce-woocommerce-list-editorial-variations' => array( Morawp_Directory_Woo_Products::class, 'listing' ),
        'morawp/ecommerce-woocommerce-get-editorial-variation' => array( Morawp_Directory_Woo_Products::class, 'get' ),
        'morawp/ecommerce-woocommerce-create-editorial-variation' => array( Morawp_Directory_Woo_Products::class, 'create_variation' ),
        'morawp/ecommerce-woocommerce-update-editorial-variation' => static function ( $args ) { return Morawp_Directory_Woo_Products::save( $args, true ); },
    ) : array();
};
