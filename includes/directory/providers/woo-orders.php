<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/editorial.php';

final class Morawp_Directory_Woo_Orders {
    const LINE_LIMIT = 100;

    public static function available() {
        return function_exists( 'wc_get_orders' ) && function_exists( 'wc_get_order' )
            && function_exists( 'wc_get_order_statuses' ) && is_callable( array( 'WC_Order_Factory', 'get_order_item' ) );
    }

    public static function budget_error() {
        return Morawp_Directory_Ability::error( 'morawp_woo_read_budget', __( 'WooCommerce could not return a complete result within the read limits.', 'mora-ai' ), 409 );
    }

    public static function dates( $args, $required = false ) {
        $after = isset( $args['date_after'] ) ? Morawp_Directory_Editorial::date( $args['date_after'] ) : null;
        $before = isset( $args['date_before'] ) ? Morawp_Directory_Editorial::date( $args['date_before'] ) : null;
        $bad_range = $after && $before && ( $after > $before || $before > $after->add( new DateInterval( 'PT8784H' ) ) );
        if ( ( isset( $args['date_after'] ) && ! $after ) || ( isset( $args['date_before'] ) && ! $before )
            || ( $required && ( ! $after || ! $before ) ) || $bad_range ) {
            return Morawp_Directory_Ability::invalid();
        }
        return array( $after, $before );
    }

    public static function query( $dates ) {
        list( $after, $before ) = $dates;
        $query = array(
            'type' => 'shop_order', 'status' => array_keys( wc_get_order_statuses() ),
            'return' => 'ids', 'orderby' => 'ID', 'order' => 'ASC', 'paginate' => false,
        );
        // WC's date_created timestamp query uses UTC and second-resolution storage.
        $start = $after ? $after->getTimestamp() + (int) ( '000000' !== $after->format( 'u' ) ) : null;
        $end = $before ? $before->getTimestamp() : null;
        if ( null !== $start && null !== $end ) {
            $query['date_created'] = $start . '...' . $end;
        } elseif ( null !== $start || null !== $end ) {
            $query['date_created'] = null === $start ? '<=' . $end : '>=' . $start;
        }
        return $query;
    }

    public static function in_period( $order, $dates ) {
        $created = $order->get_date_created( 'edit' );
        return ( ! $dates[0] && ! $dates[1] )
            || ( $created && ( ! $dates[0] || $created >= $dates[0] ) && ( ! $dates[1] || $created <= $dates[1] ) );
    }

    public static function order( $id ) {
        $order = wc_get_order( $id );
        return $order instanceof WC_Order && 'shop_order' === $order->get_type() && (int) $order->get_id() === (int) $id ? $order : null;
    }

    public static function line_items( $id ) {
        global $wpdb;
        // Line item storage is shared by both WC order stores. WC's collection
        // getter has no LIMIT. Probe IDs first, then use native item objects.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bound native item storage and read current order membership before hydrating items.
        $ids = $wpdb->get_col( $wpdb->prepare(
            'SELECT order_item_id FROM %i WHERE order_id = %d AND order_item_type = %s ORDER BY order_item_id LIMIT %d',
            $wpdb->prefix . 'woocommerce_order_items', $id, 'line_item', self::LINE_LIMIT + 1
        ) );
        if ( $wpdb->last_error || ! is_array( $ids ) || count( $ids ) > self::LINE_LIMIT ) {
            return self::budget_error();
        }
        $items = array();
        foreach ( $ids as $item_id ) {
            $item = WC_Order_Factory::get_order_item( (int) $item_id );
            if ( ! $item instanceof WC_Order_Item_Product || (int) $item->get_order_id() !== (int) $id ) {
                return self::budget_error();
            }
            $items[ (int) $item_id ] = $item;
        }
        return $items;
    }

    private static function text( $value, $bytes = 300 ) {
        return Morawp_Directory_Ability::plain( wp_check_invalid_utf8( substr( (string) $value, 0, $bytes ), true ) );
    }

