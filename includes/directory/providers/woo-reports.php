<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Morawp_Directory_Woo_Reports {
    const REFUNDS_PER_ORDER = 25;
    const MAX_REFUNDS = 1000;
    const MAX_LINES = 12000;
    const MAX_GROUPS = 1000;
    const MONEY_SCALE = 1000000;

    public static function run( $args, $report ) {
        if ( ! current_user_can( 'read' ) || ! current_user_can( 'view_woocommerce_reports' ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $dates = Morawp_Directory_Woo_Orders::dates( $args, true );
        if ( is_wp_error( $dates ) ) {
            return $dates;
        }
        $max = $args['max_orders'];
        $query = Morawp_Directory_Woo_Orders::query( $dates );
        $start = $dates[0]->getTimestamp() + (int) ( '000000' !== $dates[0]->format( 'u' ) );
        $ids = $start > $dates[1]->getTimestamp() ? array() : wc_get_orders( $query + array( 'limit' => $max + 1 ) );
        if ( ! is_array( $ids ) || count( $ids ) > $max || count( array_unique( $ids ) ) !== count( $ids ) ) {
            return Morawp_Directory_Woo_Orders::budget_error();
        }

        $result = array(
            'date_after' => self::utc( $dates[0] ),
            'date_before' => self::utc( $dates[1] ),
        );
        $statuses = array();
        foreach ( $query['status'] as $status ) {
            $statuses[ substr( $status, 3 ) ] = 0;
        }
        if ( count( $statuses ) > self::MAX_GROUPS ) {
            return Morawp_Directory_Woo_Orders::budget_error();
        }
        $paid = wc_get_is_paid_statuses();
        $sales = array();
        $sellers = array();
        $refunds_left = self::MAX_REFUNDS;
        $lines_left = self::MAX_LINES;
        try {
            foreach ( $ids as $id ) {
                $order = Morawp_Directory_Woo_Orders::order( $id );
                if ( ! $order || ! Morawp_Directory_Woo_Orders::in_period( $order, $dates ) ) {
                    return Morawp_Directory_Woo_Orders::budget_error();
                }
                $status = $order->get_status( 'edit' );
                if ( ! isset( $statuses[ $status ] ) ) {
                    return Morawp_Directory_Woo_Orders::budget_error();
                }
                ++$statuses[ $status ];
                if ( 'counts' === $report || ( 'refunded' !== $status && ! in_array( $status, $paid, true ) ) ) {
                    continue;
                }
                $currency = $order->get_currency( 'edit' );
                if ( ! preg_match( '/\A[A-Z][A-Z0-9]{1,11}\z/', $currency ) ) {
                    return Morawp_Directory_Woo_Orders::budget_error();
                }
                $refunds = self::refunds( $id, $currency, $refunds_left );
                if ( is_wp_error( $refunds ) ) {
                    return $refunds;
                }
                if ( 'sales' === $report ) {
                    self::collect_sales( $sales, $currency, $order, $refunds );
                } else {
                    $collected = self::collect_sellers( $sellers, $currency, $id, $refunds, $lines_left );
                    if ( is_wp_error( $collected ) ) {
                        return $collected;
                    }
                }
                if ( count( $sales ) > self::MAX_GROUPS || count( $sellers ) > self::MAX_GROUPS ) {
                    return Morawp_Directory_Woo_Orders::budget_error();
                }
            }
            if ( 'sales' === $report ) {
                ksort( $sales );
                foreach ( $sales as &$total ) {
                    $total['net_total'] = self::format( self::sum( $total['sales_total'], -$total['refund_total'] ) );
                    $total['sales_total'] = self::format( $total['sales_total'] );
                    $total['refund_total'] = self::format( $total['refund_total'] );
                }
                unset( $total );
                return $result + array( 'currency_totals' => array_values( $sales ) );
            }
        } catch ( OverflowException $error ) {
            return Morawp_Directory_Woo_Orders::budget_error();
        }
        if ( 'counts' === $report ) {
            $counts = array();
            foreach ( $statuses as $status => $count ) {
                $counts[] = array( 'status' => (string) $status, 'count' => $count );
            }
            return $result + array( 'counts' => $counts );
        }
        usort( $sellers, static function ( $a, $b ) {
            return ( $b['quantity'] <=> $a['quantity'] ) ?: ( $a['product_id'] <=> $b['product_id'] )
                ?: ( $a['variation_id'] <=> $b['variation_id'] ) ?: strcmp( $a['currency'], $b['currency'] );
        } );
        $sellers = array_slice( $sellers, 0, $args['limit'] );
        foreach ( $sellers as &$seller ) {
            $seller['net_sales'] = self::format( $seller['net_sales'] );
        }
        unset( $seller );
        return $result + array( 'sellers' => $sellers );
    }

    private static function utc( $date ) {
        $date = $date->setTimezone( new DateTimeZone( 'UTC' ) );
        $fraction = rtrim( $date->format( 'u' ), '0' );
        return $date->format( 'Y-m-d\TH:i:s' ) . ( '' !== $fraction ? '.' . $fraction : '' ) . 'Z';
    }

    private static function refunds( $id, $currency, &$left ) {
        $limit = min( self::REFUNDS_PER_ORDER, $left );
        $ids = wc_get_orders( array(
            'type' => 'shop_order_refund', 'parent' => $id, 'return' => 'ids', 'limit' => $limit + 1,
        ) );
        if ( ! is_array( $ids ) || count( $ids ) > $limit || count( array_unique( $ids ) ) !== count( $ids ) ) {
            return Morawp_Directory_Woo_Orders::budget_error();
        }
        $left -= count( $ids );
        $refunds = array();
        foreach ( $ids as $refund_id ) {
            $refund = wc_get_order( $refund_id );
            if ( ! $refund instanceof WC_Order_Refund || (int) $refund->get_parent_id( 'edit' ) !== (int) $id
                || $refund->get_currency( 'edit' ) !== $currency ) {
                return Morawp_Directory_Woo_Orders::budget_error();
            }
            $refunds[] = $refund;
        }
        return $refunds;
    }

    private static function collect_sales( &$sales, $currency, $order, $refunds ) {
        if ( ! isset( $sales[ $currency ] ) ) {
            $sales[ $currency ] = array( 'currency' => $currency, 'order_count' => 0, 'sales_total' => 0, 'refund_total' => 0 );
        }
        $total = &$sales[ $currency ];
        ++$total['order_count'];
        $total['sales_total'] = self::sum( $total['sales_total'], self::money( $order->get_total( 'edit' ) ) );
        foreach ( $refunds as $refund ) {
            $total['refund_total'] = self::sum( $total['refund_total'], abs( self::money( $refund->get_amount( 'edit' ) ) ) );
        }
    }

    private static function collect_sellers( &$sellers, $currency, $id, $refunds, &$left ) {
        $items = Morawp_Directory_Woo_Orders::line_items( $id );
        if ( is_wp_error( $items ) || count( $items ) > $left ) {
            return Morawp_Directory_Woo_Orders::budget_error();
        }
        $left -= count( $items );
        $keys = array();
        foreach ( $items as $item_id => $line ) {
            $product = (int) $line->get_product_id( 'edit' );
            $variation = (int) $line->get_variation_id( 'edit' );
            if ( ! $product ) {
                continue;
            }
            $key = $currency . ':' . $product . ':' . $variation;
            $keys[ $item_id ] = $key;
            if ( ! isset( $sellers[ $key ] ) ) {
                $sellers[ $key ] = array(
                    'product_id' => $product, 'variation_id' => $variation, 'quantity' => 0, 'currency' => $currency, 'net_sales' => 0,
                );
            }
            self::add_line( $sellers[ $key ], $line );
        }
        foreach ( $refunds as $refund ) {
            $lines = Morawp_Directory_Woo_Orders::line_items( $refund->get_id() );
            if ( is_wp_error( $lines ) || count( $lines ) > $left ) {
                return Morawp_Directory_Woo_Orders::budget_error();
            }
            $left -= count( $lines );
            foreach ( $lines as $line ) {
                // This single native reference identifies the original order line.
                $original = (int) $line->get_meta( '_refunded_item_id', true, 'edit' );
                if ( ! isset( $items[ $original ] ) ) {
                    return Morawp_Directory_Woo_Orders::budget_error();
                }
                if ( isset( $keys[ $original ] ) ) {
                    self::add_line( $sellers[ $keys[ $original ] ], $line );
                }
            }
        }
        return true;
    }

    private static function add_line( &$seller, $line ) {
        $seller['quantity'] = self::sum( $seller['quantity'], (int) $line->get_quantity( 'edit' ) );
        $seller['net_sales'] = self::sum( $seller['net_sales'], self::money( $line->get_total( 'edit' ) ) );
    }

    private static function money( $value ) {
        if ( ! preg_match( '/\A(-?)([0-9]{1,12})(?:\.([0-9]+))?\z/', (string) $value, $parts ) ) {
            throw new OverflowException();
        }
        $fraction = rtrim( $parts[3] ?? '', '0' );
        if ( strlen( $fraction ) > 6 || PHP_INT_SIZE < 8 ) {
            throw new OverflowException();
        }
        $units = (int) $parts[2] * self::MONEY_SCALE + (int) str_pad( $fraction, 6, '0' );
        return '-' === $parts[1] ? -$units : $units;
    }

    private static function sum( $a, $b ) {
        $result = $a + $b;
        if ( ! is_int( $result ) || PHP_INT_MIN === $result ) {
            throw new OverflowException();
        }
        return $result;
    }

    private static function format( $units ) {
        $magnitude = abs( $units );
        $fraction = rtrim( str_pad( (string) ( $magnitude % self::MONEY_SCALE ), 6, '0', STR_PAD_LEFT ), '0' );
        return ( $units < 0 ? '-' : '' ) . intdiv( $magnitude, self::MONEY_SCALE ) . '.' . str_pad( $fraction, 2, '0' );
    }
}

return static function () {
    return Morawp_Directory_Woo_Orders::available() && function_exists( 'wc_get_is_paid_statuses' ) ? array(
        'morawp/ecommerce-woocommerce-get-order-counts' => static function ( $args ) { return Morawp_Directory_Woo_Reports::run( $args, 'counts' ); },
        'morawp/ecommerce-woocommerce-get-sales-totals' => static function ( $args ) { return Morawp_Directory_Woo_Reports::run( $args, 'sales' ); },
        'morawp/ecommerce-woocommerce-get-top-sellers' => static function ( $args ) { return Morawp_Directory_Woo_Reports::run( $args, 'sellers' ); },
    ) : array();
};
