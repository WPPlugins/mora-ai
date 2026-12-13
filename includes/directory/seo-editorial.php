<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/editorial.php';

final class Morawp_Directory_SEO_Editorial {
    public static function post( $id, $write = false ) {
        $post = Morawp_Directory_Editorial::post( $id, 'edit_post' );
        if ( ! $post || $write ) {
            return $post;
        }
        return self::can_read_post( $post ) ? $post : null;
    }

    public static function can_read_post( $post ) {
        return current_user_can( 'read_post', (int) $post->ID )
            && ( '' === $post->post_password || current_user_can( 'edit_post', (int) $post->ID ) )
            && ( 'publish' === $post->post_status || current_user_can( get_post_type_object( $post->post_type )->cap->edit_posts ) );
    }

    public static function term( $args, $write = false ) {
        $taxonomy = Morawp_Directory_Editorial::taxonomy( $args['taxonomy'] );
        $term = $taxonomy ? Morawp_Directory_Editorial::term( $args['term_id'], $taxonomy->name ) : null;
        return $term && current_user_can( 'edit_term', (int) $term->term_id )
            && ( $write || Morawp_Directory_Editorial::can_read_term( $taxonomy ) ) ? $term : null;
    }

    public static function text( $value, $limit ) {
        return is_string( $value ) ? self::limit( Morawp_Directory_Ability::plain( $value ), $limit ) : '';
    }

    public static function input_text( $value, $limit ) {
        $plain = Morawp_Directory_Ability::plain( $value );
        return self::literal( $value ) && self::literal( $plain ) && $plain === self::limit( $plain, $limit )
            ? $plain : Morawp_Directory_Ability::invalid();
    }

