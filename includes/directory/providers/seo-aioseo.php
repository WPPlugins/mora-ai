<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/seo-editorial.php';

final class Morawp_Directory_AIOSEO {
    private const COLUMNS = array(
        'title', 'description', 'canonical_url',
        'og_title', 'og_description', 'og_image_type', 'og_image_custom_url',
        'twitter_title', 'twitter_description', 'twitter_image_type', 'twitter_image_custom_url',
    );

    public static function post( $args ) {
        $id = $args['post_id'];
        $post = Morawp_Directory_SEO_Editorial::post( $id );
        if ( ! $post ) {
            return Morawp_Directory_Ability::forbidden();
        }
        // getPost() may migrate legacy columns on read. Hydrate the native
        // model from its owning query instead.
        $fields = array_merge( self::COLUMNS, array( 'keyphrases', 'robots_default', 'robots_noindex', 'robots_nofollow' ) );
        if ( version_compare( AIOSEO_VERSION, '5.0.0.1', '>=' ) ) {
            $fields[] = 'focus_keyword';
        }
        $model = aioseo()->core->db->start( 'aioseo_posts' )->select( $fields )->where( 'post_id', $id )
            ->limit( 1 )->run()->model( \AIOSEO\Plugin\Common\Models\Post::class );
        $focus = $model->focus_keyword ?? '';
        if ( '' === $focus ) {
            $focus = $model->keyphrases->focus->keyphrase ?? '';
        }
        return array( 'post_id' => $id ) + self::project( $post, $model ) + array(
            'focus_keyword' => Morawp_Directory_SEO_Editorial::text( $focus, 160 ),
            'noindex' => ( $model->robots_default ?? true ) ? null : (bool) ( $model->robots_noindex ?? false ),
            'nofollow' => ( $model->robots_default ?? true ) ? null : (bool) ( $model->robots_nofollow ?? false ),
        );
    }

    public static function term( $args ) {
        $term = Morawp_Directory_SEO_Editorial::term( $args );
        if ( ! $term ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $model = aioseo()->core->db->start( 'aioseo_terms' )->select( self::COLUMNS )->where( 'term_id', (int) $term->term_id )
            ->limit( 1 )->run()->model( \AIOSEO\Plugin\Pro\Models\Term::class );
        return array( 'term_id' => (int) $term->term_id, 'taxonomy' => $term->taxonomy ) + self::project( $term, $model );
    }

    private static function project( $object, $model ) {
        return array(
            'title' => Morawp_Directory_SEO_Editorial::text( $model->title ?? '', 250 ),
            'meta_description' => Morawp_Directory_SEO_Editorial::text( $model->description ?? '', 500 ),
            'canonical_url' => Morawp_Directory_SEO_Editorial::canonical( $model->canonical_url ?? '', $object ),
            'open_graph' => array(
                'title' => Morawp_Directory_SEO_Editorial::text( $model->og_title ?? '', 250 ),
                'description' => Morawp_Directory_SEO_Editorial::text( $model->og_description ?? '', 500 ),
                'image_id' => 'custom_image' === ( $model->og_image_type ?? '' ) ? self::image_id( $model->og_image_custom_url ?? '' ) : 0,
            ),
            'twitter' => array(
                'title' => Morawp_Directory_SEO_Editorial::text( $model->twitter_title ?? '', 250 ),
                'description' => Morawp_Directory_SEO_Editorial::text( $model->twitter_description ?? '', 500 ),
                'image_id' => 'custom_image' === ( $model->twitter_image_type ?? '' ) ? self::image_id( $model->twitter_image_custom_url ?? '' ) : 0,
            ),
        );
    }

    private static function image_id( $url ) {
        if ( ! is_string( $url ) || '' === $url || strlen( $url ) > 2048 ) {
            return 0;
        }
        $id = attachment_url_to_postid( $url );
        return $id && $url === Morawp_Directory_SEO_Editorial::image_url( $id ) ? (int) $id : 0;
    }
}

return static function () {
    if ( ! defined( 'AIOSEO_VERSION' ) || ! function_exists( 'aioseo' ) || ! is_callable( array( aioseo()->core->db ?? null, 'start' ) ) ) {
        return array();
    }
    $handlers = array();
    if ( class_exists( '\AIOSEO\Plugin\Common\Models\Post' ) ) {
        $handlers['morawp/seo-aioseo-get-post-editorial-seo'] = array( Morawp_Directory_AIOSEO::class, 'post' );
    }
    if ( is_callable( array( '\AIOSEO\Plugin\Pro\Models\Term', 'getTerm' ) ) ) {
        $handlers['morawp/seo-aioseo-get-term-editorial-seo'] = array( Morawp_Directory_AIOSEO::class, 'term' );
    }
    return $handlers;
};
