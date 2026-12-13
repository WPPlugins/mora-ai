<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/media.php';

final class Morawp_Directory_Core_Media {
    public static function listing( $args ) {
        return Morawp_Directory_Ability::page( $args, 'editorial-media', static function ( $offset, $number ) use ( $args ) {
            $query = array(
                'post_type' => 'attachment', 'post_status' => array( 'inherit', 'publish', 'private' ),
                'offset' => $offset, 'posts_per_page' => $number, 'orderby' => 'ID', 'order' => 'ASC',
                'no_found_rows' => true,
                's' => Morawp_Directory_Ability::plain( $args['search'] ?? '' ), 'sentence' => true,
            );
            if ( in_array( $args['kind'] ?? '', array( 'image', 'audio', 'video' ), true ) ) {
                $query['post_mime_type'] = $args['kind'];
            }
            return ( new WP_Query( $query ) )->posts;
        }, static function ( $row ) use ( $args ) {
            $post = Morawp_Directory_Media::resolve( (int) $row->ID, 'read_post' );
            if ( ! $post ) {
                return null;
            }
            $kind = strtok( $post->post_mime_type, '/' );
            if ( isset( $args['kind'] ) && $args['kind'] !== ( in_array( $kind, array( 'image', 'audio', 'video' ), true ) ? $kind : 'document' ) ) {
                return null;
            }
            return Morawp_Directory_Media::item( $post );
        } );
    }

    public static function get( $args ) {
        $post = Morawp_Directory_Media::resolve( $args['attachment_id'], 'read_post' );
        return $post ? array( 'item' => Morawp_Directory_Media::item( $post ) ) : Morawp_Directory_Ability::missing();
    }

    public static function save( $args ) {
        $id = $args['attachment_id'];
        $post = Morawp_Directory_Media::resolve( $id, 'edit_post' );
        if ( ! $post ) {
            return Morawp_Directory_Ability::missing();
        }
        $before = Morawp_Directory_Media::item( $post );
        $fields = Morawp_Directory_Media::fields( $args );
        if ( is_wp_error( $fields ) ) {
            return $fields;
        }
        $item = $args['dry_run'] ? $fields + $before : $before;
        $native = array();
        foreach ( array( 'title' => 'post_title', 'caption' => 'post_excerpt', 'description' => 'post_content' ) as $field => $name ) {
            if ( isset( $fields[ $field ] ) && $fields[ $field ] !== $post->$name ) {
                $native[ $name ] = $fields[ $field ];
            }
        }
        $alt_changed = isset( $fields['alt_text'] ) && $fields['alt_text'] !== get_post_meta( $id, '_wp_attachment_image_alt', true );
        $changed = $native || $alt_changed;
        if ( $changed && ! $args['dry_run'] ) {
            if ( $native ) {
                $updated = Morawp_Directory_Ability::without_trashed_slug_reclamation(
                    static fn() => wp_update_post( wp_slash( array( 'ID' => $id ) + $native ), true )
                );
                if ( is_wp_error( $updated ) || ! $updated ) {
                    return Morawp_Directory_Ability::indeterminate();
                }
            }
            if ( $alt_changed ) {
                update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $fields['alt_text'] ) );
            }
            $saved = Morawp_Directory_Media::resolve( $id, 'edit_post' );
            if ( ! $saved || array_diff_assoc( $fields, Morawp_Directory_Media::stored_fields( $saved ) ) ) {
                return Morawp_Directory_Ability::indeterminate();
            }
            $item = Morawp_Directory_Media::item( $saved );
        }
        return array( 'dry_run' => $args['dry_run'], 'changed' => (bool) $changed, 'item' => $item );
    }
}

return static function () {
    return array(
        'morawp/wordpress-core-list-editorial-media' => array( Morawp_Directory_Core_Media::class, 'listing' ),
        'morawp/wordpress-core-get-editorial-media' => array( Morawp_Directory_Core_Media::class, 'get' ),
        'morawp/wordpress-core-update-media' => array( Morawp_Directory_Core_Media::class, 'save' ),
    );
};
