<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Decode only fields the fixed descriptor explicitly marks for signed transport. */
final class Morawp_Request_Armor {
    public static function decode( $allowed, $parameters ) {
        if ( ! property_exists( $parameters, '_morawp_armor' ) ) {
            return $parameters;
        }
        $marker = $parameters->_morawp_armor;
        if ( ! is_array( $marker ) || ! $marker ) {
            return self::invalid();
        }
        $seen = array();
        foreach ( $marker as $path ) {
            if ( ! is_string( $path ) || isset( $seen[ $path ] ) || ! in_array( $path, $allowed, true ) ) {
                return self::invalid();
            }
            $seen[ $path ] = true;
            $keys = explode( '.', $path );
            $key = array_pop( $keys );
            $node = $parameters;
            foreach ( $keys as $part ) {
                if ( ! $node instanceof stdClass || ! isset( $node->$part ) ) {
                    return self::invalid();
                }
                $node = $node->$part;
            }
            if ( ! $node instanceof stdClass || ! is_string( $node->$key ?? null ) ) {
                return self::invalid();
            }
            $value = $node->$key;
            $decoded = base64_decode( $value, true );
            if ( false === $decoded || base64_encode( $decoded ) !== $value || 1 !== preg_match( '//u', $decoded ) ) {
                return self::invalid();
            }
            $node->$key = $decoded;
        }
        unset( $parameters->_morawp_armor );
        return $parameters;
    }

    private static function invalid() {
        return Morawp_Directory_Ability::error( 'morawp_request_armor_invalid', __( 'Invalid Mora AI request armor.', 'mora-ai' ), 400 );
    }
}
