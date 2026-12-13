<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/editorial.php';

final class Morawp_Directory_Translation_Editorial {
    const GROUP_LIMIT = 100;
    const LANGUAGE_LIMIT = 1000;

    public static function code( $value ) {
        return is_string( $value ) && preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/D', $value ) ? $value : null;
    }

    public static function language( $code, $locale, $name, $default ) {
        if ( ! self::code( $code ) || ! self::code( $locale ) || ! is_string( $name ) ) {
            return null;
        }
        return array(
            'code' => $code,
            'locale' => $locale,
            'name' => Morawp_Directory_Ability::plain( $name ),
            'is_default' => $code === $default,
        );
    }

    public static function languages( $args, $scope, $records ) {
        ksort( $records, SORT_STRING );
        return Morawp_Directory_Ability::page( $args, $scope, static function ( $offset, $take ) use ( $records ) {
            return array_slice( $records, $offset, $take );
        }, static function ( $record ) {
            return $record;
        } );
    }

    public static function post( $id ) {
        $post = Morawp_Directory_Editorial::post( $id );
        if ( ! $post || ( '' !== $post->post_password && ! current_user_can( 'edit_post', $id ) )
            || ( 'publish' !== $post->post_status && ! current_user_can( get_post_type_object( $post->post_type )->cap->edit_posts ) ) ) {
            return null;
        }
        return $post;
    }

    public static function translations( $source, $language, $group ) {
        if ( ! is_array( $group ) || count( $group ) > self::GROUP_LIMIT ) {
            return Morawp_Directory_Ability::conflict();
        }
        ksort( $group, SORT_STRING );
        $items = array();
        foreach ( $group as $code => $value ) {
            if ( ! self::code( $code ) || ! ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) )
                || $value <= 0 || $value > 9007199254740991 ) {
                continue;
            }
            $member = self::post( (int) $value );
            if ( $member && $source->post_type === $member->post_type ) {
                $items[] = array( 'language' => $code, 'post_id' => (int) $member->ID );
            }
        }
        return array(
            'post_id' => (int) $source->ID,
            'language' => self::code( $language ),
            'translations' => $items,
        );
    }
}