    private static function summary( $order, $lines ) {
        $created = $order->get_date_created( 'edit' );
        return array(
            'order_id' => (int) $order->get_id(),
            'number' => self::text( $order->get_order_number() ),
            'status' => self::text( $order->get_status( 'edit' ) ),
            'created_at' => $created ? gmdate( 'Y-m-d\TH:i:s\Z', $created->getTimestamp() ) : null,
            'currency' => self::text( $order->get_currency( 'edit' ), 12 ),
            'total' => (string) $order->get_total( 'edit' ),
            'item_count' => array_sum( array_map( static function ( $item ) { return (int) $item->get_quantity( 'edit' ); }, $lines ) ),
            'customer_id' => (int) $order->get_customer_id( 'edit' ),
            'billing_name' => self::text( $order->get_billing_first_name( 'edit' ) . ' ' . $order->get_billing_last_name( 'edit' ) ),
            'billing_email' => sanitize_email( self::text( $order->get_billing_email( 'edit' ) ) ),
        );
    }

    public static function listing( $args ) {
        if ( ! current_user_can( 'read' ) || ! current_user_can( 'edit_shop_orders' ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $dates = self::dates( $args );
        if ( is_wp_error( $dates ) ) {
            return $dates;
        }
        $query = self::query( $dates );
        if ( isset( $args['status'] ) ) {
            $status = 0 === strpos( $args['status'], 'wc-' ) ? $args['status'] : 'wc-' . $args['status'];
            if ( ! in_array( $status, $query['status'], true ) ) {
                return Morawp_Directory_Ability::invalid();
            }
            $query['status'] = array( $status );
        }
        $problem = null;
        $page = Morawp_Directory_Ability::page( $args, 'woo-order-summaries', static function ( $offset, $limit ) use ( $query, $dates ) {
            if ( $dates[0] && $dates[1] && $dates[0]->getTimestamp() + (int) ( '000000' !== $dates[0]->format( 'u' ) ) > $dates[1]->getTimestamp() ) {
                return array();
            }
            $ids = wc_get_orders( $query + array( 'offset' => $offset, 'limit' => $limit ) );
            return is_array( $ids ) && count( $ids ) <= $limit ? $ids : self::budget_error();
        }, static function ( $id ) use ( $query, $dates, &$problem ) {
            if ( $problem ) {
                return null;
            }
            $order = self::order( $id );
            if ( ! $order || ! current_user_can( 'read_shop_order', (int) $id )
                || ! in_array( 'wc-' . $order->get_status( 'edit' ), $query['status'], true ) || ! self::in_period( $order, $dates ) ) {
                return null;
            }
            $lines = self::line_items( $id );
            if ( is_wp_error( $lines ) ) {
                $problem = $lines;
                return null;
            }
            return self::summary( $order, $lines );
        } );
        return $problem ?? $page;
    }

    public static function get( $args ) {
        if ( ! current_user_can( 'read' ) || ! current_user_can( 'edit_shop_orders' ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $id = $args['order_id'];
        $order = self::order( $id );
        if ( ! $order || ! current_user_can( 'read_shop_order', $id ) ) {
            return Morawp_Directory_Ability::missing();
        }
        $lines = self::line_items( $id );
        if ( is_wp_error( $lines ) ) {
            return $lines;
        }
        $addresses = array();
        foreach ( array( 'billing', 'shipping' ) as $type ) {
            foreach ( array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone' ) as $field ) {
                $getter = 'get_' . $type . '_' . $field;
                $addresses[ $type ][ $field ] = self::text( $order->$getter( 'edit' ) );
            }
        }
        $addresses['billing']['email'] = sanitize_email( self::text( $order->get_billing_email( 'edit' ) ) );
        $item = self::summary( $order, $lines ) + array(
            'shipping_total' => (string) $order->get_shipping_total( 'edit' ),
            'discount_total' => (string) $order->get_discount_total( 'edit' ),
            'tax_total' => (string) $order->get_total_tax( 'edit' ),
        ) + $addresses;
        $item['items'] = array_values( array_map( static function ( $line ) {
            return array(
                'product_id' => (int) $line->get_product_id( 'edit' ), 'variation_id' => (int) $line->get_variation_id( 'edit' ),
                'name' => self::text( $line->get_name( 'edit' ) ), 'quantity' => (int) $line->get_quantity( 'edit' ),
                'subtotal' => (string) $line->get_subtotal( 'edit' ), 'total' => (string) $line->get_total( 'edit' ),
            );
        }, $lines ) );
        return array( 'item' => $item );
    }
}

return static function () {
    return Morawp_Directory_Woo_Orders::available() ? array(
        'morawp/ecommerce-woocommerce-list-order-summaries' => array( Morawp_Directory_Woo_Orders::class, 'listing' ),
        'morawp/ecommerce-woocommerce-get-order-details' => array( Morawp_Directory_Woo_Orders::class, 'get' ),
    ) : array();
};
