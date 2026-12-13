<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/editorial.php';

final class Morawp_Directory_Core_Site {
    public static function info() {
        return array(
            'name' => Morawp_Directory_Ability::plain( get_option( 'blogname' ) ),
            'description' => Morawp_Directory_Ability::plain( get_option( 'blogdescription' ) ),
            'url' => home_url( '/' ), 'language' => get_bloginfo( 'language' ), 'timezone' => wp_timezone_string(),
            'counts' => self::counts(),
        );
    }

    private static function counts() {
        $counts = array();
        foreach ( array( 'posts' => 'post', 'pages' => 'page', 'public_attachments' => 'attachment' ) as $field => $type ) {
            $query = new WP_Query( array(
                'post_type' => $type, 'post_status' => 'attachment' === $type ? 'inherit' : 'publish', 'has_password' => false,
                'fields' => 'ids', 'posts_per_page' => 500, 'no_found_rows' => true,
            ) );
            $visible = static function ( $id ) use ( $type ) {
                if ( 'attachment' !== $type ) {
                    $post = Morawp_Directory_Editorial::post( $id );
                    return $post && $type === $post->post_type && Morawp_Directory_Editorial::public_post( $post );
                }
                $parent_id = wp_get_post_parent_id( $id );
                $parent = $parent_id ? Morawp_Directory_Editorial::post( $parent_id ) : null;
                return current_user_can( 'read_post', $id ) && ( ! $parent_id || ( $parent && Morawp_Directory_Editorial::public_post( $parent ) ) );
            };
            $counts[ $field ] = count( array_filter( $query->posts, $visible ) );
        }
        $comments = get_comments( array( 'type' => 'comment', 'status' => 'approve', 'post_status' => 'publish', 'post_type' => array( 'post', 'page' ), 'number' => 500 ) );
        $counts['approved_comments'] = count( array_filter( $comments, static function ( $comment ) {
            $post = Morawp_Directory_Editorial::post( (int) $comment->comment_post_ID );
            return $post && Morawp_Directory_Editorial::public_post( $post );
        } ) );
        return $counts;
    }

    public static function save_title( $args ) {
        $title = get_option( 'blogname' );
        $tagline = get_option( 'blogdescription' );
        $new_title = isset( $args['title'] ) ? Morawp_Directory_Ability::plain( $args['title'] ) : $title;
        $new_tagline = isset( $args['tagline'] ) ? Morawp_Directory_Ability::plain( $args['tagline'] ) : $tagline;
        if ( isset( $args['title'] ) && '' === $new_title ) {
            return Morawp_Directory_Ability::invalid();
        }
        $changed = $new_title !== $title || $new_tagline !== $tagline;
        if ( $changed && ! $args['dry_run'] ) {
            if ( $new_title !== $title ) {
                update_option( 'blogname', $new_title );
            }
            if ( $new_tagline !== $tagline ) {
                update_option( 'blogdescription', $new_tagline );
            }
            if ( $new_title !== get_option( 'blogname' ) || $new_tagline !== get_option( 'blogdescription' ) ) {
                return Morawp_Directory_Ability::indeterminate();
            }
        }
        return array( 'dry_run' => $args['dry_run'], 'changed' => $changed, 'title' => Morawp_Directory_Ability::plain( $new_title ), 'tagline' => Morawp_Directory_Ability::plain( $new_tagline ) );
    }

    public static function install_language( $args ) {
        require_once dirname( __DIR__, 2 ) . '/class-core-language-pack.php';
        $result = Morawp_Core_Language_Pack::install( $args['locale'], $args['dry_run'] );
        if ( ! is_wp_error( $result ) ) {
            return $result;
        }
        switch ( $result->get_error_code() ) {
            case 'forbidden':
                return Morawp_Directory_Ability::forbidden();
            case 'invalid_input':
                return Morawp_Directory_Ability::error( 'morawp_invalid_parameters', $result->get_error_message(), 400 );
            case 'persist_failed':
                return Morawp_Directory_Ability::indeterminate();
            default:
                return Morawp_Directory_Ability::error( 'morawp_ability_conflict', $result->get_error_message(), 409 );
        }
    }

    public static function health() {
        $active = (array) get_option( 'active_plugins', array() );
        if ( is_multisite() ) {
            $active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
        }
        $active = array_unique( $active );
        return array(
            'wordpress_version' => get_bloginfo( 'version' ), 'php_version' => PHP_VERSION,
            'counts' => self::counts(), 'active_plugin_count' => count( $active ),
        );
    }
}

return static function () {
    return array(
        'morawp/wordpress-core-get-site-info' => array( Morawp_Directory_Core_Site::class, 'info' ),
        'morawp/wordpress-core-update-site-title-tagline' => array( Morawp_Directory_Core_Site::class, 'save_title' ),
        'morawp/wordpress-core-install-language' => array( Morawp_Directory_Core_Site::class, 'install_language' ),
        'morawp/wordpress-core-get-site-health-summary' => array( Morawp_Directory_Core_Site::class, 'health' ),
    );
};
