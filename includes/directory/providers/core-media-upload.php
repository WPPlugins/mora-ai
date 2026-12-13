<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/media.php';

final class Morawp_Directory_Core_Image_Upload {
    private const MIME_EXTENSIONS = array(
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'avif',
    );

    public static function supported_formats() {
        return array_keys( self::supported_extensions() );
    }

    private static function supported_extensions() {
        if ( ! function_exists( 'imagetypes' ) || ! function_exists( 'getimagesizefromstring' )
            || ! function_exists( 'imagecreatefromstring' ) ) {
            return array();
        }

        $gd_types = imagetypes();
        $allowed = get_allowed_mime_types();
        $formats = array();
        foreach ( self::MIME_EXTENSIONS as $mime => $extension ) {
            $format = substr( $mime, strlen( 'image/' ) );
            $flag = 'IMG_' . strtoupper( $extension );
            if ( defined( $flag ) && ( $gd_types & constant( $flag ) )
                && function_exists( 'imagecreatefrom' . $format ) && function_exists( 'image' . $format )
                && ( ! in_array( $format, array( 'png', 'webp', 'avif' ), true ) || function_exists( 'imagesavealpha' ) ) ) {
                $allowed_extension = self::allowed_extension( $mime, $extension, $allowed );
                if ( null !== $allowed_extension ) {
                    $formats[ $mime ] = $allowed_extension;
                }
            }
        }
        return $formats;
    }

    private static function allowed_extension( $mime, $preferred, $allowed ) {
        $alternatives = array( $preferred );
        foreach ( $allowed as $extensions => $allowed_mime ) {
            if ( $mime === $allowed_mime ) {
                $alternatives = array_merge( $alternatives, explode( '|', $extensions ) );
            }
        }
        foreach ( $alternatives as $extension ) {
            $extension = strtolower( $extension );
            if ( preg_match( '/^[a-z0-9]+$/D', $extension )
                && $mime === ( wp_check_filetype( 'image.' . $extension, $allowed )['type'] ?? '' ) ) {
                return $extension;
            }
        }
        return null;
    }

