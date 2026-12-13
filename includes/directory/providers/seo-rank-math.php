<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/seo-editorial.php';

final class Morawp_Directory_Rank_Math {
    private const TEXT = array(
        'title' => array( 'rank_math_title', 250 ),
        'meta_description' => array( 'rank_math_description', 500 ),
    );
    private const SOCIAL = array(
        'open_graph' => array( 'rank_math_facebook_title', 'rank_math_facebook_description', 'rank_math_facebook_image_id', 'rank_math_facebook_image' ),
        'twitter' => array( 'rank_math_twitter_title', 'rank_math_twitter_description', 'rank_math_twitter_image_id', 'rank_math_twitter_image' ),
    );

    public static function saved_score( $args ) {
        $id = $args['post_id'];
        if ( ! current_user_can( 'rank_math_onpage_general' ) || ! Morawp_Directory_SEO_Editorial::post( $id ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        return Morawp_Directory_SEO_Editorial::score( $id, get_post_meta( $id, 'rank_math_seo_score', true ) );
    }

    private static function read( $type, $id, $social ) {
        $keys = array( 'rank_math_title', 'rank_math_description', 'rank_math_canonical_url', 'rank_math_focus_keyword' );
        if ( 'post' === $type ) {
            $keys[] = 'rank_math_robots';
        }
        if ( $social ) {
            foreach ( self::SOCIAL as $block ) {
                $keys = array_merge( $keys, $block );
            }
        }
        $stored = array();
        foreach ( $keys as $key ) {
            $stored[ $key ] = get_metadata( $type, $id, $key, true );
        }
        return $stored;
    }

    private static function project( $object, $stored, $social ) {
        $result = isset( $object->term_id )
            ? array( 'term_id' => (int) $object->term_id, 'taxonomy' => $object->taxonomy )
            : array( 'post_id' => (int) $object->ID );
        foreach ( self::TEXT as $field => list( $key, $limit ) ) {
            $result[ $field ] = Morawp_Directory_SEO_Editorial::text( $stored[ $key ], $limit );
        }
        $result['canonical_url'] = Morawp_Directory_SEO_Editorial::canonical( $stored['rank_math_canonical_url'], $object );
        $result['focus_keywords'] = Morawp_Directory_SEO_Editorial::keywords( $stored['rank_math_focus_keyword'] );
        if ( isset( $result['post_id'] ) ) {
            $robots = is_array( $stored['rank_math_robots'] ) ? $stored['rank_math_robots'] : array();
            $result['noindex'] = self::robot_flag( $robots, 'index', 'noindex' );
            $result['nofollow'] = self::robot_flag( $robots, 'follow', 'nofollow' );
        }
        if ( $social ) {
            foreach ( self::SOCIAL as $network => list( $title, $description, $id, $url ) ) {
                $result[ $network ] = array(
                    'title' => Morawp_Directory_SEO_Editorial::text( $stored[ $title ], 250 ),
                    'description' => Morawp_Directory_SEO_Editorial::text( $stored[ $description ], 500 ),
                    'image_id' => Morawp_Directory_SEO_Editorial::image_id( $stored[ $id ], $stored[ $url ] ),
                );
            }
        }
        return $result;
    }

    private static function robot_flag( $robots, $positive, $negative ) {
        return in_array( $negative, $robots, true ) ? true : ( in_array( $positive, $robots, true ) ? false : null );
    }

    public static function get( $args ) {
        $term = isset( $args['term_id'] );
        if ( ! current_user_can( 'rank_math_onpage_general' ) || ! current_user_can( 'rank_math_onpage_social' ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $object = $term ? Morawp_Directory_SEO_Editorial::term( $args ) : Morawp_Directory_SEO_Editorial::post( $args['post_id'] );
        if ( ! $object ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $stored = self::read( $term ? 'term' : 'post', $term ? $args['term_id'] : $args['post_id'], true );
        return self::project( $object, $stored, true );
    }

    public static function save_post( $args ) {
        $robots = array_key_exists( 'noindex', $args ) || array_key_exists( 'nofollow', $args );
        return self::save_target( $args, 'post', $robots,
            $robots ? array( __CLASS__, 'prepare_robots' ) : null,
            array( __CLASS__, 'store_post' ),
            $robots ? array( __CLASS__, 'same_robots' ) : null
        );
    }

    public static function save_term( $args ) {
        return self::save_target( $args, 'term', false, null, array( __CLASS__, 'store' ) );
    }

    private static function save_target( $args, $type, $robots, $prepare_extra, $store, $verify_extra = null ) {
        $term = 'term' === $type;
        $social = current_user_can( 'rank_math_onpage_social' );
        $advanced = array_key_exists( 'canonical_url', $args ) || $robots;
        if ( ! current_user_can( 'rank_math_onpage_general' ) || ( ! $social && ( isset( $args['open_graph'] ) || isset( $args['twitter'] ) ) )
            || ( $advanced && ! current_user_can( 'rank_math_onpage_advanced' ) ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $object = $term ? Morawp_Directory_SEO_Editorial::term( $args, true ) : Morawp_Directory_SEO_Editorial::post( $args['post_id'], true );
        if ( ! $object ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $id = $term ? $args['term_id'] : $args['post_id'];
        $before = self::read( $type, $id, $social );
        $next = self::prepare( $args, $object );
        if ( is_wp_error( $next ) ) {
            return $next;
        }

        if ( $prepare_extra ) {
            $extra = $prepare_extra( $args, $id, $before['rank_math_robots'] );
            if ( is_wp_error( $extra ) ) {
                return $extra;
            }
            $next += $extra;
        }

        $changes = array_filter( $next, static function ( $value, $key ) use ( $before ) {
            return $before[ $key ] !== $value;
        }, ARRAY_FILTER_USE_BOTH );
        $stored = $next + $before;
        if ( $changes && ! $args['dry_run'] ) {
            try {
                foreach ( $changes as $key => $value ) {
                    if ( ! $store( $type, $id, $key, $value, $before[ $key ] ) ) {
                        return Morawp_Directory_Ability::indeterminate();
                    }
                }
                $stored = self::read( $type, $id, $social );
                foreach ( $next as $key => $value ) {
                    if ( $stored[ $key ] !== $value ) {
                        return Morawp_Directory_Ability::indeterminate();
                    }
                }
                if ( $verify_extra && ! $verify_extra( $id, $stored['rank_math_robots'] ) ) {
                    return Morawp_Directory_Ability::indeterminate();
                }
            } catch ( Throwable $error ) {
                return Morawp_Directory_Ability::indeterminate();
            }
        }
        return array( 'dry_run' => $args['dry_run'], 'changed' => (bool) $changes ) + self::project( $object, $stored, $social );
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
            $next['rank_math_canonical_url'] = Morawp_Directory_SEO_Editorial::input_canonical( $url, $object );
            if ( null === $next['rank_math_canonical_url'] ) {
                return Morawp_Directory_Ability::invalid();
            }
        }
        if ( isset( $args['focus_keywords'] ) ) {
            $next['rank_math_focus_keyword'] = Morawp_Directory_SEO_Editorial::input_keywords( $args['focus_keywords'] );
        }
        foreach ( self::SOCIAL as $network => list( $title, $description, $id, $url ) ) {
            $block = $args[ $network ] ?? array();
            if ( isset( $block['title'] ) ) {
                $next[ $title ] = Morawp_Directory_SEO_Editorial::input_text( $block['title'], 250 );
            }
            if ( isset( $block['description'] ) ) {
                $next[ $description ] = Morawp_Directory_SEO_Editorial::input_text( $block['description'], 500 );
            }
            if ( isset( $block['image_id'] ) ) {
                $image = $block['image_id'];
                $next[ $id ] = $image ? (string) $image : '';
                $next[ $url ] = $image ? Morawp_Directory_SEO_Editorial::image_url( $image ) : '';
                if ( null === $next[ $url ] ) {
                    return Morawp_Directory_Ability::forbidden();
                }
            }
        }

        foreach ( $next as $value ) {
            if ( is_wp_error( $value ) ) {
                return $value;
            }
        }
        return $next;
    }

    private static function prepare_robots( $args, $id, $saved ) {
        if ( ! self::same_robots( $id, $saved ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        if ( '' !== $saved && ! is_array( $saved ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        $robots = '' === $saved ? array() : $saved;
        foreach ( $robots as $token ) {
            if ( ! is_string( $token ) || ! preg_match( '/\A[a-z][a-z0-9-]*\z/D', $token )
                || $token !== Morawp_Directory_Ability::plain( $token ) ) {
                return Morawp_Directory_Ability::conflict();
            }
        }
        foreach ( array( 'noindex' => 'index', 'nofollow' => 'follow' ) as $negative => $positive ) {
            if ( array_key_exists( $negative, $args ) ) {
                $pair = array_intersect( $robots, array( $negative, $positive ) );
                if ( count( $pair ) <= 1 && self::robot_flag( $robots, $positive, $negative ) === $args[ $negative ] ) {
                    continue;
                }
                $robots = array_values( array_diff( $robots, array( $negative, $positive ) ) );
                if ( null !== $args[ $negative ] ) {
                    $robots[] = $args[ $negative ] ? $negative : $positive;
                }
            }
        }
        return array( 'rank_math_robots' => $robots ?: '' );
    }

    private static function same_robots( $id, $expected ) {
        $rows = get_post_meta( $id, 'rank_math_robots', false );
        return '' === $expected ? array() === $rows : array( $expected ) === $rows;
    }

    private static function store_post( $type, $id, $key, $value, $previous ) {
        // The key is selected exclusively by prepare() from this provider's
        // editorial fields. Use the previous robots vector as a write condition.
        if ( 'rank_math_robots' === $key ) {
            if ( ! self::same_robots( $id, $previous ) ) {
                return false;
            }
            if ( '' === $previous ) {
                return add_post_meta( $id, $key, wp_slash( $value ), true );
            }
            if ( '' === $value ) {
                return delete_post_meta( $id, $key, $previous );
            }
            return update_post_meta( $id, $key, wp_slash( $value ), $previous );
        }
        return self::store( $type, $id, $key, $value );
    }

    private static function store( $type, $id, $key, $value ) {
        if ( '' === $value ) {
            return delete_metadata( $type, $id, $key );
        }
        return update_metadata( $type, $id, $key, wp_slash( $value ) );
    }
}

return static function () {
    if ( ! defined( 'RANK_MATH_VERSION' ) || ! function_exists( 'rank_math' ) ) {
        return array();
    }
    return array(
        'morawp/seo-rank-math-get-post-editorial-seo' => array( Morawp_Directory_Rank_Math::class, 'get' ),
        'morawp/seo-rank-math-set-post-editorial-seo' => array( Morawp_Directory_Rank_Math::class, 'save_post' ),
        'morawp/seo-rank-math-get-term-editorial-seo' => array( Morawp_Directory_Rank_Math::class, 'get' ),
        'morawp/seo-rank-math-set-term-editorial-seo' => array( Morawp_Directory_Rank_Math::class, 'save_term' ),
        'morawp/seo-rank-math-get-saved-post-seo-score' => array( Morawp_Directory_Rank_Math::class, 'saved_score' ),
    );
};
