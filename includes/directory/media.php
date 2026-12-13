<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/editorial.php';

final class Morawp_Directory_Media {
    public static function resolve( $id, $capability ) {
        $post = get_post( $id );
        if ( ! $post || 'attachment' !== $post->post_type || ! current_user_can( $capability, $id )
            || ( $post->post_parent && ! Morawp_Directory_Editorial::post( (int) $post->post_parent ) ) ) {
            return null;
        }
        return $post;
    }

    public static function fields( $args ) {
        $fields = array();
        foreach ( array( 'title', 'caption', 'alt_text', 'description' ) as $key ) {
            if ( ! isset( $args[ $key ] ) ) {
                continue;
            }
            $value = $args[ $key ];
            if ( in_array( $key, array( 'caption', 'description' ), true ) ) {
                $value = Morawp_Directory_Ability::inert_text( $value );
                if ( is_wp_error( $value ) ) {
                    return $value;
                }
            }
            $fields[ $key ] = 'description' === $key ? $value : Morawp_Directory_Ability::plain( $value );
            if ( 'caption' === $key && ! Morawp_Directory_Ability::literal_markup( $fields[ $key ] ) ) {
                return Morawp_Directory_Ability::invalid();
            }
        }
        return $fields;
    }

    public static function stored_fields( $post ) {
        return array(
            'title' => Morawp_Directory_Ability::plain( $post->post_title ),
            'caption' => $post->post_excerpt,
            'alt_text' => Morawp_Directory_Ability::plain( get_post_meta( $post->ID, '_wp_attachment_image_alt', true ) ),
            'description' => $post->post_content,
            'mime_type' => sanitize_mime_type( $post->post_mime_type ), 'parent_id' => (int) $post->post_parent,
        );
    }

    public static function item( $post ) {
        $id = (int) $post->ID;
        $meta = wp_get_attachment_metadata( $id, true );
        $item = array( 'attachment_id' => $id ) + self::stored_fields( $post );
        $item['caption'] = Morawp_Directory_Ability::bounded_html( $item['caption'] );
        $item['description'] = Morawp_Directory_Ability::bounded_html( $item['description'] );
        $item['width'] = isset( $meta['width'] ) ? (int) $meta['width'] : null;
        $item['height'] = isset( $meta['height'] ) ? (int) $meta['height'] : null;
        $url = self::public_url( $post );
        if ( null !== $url ) {
            $item['public_url'] = $url;
        }
        return $item;
    }

    private static function public_url( $post ) {
        if ( 'inherit' !== $post->post_status || '' !== $post->post_password ) {
            return null;
        }
        if ( $post->post_parent ) {
            $parent = Morawp_Directory_Editorial::post( (int) $post->post_parent );
            if ( ! $parent || ! Morawp_Directory_Editorial::public_post( $parent ) ) {
                return null;
            }
        }
        $uploads = wp_get_upload_dir();
        $file = get_post_meta( $post->ID, '_wp_attached_file', true );
        if ( ! is_string( $file ) || ! self::relative( $file ) ) {
            return null;
        }
        $base = wp_parse_url( $uploads['baseurl'] );
        $home = wp_parse_url( home_url() );
        if ( ! $base || isset( $base['query'] ) || isset( $base['fragment'] ) || strcasecmp( $home['host'] ?? '', $base['host'] ?? '' ) !== 0
            || ( $home['port'] ?? null ) !== ( $base['port'] ?? null ) || ( $home['scheme'] ?? null ) !== ( $base['scheme'] ?? null ) ) {
            return null;
        }
        if ( ! self::contained( $uploads['basedir'] . '/' . $file, $uploads['basedir'] ) || ! is_file( $uploads['basedir'] . '/' . $file ) ) {
            return null;
        }
        return Morawp_Directory_Ability::http_url( trailingslashit( $uploads['baseurl'] ) . implode( '/', array_map( 'rawurlencode', explode( '/', $file ) ) ) );
    }

    public static function relative( $path ) {
        return '' !== $path && 0 === validate_file( $path ) && ! preg_match( '~[\\\\:%?#\x00-\x1f]|(?:^|/)\.{0,2}(?:/|$)~', $path );
    }

    public static function contained( $path, $base ) {
        $base_path = realpath( $base );
        if ( ! $base_path ) {
            return false;
        }
        $prefix = trailingslashit( wp_normalize_path( $base_path ) );
        $candidate = wp_normalize_path( $path );
        $configured = trailingslashit( wp_normalize_path( $base ) );
        if ( 0 !== strpos( $candidate, $configured ) || ! self::relative( substr( $candidate, strlen( $configured ) ) ) ) {
            return false;
        }
        while ( ! file_exists( $path ) && ! is_link( $path ) ) {
            $path = dirname( $path );
        }
        $resolved = realpath( $path );
        return $resolved && ( $resolved === $base_path || 0 === strpos( wp_normalize_path( $resolved ), $prefix ) );
    }

    public static function owned_files( $id ) {
        $uploads = wp_get_upload_dir();
        $base = $uploads['basedir'];
        $relative = get_post_meta( $id, '_wp_attached_file', true );
        $meta = wp_get_attachment_metadata( $id, true );
        $backups = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
        if ( ! $relative ) {
            return empty( $meta ) && empty( $backups );
        }
        if ( ! is_string( $relative ) || ! self::relative( $relative ) || ! self::contained( $base . '/' . $relative, $base ) ) {
            return false;
        }
        if ( ! empty( $meta['file'] ) && $meta['file'] !== $relative ) {
            return false;
        }
        $directory = dirname( $base . '/' . $relative );
        $files = array_merge( (array) ( $meta['sizes'] ?? array() ), (array) $backups );
        $files[] = array( 'file' => $meta['original_image'] ?? '' );
        $files[] = array( 'file' => $meta['thumb'] ?? '' );
        foreach ( $files as $file ) {
            $name = $file['file'] ?? '';
            if ( '' !== $name && ( ! is_string( $name ) || basename( $name ) !== $name || ! self::contained( $directory . '/' . $name, $base ) ) ) {
                return false;
            }
        }
        $native_url = wp_get_attachment_url( $id );
        $expected_url = trailingslashit( $uploads['baseurl'] ) . $relative;
        return get_attached_file( $id ) === $base . '/' . $relative && wp_parse_url( $native_url ) === wp_parse_url( $expected_url );
    }
}
