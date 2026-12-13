<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/seo-editorial.php';

final class Morawp_Directory_SEOPress {
    private const TEXT = array(
        'title' => array( '_seopress_titles_title', 250 ),
        'meta_description' => array( '_seopress_titles_desc', 500 ),
    );
    private const ROBOTS = array(
        'noindex' => '_seopress_robots_index',
        'nofollow' => '_seopress_robots_follow',
    );
    private const SOCIAL = array(
        'open_graph' => '_seopress_social_fb',
        'twitter' => '_seopress_social_twitter',
    );

    public static function get( $args ) {
        $term = isset( $args['term_id'] );
        $object = $term ? Morawp_Directory_SEO_Editorial::term( $args ) : Morawp_Directory_SEO_Editorial::post( $args['post_id'] );
        return $object ? self::project( $term ? 'term' : 'post', $term ? $args['term_id'] : $args['post_id'], $object, array() )
            : Morawp_Directory_Ability::forbidden();
    }

    public static function save_term( $args ) {
        $object = Morawp_Directory_SEO_Editorial::term( $args, true );
        if ( ! $object || ! current_user_can( get_taxonomy( $object->taxonomy )->cap->edit_terms )
            || ( self::has_metadata( $args ) && seopress_metabox_role_is_blocked( 'GLOBAL' ) ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        return self::save( $args, 'term', $args['term_id'], $object, self::prepare( $args, $object ) );
    }

    public static function save_post( $args ) {
        $object = Morawp_Directory_SEO_Editorial::post( $args['post_id'], true );
        $meta = self::has_metadata( $args ) || array_key_exists( 'noindex', $args ) || array_key_exists( 'nofollow', $args );
        if ( ! $object || ! current_user_can( get_post_type_object( $object->post_type )->cap->edit_post, (int) $object->ID )
            || ( $meta && seopress_metabox_role_is_blocked( 'GLOBAL' ) )
            || ( isset( $args['focus_keywords'] ) && seopress_metabox_role_is_blocked( 'CONTENT_ANALYSIS' ) ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $next = self::prepare( $args, $object );
        if ( is_wp_error( $next ) ) {
            return $next;
        }
        if ( isset( $args['focus_keywords'] ) ) {
            $keywords = Morawp_Directory_SEO_Editorial::input_keywords( $args['focus_keywords'] );
            if ( is_wp_error( $keywords ) ) {
                return $keywords;
            }
            $next['_seopress_analysis_target_kw'] = $keywords;
        }
        foreach ( self::ROBOTS as $flag => $key ) {
            if ( array_key_exists( $flag, $args ) ) {
                $next[ $key ] = $args[ $flag ] ? 'yes' : '';
            }
        }
        return self::save( $args, 'post', $args['post_id'], $object, $next );
    }

    private static function save( $args, $type, $id, $object, $next ) {
        if ( is_wp_error( $next ) ) {
            return $next;
        }
        $changes = array_filter( $next, static function ( $value, $key ) use ( $type, $id ) {
            return get_metadata( $type, $id, $key, true ) !== $value;
        }, ARRAY_FILTER_USE_BOTH );
        if ( $changes && ! $args['dry_run'] ) {
            try {
                foreach ( $changes as $key => $value ) {
                    $saved = '' === $value ? delete_metadata( $type, $id, $key ) : update_metadata( $type, $id, $key, wp_slash( $value ) );
                    if ( ! $saved ) {
                        return Morawp_Directory_Ability::indeterminate();
                    }
                }
                foreach ( $next as $key => $value ) {
                    if ( get_metadata( $type, $id, $key, true ) !== $value ) {
                        return Morawp_Directory_Ability::indeterminate();
                    }
                }
            } catch ( Throwable $error ) {
                return Morawp_Directory_Ability::indeterminate();
            }
        }
        $pending = $args['dry_run'] ? $next : array();
        return array( 'dry_run' => $args['dry_run'], 'changed' => (bool) $changes ) + self::project( $type, $id, $object, $pending );
    }

    private static function has_metadata( $args ) {
        return isset( $args['title'] ) || isset( $args['meta_description'] ) || isset( $args['open_graph'] ) || isset( $args['twitter'] )
            || array_key_exists( 'canonical_url', $args );
    }

    private static function project( $type, $id, $object, $pending ) {
        $read = static function ( $key ) use ( $type, $id, $pending ) {
            return $pending[ $key ] ?? get_metadata( $type, $id, $key, true );
        };
        $result = 'post' === $type ? array( 'post_id' => $id ) : array( 'term_id' => $id, 'taxonomy' => $object->taxonomy );
        foreach ( self::TEXT as $field => list( $key, $limit ) ) {
            $result[ $field ] = Morawp_Directory_SEO_Editorial::text( $read( $key ), $limit );
        }
        $result['canonical_url'] = Morawp_Directory_SEO_Editorial::canonical( $read( '_seopress_robots_canonical' ), $object );
        if ( 'post' === $type ) {
            $result['focus_keywords'] = Morawp_Directory_SEO_Editorial::keywords( $read( '_seopress_analysis_target_kw' ) );
            foreach ( self::ROBOTS as $flag => $key ) {
                $result[ $flag ] = 'yes' === $read( $key );
            }
        }
        foreach ( self::SOCIAL as $field => $prefix ) {
            $result[ $field ] = array(
                'title' => Morawp_Directory_SEO_Editorial::text( $read( $prefix . '_title' ), 250 ),
                'description' => Morawp_Directory_SEO_Editorial::text( $read( $prefix . '_desc' ), 500 ),
                'image_id' => Morawp_Directory_SEO_Editorial::image_id( $read( $prefix . '_img_attachment_id' ), $read( $prefix . '_img' ) ),
            );
        }
        return $result;
    }

    private static function prepare( $args, $object ) {
        $next = array();
        foreach ( self::TEXT as $field => list( $key, $limit ) ) {
            if ( isset( $args[ $field ] ) ) {
                $next[ $key ] = Morawp_Directory_SEO_Editorial::input_text( $args[ $field ], $limit );
            }
        }
        if ( array_key_exists( 'canonical_url', $args ) ) {
            $url = $args['canonical_url'];
            $next['_seopress_robots_canonical'] = Morawp_Directory_SEO_Editorial::input_canonical( $url, $object );
            if ( null === $next['_seopress_robots_canonical'] ) {
                return Morawp_Directory_Ability::invalid();
            }
        }
        foreach ( self::SOCIAL as $field => $prefix ) {
            $block = $args[ $field ] ?? array();
            if ( isset( $block['title'] ) ) {
                $next[ $prefix . '_title' ] = Morawp_Directory_SEO_Editorial::input_text( $block['title'], 250 );
            }
            if ( isset( $block['description'] ) ) {
                $next[ $prefix . '_desc' ] = Morawp_Directory_SEO_Editorial::input_text( $block['description'], 500 );
            }
            if ( isset( $block['image_id'] ) ) {
                $id = $block['image_id'];
                $url = $id ? Morawp_Directory_SEO_Editorial::image_url( $id ) : '';
                if ( null === $url ) {
                    return Morawp_Directory_Ability::forbidden();
                }
                $image = $id ? wp_get_attachment_metadata( $id ) : array();
                $width = Morawp_Directory_SEO_Editorial::native_id( $image['width'] ?? 0 );
                $height = Morawp_Directory_SEO_Editorial::native_id( $image['height'] ?? 0 );
                $next[ $prefix . '_img_attachment_id' ] = $id ? (string) $id : '';
                $next[ $prefix . '_img' ] = $url;
                $next[ $prefix . '_img_width' ] = $width ? (string) $width : '';
                $next[ $prefix . '_img_height' ] = $height ? (string) $height : '';
            }
        }
        foreach ( $next as $value ) {
            if ( is_wp_error( $value ) ) {
                return $value;
            }
        }
        return $next;
    }
}

return static function () {
    if ( ! defined( 'SEOPRESS_VERSION' ) || ! function_exists( 'seopress_metabox_role_is_blocked' ) ) {
        return array();
    }
    return array(
        'morawp/seo-seopress-get-post-editorial-seo' => array( Morawp_Directory_SEOPress::class, 'get' ),
        'morawp/seo-seopress-set-post-editorial-seo' => array( Morawp_Directory_SEOPress::class, 'save_post' ),
        'morawp/seo-seopress-get-term-editorial-seo' => array( Morawp_Directory_SEOPress::class, 'get' ),
        'morawp/seo-seopress-set-term-editorial-seo' => array( Morawp_Directory_SEOPress::class, 'save_term' ),
    );
};
