<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/seo-editorial.php';

final class Morawp_Directory_Yoast {
    private const POST_TEXT = array(
        'title' => array( 'title', 250 ),
        'meta_description' => array( 'metadesc', 500 ),
        'focus_keyword' => array( 'focuskw', 160 ),
    );
    private const SOCIAL = array( 'open_graph' => 'opengraph', 'twitter' => 'twitter' );

    public static function post( $args ) {
        $id = $args['post_id'];
        $post = Morawp_Directory_SEO_Editorial::post( $id );
        if ( ! $post ) {
            return Morawp_Directory_Ability::forbidden();
        }
        return self::post_projection( $post );
    }

    public static function save_post( $args ) {
        $id = $args['post_id'];
        $post = Morawp_Directory_SEO_Editorial::post( $id, true );
        $advanced = array_key_exists( 'canonical_url', $args ) || array_key_exists( 'noindex', $args ) || array_key_exists( 'nofollow', $args );
        if ( ! $post || ( $advanced && ! current_user_can( 'wpseo_edit_advanced_metadata' ) && ! current_user_can( 'wpseo_manage_options' ) ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $next = self::prepare_post( $args, $post );
        if ( is_wp_error( $next ) ) {
            return $next;
        }
        $changes = array_filter( $next, static function ( $value, $key ) use ( $id ) {
            return ! self::post_value_matches( $id, $key, $value );
        }, ARRAY_FILTER_USE_BOTH );

        if ( $changes && ! $args['dry_run'] ) {
            try {
                foreach ( $changes as $key => $value ) {
                    // The Yoast metabox passes unslashed data to the same API.
                    // Its native metadata hooks handle the indexable refresh.
                    if ( '' === $value ) {
                        WPSEO_Meta::delete( $key, $id );
                    } else {
                        WPSEO_Meta::set_value( $key, $value, $id );
                    }
                    if ( ! self::post_value_matches( $id, $key, $value ) ) {
                        return Morawp_Directory_Ability::indeterminate();
                    }
                }
                foreach ( $next as $key => $value ) {
                    if ( ! self::post_value_matches( $id, $key, $value ) ) {
                        return Morawp_Directory_Ability::indeterminate();
                    }
                }
            } catch ( Throwable $error ) {
                return Morawp_Directory_Ability::indeterminate();
            }
        }
        $pending = $args['dry_run'] ? $next : array();
        return array( 'dry_run' => $args['dry_run'], 'changed' => (bool) $changes ) + self::post_projection( $post, $pending );
    }

    private static function post_value_matches( $id, $key, $value ) {
        $stored = get_post_meta( $id, '_yoast_wpseo_' . $key, true );
        if ( '' === $value ) {
            return ! metadata_exists( 'post', $id, '_yoast_wpseo_' . $key );
        }
        // Yoast removes the nofollow key when the editor saves its default, 0.
        return $stored === $value || ( 'meta-robots-nofollow' === $key && '0' === $value && '' === $stored );
    }

    private static function prepare_post( $args, $post ) {
        $next = array();
        foreach ( self::POST_TEXT as $field => list( $key, $limit ) ) {
            if ( isset( $args[ $field ] ) ) {
                $next[ $key ] = Morawp_Directory_SEO_Editorial::input_text( $args[ $field ], $limit );
            }
        }
        if ( array_key_exists( 'canonical_url', $args ) ) {
            $url = $args['canonical_url'];
            $next['canonical'] = Morawp_Directory_SEO_Editorial::input_canonical( $url, $post );
            if ( null === $next['canonical'] ) {
                return Morawp_Directory_Ability::invalid();
            }
        }
        foreach ( array( 'noindex' => '2', 'nofollow' => '0' ) as $flag => $false_value ) {
            if ( array_key_exists( $flag, $args ) ) {
                $value = $args[ $flag ];
                $next[ 'meta-robots-' . $flag ] = null === $value ? '' : ( $value ? '1' : $false_value );
            }
        }
        foreach ( self::SOCIAL as $field => $prefix ) {
            $block = $args[ $field ] ?? array();
            if ( isset( $block['title'] ) ) {
                $next[ $prefix . '-title' ] = Morawp_Directory_SEO_Editorial::input_text( $block['title'], 250 );
            }
            if ( isset( $block['description'] ) ) {
                $next[ $prefix . '-description' ] = Morawp_Directory_SEO_Editorial::input_text( $block['description'], 500 );
            }
            if ( isset( $block['image_id'] ) ) {
                $image = $block['image_id'];
                $url = $image ? Morawp_Directory_SEO_Editorial::image_url( $image ) : '';
                if ( null === $url ) {
                    return Morawp_Directory_Ability::forbidden();
                }
                $next[ $prefix . '-image-id' ] = $image ? (string) $image : '';
                $next[ $prefix . '-image' ] = $url;
            }
        }
        foreach ( $next as $value ) {
            if ( is_wp_error( $value ) ) {
                return $value;
            }
        }
        return $next;
    }

    private static function post_projection( $post, $pending = array() ) {
        $id = (int) $post->ID;
        $read = static function ( $key ) use ( $id, $pending ) {
            return $pending[ $key ] ?? get_post_meta( $id, '_yoast_wpseo_' . $key, true );
        };
        $index = $read( 'meta-robots-noindex' );
        return array( 'post_id' => $id ) + self::project( $post, $read, 'metadesc' ) + array(
            'noindex' => '1' === $index ? true : ( '2' === $index ? false : null ),
            'nofollow' => '1' === $read( 'meta-robots-nofollow' ),
        );
    }

    public static function term( $args ) {
        $term = Morawp_Directory_SEO_Editorial::term( $args );
        if ( ! $term ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $read = static function ( $key ) use ( $term ) {
            return WPSEO_Taxonomy_Meta::get_term_meta( $term, $term->taxonomy, $key );
        };
        return array( 'term_id' => (int) $term->term_id, 'taxonomy' => $term->taxonomy ) + self::project( $term, $read, 'desc' );
    }

    private static function project( $object, $read, $description_key ) {
        $result = array(
            'title' => Morawp_Directory_SEO_Editorial::text( $read( 'title' ), 250 ),
            'meta_description' => Morawp_Directory_SEO_Editorial::text( $read( $description_key ), 500 ),
            'canonical_url' => Morawp_Directory_SEO_Editorial::canonical( $read( 'canonical' ), $object ),
            'focus_keyword' => Morawp_Directory_SEO_Editorial::text( $read( 'focuskw' ), 160 ),
        );
        foreach ( self::SOCIAL as $field => $prefix ) {
            $result[ $field ] = array(
                'title' => Morawp_Directory_SEO_Editorial::text( $read( $prefix . '-title' ), 250 ),
                'description' => Morawp_Directory_SEO_Editorial::text( $read( $prefix . '-description' ), 500 ),
                'image_id' => Morawp_Directory_SEO_Editorial::image_id( $read( $prefix . '-image-id' ), $read( $prefix . '-image' ) ),
            );
        }
        return $result;
    }

    public static function saved_score( $args ) {
        $id = $args['post_id'];
        if ( ! Morawp_Directory_SEO_Editorial::post( $id ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        // Yoast stores the primary page-analysis score in linkdex. Reading
        // the key directly distinguishes a missing score from the default.
        return Morawp_Directory_SEO_Editorial::score( $id, get_post_meta( $id, '_yoast_wpseo_linkdex', true ) );
    }
}

return static function () {
    if ( ! defined( 'WPSEO_VERSION' ) || ! class_exists( 'WPSEO_Meta' ) ) {
        return array();
    }
    $handlers = array(
        'morawp/seo-yoast-get-post-editorial-seo' => array( Morawp_Directory_Yoast::class, 'post' ),
        'morawp/seo-yoast-get-saved-post-seo-score' => array( Morawp_Directory_Yoast::class, 'saved_score' ),
    );
    if ( is_callable( array( 'WPSEO_Meta', 'set_value' ) ) && is_callable( array( 'WPSEO_Meta', 'delete' ) ) ) {
        $handlers['morawp/seo-yoast-set-post-editorial-seo'] = array( Morawp_Directory_Yoast::class, 'save_post' );
    }
    if ( is_callable( array( 'WPSEO_Taxonomy_Meta', 'get_term_meta' ) ) ) {
        $handlers['morawp/seo-yoast-get-term-editorial-seo'] = array( Morawp_Directory_Yoast::class, 'term' );
    }
    return $handlers;
};