    private static function literal( $value, $url = false ) {
        $pattern = $url
            ? '/%%[^%\r\n]+%%|%(?![a-f0-9]{2}%[a-f0-9]{2})[a-z_][a-z0-9_-]*(?:\([^%\r\n]*\))?%/i'
            : '/%%[^%\r\n]+%%|%[a-z_][a-z0-9_-]*(?:\([^%\r\n]*\))?%/i';
        return ! preg_match( $pattern, html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
    }

    public static function input_canonical( $value, $object ) {
        if ( null === $value ) {
            return '';
        }
        return self::literal( $value, true ) ? self::canonical( $value, $object ) : null;
    }

    private static function limit( $value, $limit ) {
        return preg_match( '/\A.{0,' . (int) $limit . '}/us', $value, $match ) ? $match[0] : '';
    }

    public static function keywords( $value ) {
        $result = array();
        if ( is_string( $value ) ) {
            foreach ( explode( ',', $value, 17 ) as $index => $keyword ) {
                if ( 16 === $index ) {
                    break;
                }
                $keyword = self::text( $keyword, 160 );
                if ( '' !== $keyword ) {
                    $result[ $keyword ] = $keyword;
                }
            }
        }
        return array_values( $result );
    }

    public static function input_keywords( $keywords ) {
        $result = array();
        foreach ( $keywords as $keyword ) {
            $keyword = self::input_text( $keyword, 160 );
            if ( is_wp_error( $keyword ) ) {
                return $keyword;
            }
            if ( '' !== $keyword ) {
                $result[ $keyword ] = $keyword;
            }
        }
        return implode( ',', $result );
    }

    private static function local_url( $value, $base_url ) {
        if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 8192
            || preg_match( '/[\x00-\x20\x7f\\\\]/', $value ) ) {
            return null;
        }
        // Preserve encoded permalink slugs, which sanitize_text_field strips.
        $plain = wp_specialchars_decode( wp_kses( $value, array() ), ENT_QUOTES );
        if ( preg_match( '/[\x00-\x1f\x7f]/', rawurldecode( $plain ) ) ) {
            return null;
        }
        $url = esc_url_raw( $plain, array( 'http', 'https' ) );
        $parts = wp_parse_url( $url );
        $base = wp_parse_url( $base_url );
        if ( ! $parts || ! $base || empty( $parts['host'] ) || empty( $base['host'] )
            || ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true )
            || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] )
            || strcasecmp( $parts['host'], $base['host'] ) || $parts['scheme'] !== ( $base['scheme'] ?? '' )
            || ( $parts['port'] ?? null ) !== ( $base['port'] ?? null ) ) {
            return null;
        }
        $prefix = rtrim( $base['path'] ?? '/', '/' );
        $path = $parts['path'] ?? '/';
        if ( ! ( $path === $prefix || str_starts_with( $path, $prefix . '/' ) ) ) {
            return null;
        }
        return $url;
    }

    public static function canonical( $value, $object ) {
        $url = self::local_url( $value, home_url() );
        if ( ! $url || strlen( $url ) > 2048 ) {
            return null;
        }
        $query = wp_parse_url( $url, PHP_URL_QUERY );
        if ( isset( $object->term_id ) ) {
            $taxonomy = Morawp_Directory_Editorial::taxonomy( $object->taxonomy );
            if ( $taxonomy && $taxonomy->publicly_queryable && $url === get_term_link( $object )
                && self::term_permalink_query( $query, $object, $taxonomy ) ) {
                return $url;
            }
        } elseif ( self::post_permalink( $url, $query, $object ) ) {
            return $url;
        }
        // Resolve other posts locally and verify their exact native permalink.
        $post_id = url_to_postid( $url );
        $post = $post_id ? Morawp_Directory_Editorial::post( $post_id ) : null;
        return $post && self::post_permalink( $url, $query, $post ) ? $url : null;
    }

    private static function post_permalink( $url, $query, $post ) {
        if ( ! Morawp_Directory_Editorial::public_post( $post ) || $url !== get_permalink( $post ) ) {
            return false;
        }
        if ( null === $query ) {
            return true;
        }
        if ( 'post' === $post->post_type ) {
            return $query === 'p=' . (int) $post->ID;
        }
        if ( 'page' === $post->post_type ) {
            return $query === 'page_id=' . (int) $post->ID;
        }
        $type = get_post_type_object( $post->post_type );
        $slug = $type->hierarchical ? get_page_uri( $post ) : $post->post_name;
        return $query === 'post_type=' . $post->post_type . '&p=' . (int) $post->ID
            || ( $type->query_var && $query === $type->query_var . '=' . $slug );
    }

    private static function term_permalink_query( $query, $term, $taxonomy ) {
        if ( null === $query ) {
            return true;
        }
        if ( 'category' === $term->taxonomy ) {
            return $query === 'cat=' . (int) $term->term_id;
        }
        if ( $taxonomy->query_var ) {
            return $query === $taxonomy->query_var . '=' . $term->slug;
        }
        return $query === 'taxonomy=' . $term->taxonomy . '&term=' . $term->slug;
    }

    public static function image_url( $id ) {
        $post = get_post( $id );
        if ( ! $post || 'attachment' !== $post->post_type || 'inherit' !== $post->post_status || '' !== $post->post_password
            || ! Morawp_Directory_Editorial::image( $id ) ) {
            return null;
        }
        $uploads = wp_get_upload_dir();
        $base = self::local_url( $uploads['baseurl'], home_url( '/' ) );
        $file = get_post_meta( $id, '_wp_attached_file', true );
        if ( ! $base || ! is_string( $file ) || ! preg_match( '~\A[^/\\\\?#%]+(?:/[^/\\\\?#%]+)*\z~uD', $file )
            || array_intersect( array( '.', '..' ), explode( '/', $file ) ) ) {
            return null;
        }
        $url = wp_get_attachment_url( $id );
        return $url && $url === rtrim( $base, '/' ) . '/' . $file ? self::local_url( $url, $base ) : null;
    }

    public static function image_id( $value, $stored_url ) {
        $id = self::native_id( $value );
        $url = $id ? self::image_url( $id ) : null;
        return $url && ( '' === $stored_url || $url === $stored_url ) ? $id : 0;
    }

    public static function native_id( $value ) {
        return ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) )
            && $value > 0 && $value <= 9007199254740991 ? (int) $value : 0;
    }

    public static function score( $id, $value ) {
        $score = ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) )
            && $value >= 0 && $value <= 100 ? (int) $value : null;
        return array( 'post_id' => $id, 'score' => $score, 'scale_max' => 100, 'score_available' => null !== $score );
    }
}