    public static function upload( $args ) {
        $parent_id = $args['parent_id'] ?? 0;
        if ( $parent_id && ! Morawp_Directory_Editorial::post( $parent_id, 'edit_post' ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $limit = min( 10 * 1024 * 1024, wp_max_upload_size() );
        if ( is_multisite() && ! get_site_option( 'upload_space_check_disabled' ) ) {
            $limit = min( $limit, get_upload_space_available() );
        }
        if ( $limit < 1 ) {
            return Morawp_Directory_Ability::invalid();
        }
        $encoded = $args['source']['base64'];
        $bytes = strlen( $encoded ) <= 4 * (int) ceil( $limit / 3 ) ? base64_decode( $encoded, true ) : false;
        if ( ! $bytes || strlen( $bytes ) > $limit ) {
            return Morawp_Directory_Ability::invalid();
        }
        $image = $bytes && function_exists( 'getimagesizefromstring' ) ? @getimagesizefromstring( $bytes ) : false;
        $mime = $image['mime'] ?? '';
        $extension = self::supported_extensions()[ $mime ] ?? null;
        if ( null === $extension || ( isset( $args['mime_type'] ) && $mime !== $args['mime_type'] )
            || ! self::validate_image( $bytes, $image ) ) {
            return Morawp_Directory_Ability::invalid();
        }
        $stem = pathinfo( sanitize_file_name( str_replace( array( '/', '\\' ), '-', Morawp_Directory_Ability::plain( $args['filename'] ) ) ), PATHINFO_FILENAME );
        if ( '' === $stem ) {
            return Morawp_Directory_Ability::invalid();
        }
        $name = sanitize_file_name( str_replace( '.', '-', $stem ) . '.' . $extension );
        if ( ( wp_check_filetype( $name, get_allowed_mime_types() )['type'] ?? '' ) !== $mime ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $fields = Morawp_Directory_Media::fields( $args );
        if ( is_wp_error( $fields ) ) {
            return $fields;
        }
        $bytes = self::reencode( $bytes, $mime, $limit );
        if ( is_wp_error( $bytes ) ) {
            return $bytes;
        }
        $fields += array(
            'title' => Morawp_Directory_Ability::plain( $stem ), 'caption' => '', 'alt_text' => '', 'description' => '',
        );
        $result = array(
            'dry_run' => $args['dry_run'], 'created' => false, 'detected_mime' => $mime,
            'bytes' => strlen( $bytes ), 'width' => $image[0], 'height' => $image[1],
            'item' => $fields + array(
                'attachment_id' => 0, 'mime_type' => $mime, 'width' => $image[0], 'height' => $image[1], 'parent_id' => $parent_id,
            ),
        );
        if ( $args['dry_run'] ) {
            return $result;
        }
        return self::insert_attachment( $name, $bytes, $result, $parent_id );
    }

    private static function validate_image( $bytes, $image ) {
        if ( $image[0] < 1 || $image[1] < 1 || $image[0] > 8192 || $image[1] > 8192 || $image[0] * $image[1] > 16000000
            || ! function_exists( 'imagecreatefromstring' ) ) {
            return false;
        }
        switch ( $image['mime'] ) {
            case 'image/gif':
                // Core's GD decoder reads only the first frame. Validate the
                // GIF block framing and refuse sequences it cannot validate.
                if ( 1 !== self::gif_frames( $bytes ) ) {
                    return false;
                }
                break;
            case 'image/webp':
                if ( strlen( $bytes ) < 20 || unpack( 'V', substr( $bytes, 4, 4 ) )[1] + 8 !== strlen( $bytes )
                    || ( 'VP8X' === substr( $bytes, 12, 4 ) && ( ord( $bytes[20] ?? "\0" ) & 2 ) ) ) {
                    return false;
                }
                break;
            case 'image/avif':
                if ( false !== strpos( substr( $bytes, 0, 64 ), 'avis' ) ) {
                    return false;
                }
                break;
            case 'image/png':
                if ( "IEND\xae\x42\x60\x82" !== substr( $bytes, -8 ) || false !== strpos( $bytes, 'acTL' ) ) {
                    return false;
                }
                break;
            case 'image/jpeg':
                if ( "\xff\xd9" !== substr( $bytes, -2 ) ) {
                    return false;
                }
        }
        return true;
    }

    private static function reencode( $bytes, $mime, $limit ) {
        wp_raise_memory_limit( 'image' );
        // Reject decoder warnings as well as outright failures, since GD can
        // return a partially decoded raster for a damaged input.
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Refuse rasters that GD partially decodes with a warning, then restore the previous handler.
        set_error_handler( static function () { throw new RuntimeException(); }, E_WARNING );
        try {
            $image = imagecreatefromstring( $bytes );
            if ( false === $image ) {
                return Morawp_Directory_Ability::invalid();
            }
            $format = substr( $mime, strlen( 'image/' ) );
            $encode = 'image' . $format;
            if ( ! function_exists( $encode ) ) {
                return Morawp_Directory_Ability::invalid();
            }

            if ( in_array( $format, array( 'png', 'webp', 'avif' ), true ) ) {
                imagesavealpha( $image, true );
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- This stream stays in memory.
            $stream = fopen( 'php://memory', 'w+b' );
            if ( false === $stream ) {
                return Morawp_Directory_Ability::conflict();
            }
            try {
                $encoded = $encode( $image, $stream );
                rewind( $stream );
                $clean = stream_get_contents( $stream, $limit + 1 );
            } finally {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the in-memory stream.
                fclose( $stream );
            }
        } catch ( RuntimeException $error ) {
            return Morawp_Directory_Ability::invalid();
        } finally {
            restore_error_handler();
        }
        $info = $encoded && is_string( $clean ) && strlen( $clean ) <= $limit ? getimagesizefromstring( $clean ) : false;
        return ( $info['mime'] ?? '' ) === $mime ? $clean : Morawp_Directory_Ability::invalid();
    }

    private static function gif_frames( $bytes ) {
        if ( strlen( $bytes ) < 14 ) {
            return 0;
        }
        $flags = ord( $bytes[10] );
        $offset = 13 + ( $flags & 128 ? 3 * ( 2 << ( $flags & 7 ) ) : 0 );
        $length = strlen( $bytes );
        $frames = 0;
        while ( $offset < $length ) {
            $type = ord( $bytes[ $offset++ ] );
            if ( 59 === $type ) {
                return $offset === $length ? $frames : 0;
            }
            if ( 44 === $type && $offset + 9 < $length ) {
                if ( ++$frames > 1 ) {
                    return $frames;
                }
                $flags = ord( $bytes[ $offset + 8 ] );
                $offset += 10 + ( $flags & 128 ? 3 * ( 2 << ( $flags & 7 ) ) : 0 );
            } elseif ( 33 === $type ) {
                ++$offset;
            } else {
                return 0;
            }
            while ( $offset < $length ) {
                $size = ord( $bytes[ $offset++ ] );
                if ( 0 === $size ) {
                    break;
                }
                $offset += $size;
            }
        }
        return 0;
    }

    private static function insert_attachment( $name, $bytes, $result, $parent_id ) {
        $uploads = wp_upload_dir( null, false, true );
        $base = $uploads['basedir'];
        if ( ! empty( $uploads['error'] ) || ! path_is_absolute( $base ) || 0 !== validate_file( $base ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        // The Core-configured root may be external and may not exist on first use.
        if ( ( ! is_dir( $base ) && ( is_link( $base ) || ! wp_mkdir_p( $base ) ) )
            || ! Morawp_Directory_Media::contained( $uploads['path'] . '/' . $name, $base ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        // Use the exact filtered destination checked above during the native upload.
        $use_checked_destination = static function () use ( $uploads ) { return $uploads; };
        add_filter( 'upload_dir', $use_checked_destination, PHP_INT_MAX );
        try {
            $uploaded = wp_upload_bits( $name, null, $bytes );
        } finally {
            remove_filter( 'upload_dir', $use_checked_destination, PHP_INT_MAX );
        }
        if ( ! empty( $uploaded['error'] ) || empty( $uploaded['file'] )
            || ! Morawp_Directory_Media::contained( $uploaded['file'], $uploads['basedir'] ) ) {
            return Morawp_Directory_Ability::indeterminate();
        }
        $file = $uploaded['file'];
        $fields = $result['item'];
        $id = Morawp_Directory_Ability::without_trashed_slug_reclamation( static fn() => wp_insert_attachment( wp_slash( array(
            'post_title' => $fields['title'], 'post_excerpt' => $fields['caption'], 'post_content' => $fields['description'],
            'post_mime_type' => $result['detected_mime'], 'post_status' => 'inherit',
        ) ), $file, $parent_id, true ) );
        if ( ! $id || is_wp_error( $id ) ) {
            wp_delete_file_from_directory( $file, $uploads['basedir'] );
            return Morawp_Directory_Ability::indeterminate();
        }
        if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
            // REST requests do not load the documented attachment metadata API.
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }
        wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
        if ( '' !== $fields['alt_text'] ) {
            update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $fields['alt_text'] ) );
        }
        $post = Morawp_Directory_Media::resolve( $id, 'edit_post' );
        $stored = $post ? Morawp_Directory_Media::stored_fields( $post ) : array();
        $verify = array_intersect_key( $fields, array_flip( array( 'title', 'caption', 'alt_text', 'description', 'mime_type', 'parent_id' ) ) );
        $item = ! array_diff_assoc( $verify, $stored ) ? Morawp_Directory_Media::item( $post ) : array();
        if ( empty( $item['width'] ) || empty( $item['height'] ) ) {
            if ( ! Morawp_Directory_Editorial::site_attachment( $id ) && Morawp_Directory_Media::owned_files( $id ) ) {
                wp_delete_attachment( $id, true );
            }
            return Morawp_Directory_Ability::indeterminate();
        }
        $result['created'] = true;
        $result['item'] = $item;
        return $result;
    }
}

return static function () {
    return Morawp_Directory_Core_Image_Upload::supported_formats()
        ? array( 'morawp/wordpress-core-upload-image' => array( Morawp_Directory_Core_Image_Upload::class, 'upload' ) )
        : array();
};
