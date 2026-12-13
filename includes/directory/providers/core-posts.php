<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/editorial.php';

final class Morawp_Directory_Core_Posts {
    public static function listing( $args ) {
        $type = Morawp_Directory_Editorial::type( $args['post_type'] );
        $status = $args['status'] ?? 'publish';
        if ( ! $type || ( 'publish' !== $status && ! current_user_can( $type->cap->edit_posts ) ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $search = isset( $args['search'] ) ? trim( Morawp_Directory_Ability::plain( $args['search'] ) ) : null;
        if ( '' === $search ) {
            return Morawp_Directory_Ability::invalid();
        }
        return Morawp_Directory_Ability::page( $args, 'editorial-posts', static function ( $offset, $number ) use ( $type, $status, $search ) {
            $query = array(
                'post_type' => $type->name, 'post_status' => $status, 'offset' => $offset,
                'posts_per_page' => $number, 'orderby' => 'ID', 'order' => 'ASC', 'no_found_rows' => true,
                'ignore_sticky_posts' => true,
            );
            if ( null !== $search ) {
                $query += array( 's' => $search, 'sentence' => true, 'search_columns' => array( 'post_title', 'post_content', 'post_excerpt' ) );
            }
            return ( new WP_Query( $query ) )->posts;
        }, static function ( $record ) use ( $search, $type, $status ) {
            $post = Morawp_Directory_Editorial::post( $record->ID, 'read_post', null !== $search );
            if ( ! $post || $post->post_type !== $type->name || $post->post_status !== $status ) {
                return null;
            }
            $item = self::project( $post );
            if ( null !== $search ) {
                $body = Morawp_Directory_Ability::plain( substr( $post->post_content, 0, 48000 ) );
                $pos = stripos( $body, $search );
                $item['snippet'] = wp_check_invalid_utf8( substr( $body, false === $pos ? 0 : max( 0, $pos - 60 ), 240 ), true );
            }
            return $item;
        } );
    }

    public static function get( $args ) {
        $post = Morawp_Directory_Editorial::post( $args['post_id'], 'read_post', true );
        return $post ? array( 'item' => self::project( $post, true ) ) : Morawp_Directory_Ability::missing();
    }

    private static function project( $post, $full = false ) {
        $id = (int) $post->ID;
        $parent = (int) $post->post_parent;
        $image = (int) get_post_thumbnail_id( $id );
        $item = array(
            'post_id' => $id, 'post_type' => $post->post_type, 'title' => Morawp_Directory_Ability::plain( $post->post_title ),
            'status' => $post->post_status, 'date' => Morawp_Directory_Editorial::local_date( $post->post_date ), 'slug' => $post->post_name,
            'parent' => $parent && Morawp_Directory_Editorial::post( $parent ) ? $parent : 0,
            'menu_order' => (int) $post->menu_order, 'category_ids' => self::term_ids( $id, 'category' ),
            'tag_ids' => self::term_ids( $id, 'post_tag' ), 'featured_image_id' => $image && Morawp_Directory_Editorial::image( $image ) ? $image : 0,
            'comment_status' => $post->comment_status,
        );
        if ( $full ) {
            $item = self::bound_body( $item + self::stored_body( $post ) );
        }
        return $item;
    }

    private static function stored_body( $post ) {
        return array( 'content' => $post->post_content, 'excerpt' => $post->post_excerpt );
    }

    private static function bound_body( $item ) {
        $item['content'] = Morawp_Directory_Ability::bounded_html( $item['content'], 300000 );
        $item['excerpt'] = Morawp_Directory_Ability::bounded_html( $item['excerpt'] );
        return $item;
    }

    private static function term_ids( $id, $taxonomy ) {
        $terms = get_the_terms( $id, $taxonomy );
        $ids = is_array( $terms ) ? array_map( 'intval', wp_list_pluck( $terms, 'term_id' ) ) : array();
        sort( $ids, SORT_NUMERIC );
        return array_slice( $ids, 0, 100 );
    }

    public static function save( $args ) {
        $id = $args['post_id'] ?? 0;
        $post = $id ? Morawp_Directory_Editorial::post( $id, 'edit_post' ) : null;
        $name = $id ? ( $post->post_type ?? '' ) : $args['post_type'];
        $type = in_array( $name, array( 'post', 'page' ), true ) ? Morawp_Directory_Editorial::type( $name ) : null;
        if ( ! $type || ( ! $id && ( ! current_user_can( $type->cap->create_posts ) || ! current_user_can( $type->cap->edit_posts ) ) ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $stored_image = $post ? Morawp_Directory_Editorial::raw_thumbnail_id( $id ) : 0;
        $next_status = $args['status'] ?? ( $post->post_status ?? 'draft' );
        $exposing = $post && in_array( $next_status, array( 'publish', 'future', 'private' ), true )
            && ( $next_status !== $post->post_status || isset( $args['date'] ) );
        $publishing = in_array( $next_status, array( 'publish', 'future' ), true )
            && ( ! $post || ( $exposing && '' === $post->post_password && 'publish' !== $post->post_status ) );
        $publishing_parent_id = $publishing ? $id : 0;
        $exposure_snapshot = null;
        if ( $post ) {
            if ( self::schedule_blocks_update( $next_status, $post->post_status, $post->post_date_gmt ) ) {
                return self::schedule_conflict();
            }
            if ( ( $next_status !== $post->post_status || isset( $args['date'] ) ) && Morawp_Directory_Editorial::site_post( $id ) ) {
                return Morawp_Directory_Ability::conflict();
            }
            if ( $exposing ) {
                $row = self::stored_row( $id );
                $exposure_snapshot = $row ? self::exposure_fields( $row ) : null;
                $stored_image = (int) ( $exposure_snapshot['thumbnail'] ?? 0 );
                if ( ! $exposure_snapshot || $post->post_content !== $exposure_snapshot['post_content']
                    || $post->post_excerpt !== $exposure_snapshot['post_excerpt'] || $post->post_status !== $exposure_snapshot['post_status']
                    || $post->post_password !== $exposure_snapshot['post_password'] || $post->post_type !== $exposure_snapshot['post_type']
                    || ! Morawp_Directory_Editorial::stored_body_allowed( $post )
                    || ( $stored_image && ! Morawp_Directory_Editorial::image( $stored_image, $publishing_parent_id ) ) ) {
                    return Morawp_Directory_Editorial::exposure_conflict();
                }
            }
            if ( ! Morawp_Directory_Editorial::post( $id, 'edit_post', true ) ) {
                return Morawp_Directory_Ability::forbidden();
            }
        }
        $before = $post ? self::project( $post ) + self::stored_body( $post ) : array(
            'post_id' => 0, 'post_type' => $type->name, 'title' => '', 'status' => 'draft', 'date' => null, 'slug' => '',
            'parent' => 0, 'menu_order' => 0, 'category_ids' => array(), 'tag_ids' => array(), 'featured_image_id' => 0,
            'comment_status' => get_default_comment_status( $type->name ), 'content' => '', 'excerpt' => '',
        );
        $item = $before;
        $changes = array();
        foreach ( array( 'title' => 'post_title', 'content' => 'post_content', 'excerpt' => 'post_excerpt', 'slug' => 'post_name', 'status' => 'post_status',
            'parent' => 'post_parent', 'menu_order' => 'menu_order', 'comment_status' => 'comment_status' ) as $key => $native ) {
            if ( ! array_key_exists( $key, $args ) ) {
                continue;
            }
            $value = $args[ $key ];
            if ( 'title' === $key ) {
                $value = Morawp_Directory_Ability::plain( $value );
            } elseif ( 'content' === $key || 'excerpt' === $key ) {
                $value = Morawp_Directory_Editorial::content( $value );
                if ( is_wp_error( $value ) ) {
                    return $value;
                }
            } elseif ( 'slug' === $key ) {
                $value = sanitize_title( Morawp_Directory_Ability::plain( $value ) );
            }
            if ( '' === $value && in_array( $key, array( 'title', 'slug' ), true ) ) {
                return Morawp_Directory_Ability::invalid();
            }
            $item[ $key ] = $changes[ $native ] = $value;
        }
        if ( in_array( $item['status'], array( 'publish', 'future', 'private' ), true ) && ! current_user_can( $type->cap->publish_posts ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        if ( ! in_array( $item['status'], array( 'draft', 'pending', 'publish', 'future', 'private' ), true ) ) {
            return Morawp_Directory_Ability::invalid();
        }
        $date = isset( $args['date'] ) ? Morawp_Directory_Editorial::date( $args['date'] ) : null;
        if ( isset( $args['date'] ) && ! $date ) {
            return Morawp_Directory_Ability::invalid();
        }
        if ( $date ) {
            // Core otherwise clears an explicit date when updating an undated draft.
            $changes['edit_date'] = true;
            $changes['post_date'] = $date->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
            $changes['post_date_gmt'] = $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
            foreach ( array( $changes['post_date'], $changes['post_date_gmt'] ) as $native_date ) {
                if ( ! preg_match( '/\A(?!0000)\d{4}-/', $native_date ) ) {
                    return Morawp_Directory_Ability::invalid();
                }
            }
            $item['date'] = Morawp_Directory_Editorial::local_date( $changes['post_date'] );
        }
        if ( 'future' === ( $post->post_status ?? null ) && 'publish' === $item['status'] && ! $date ) {
            return Morawp_Directory_Ability::invalid();
        }
        if ( 'future' === $item['status'] || 'publish' === $item['status'] ) {
            $saved_gmt = $post ? get_post_datetime( $post, 'date', 'gmt' ) : false;
            $schedule_date = $date ?: $saved_gmt;
            $timestamp = $schedule_date ? $schedule_date->getTimestamp() : ( $post ? (int) get_post_timestamp( $post ) : time() );
            // Core treats a publish date at least one minute ahead as a scheduled post.
            if ( 'future' === $item['status'] ? self::schedule_due( gmdate( 'Y-m-d H:i:s', $timestamp ) ) : $timestamp >= time() + MINUTE_IN_SECONDS ) {
                return Morawp_Directory_Ability::invalid();
            }
        }
        if ( ! empty( $args['parent'] ) ) {
            $parent = Morawp_Directory_Editorial::post( $args['parent'], 'edit_post' );
            if ( 'page' !== $type->name || ! $type->hierarchical || ! $parent || $parent->post_type !== $type->name || ( $id && ( $id === (int) $parent->ID || in_array( $id, get_post_ancestors( $parent ), true ) ) ) ) {
                return Morawp_Directory_Ability::invalid();
            }
        }
        if ( isset( $args['featured_image_id'] ) ) {
            $image = $args['featured_image_id'];
            if ( $image && ! Morawp_Directory_Editorial::image( $image, $publishing_parent_id ) ) {
                return Morawp_Directory_Ability::forbidden();
            }
            $before['featured_image_id'] = $stored_image;
            $item['featured_image_id'] = $image;
        } elseif ( $publishing ) {
            $item['featured_image_id'] = $stored_image;
        }
        $term_changes = array();
        foreach ( array( 'category_ids' => 'category', 'tag_ids' => 'post_tag' ) as $key => $taxonomy ) {
            if ( ! isset( $args[ $key ] ) ) {
                continue;
            }
            $object = get_taxonomy( $taxonomy );
            if ( ! is_object_in_taxonomy( $type->name, $taxonomy ) || ! $object || ! current_user_can( $object->cap->assign_terms ) ) {
                return Morawp_Directory_Ability::forbidden();
            }
            foreach ( $args[ $key ] as $term_id ) {
                if ( ! Morawp_Directory_Editorial::term( $term_id, $taxonomy ) ) {
                    return Morawp_Directory_Ability::invalid();
                }
            }
            $ids = $args[ $key ];
            sort( $ids, SORT_NUMERIC );
            if ( 'category' === $taxonomy && 'post' === $type->name && ! $ids ) {
                $default = (int) get_option( 'default_category' );
                if ( $default ) {
                    $ids = array( $default );
                }
            }
            $item[ $key ] = $term_changes[ $taxonomy ] = $ids;
        }
        if ( ! $id || $before !== $item ) {
            $item['slug'] = Morawp_Directory_Editorial::preview_post_slug( $item['slug'], $item['title'], $id, array(
                'status' => $item['status'], 'post_type' => $type->name,
                'parent' => $changes['post_parent'] ?? (int) ( $post->post_parent ?? 0 ),
            ) );
        }
        $changed = ! $id || $before !== $item;
        if ( $args['dry_run'] || ! $changed ) {
            $preview = self::bound_body( $item );
            if ( $args['dry_run'] ) {
                $preview = array_intersect_key( $item, $args, array( 'content' => true, 'excerpt' => true ) ) + $preview;
            }
            return array( 'dry_run' => $args['dry_run'], 'changed' => $changed, 'item' => $preview );
        }
        $result = Morawp_Directory_Ability::without_trashed_slug_reclamation( static function () use ( $id, $changes, $type, $before, $item, $exposure_snapshot, $publishing_parent_id ) {
            return $id
                ? self::update_post( $changes, $item, $before['status'], $exposure_snapshot, $publishing_parent_id )
                : wp_insert_post( wp_slash( $changes + array( 'post_type' => $type->name, 'post_status' => $item['status'] ) ), true );
        } );
        if ( is_wp_error( $result ) && 'morawp_ability_conflict' === $result->get_error_code() ) {
            return $result;
        }
        if ( is_wp_error( $result ) || ! $result ) {
            return Morawp_Directory_Ability::indeterminate();
        }
        foreach ( $term_changes as $taxonomy => $ids ) {
            if ( is_wp_error( wp_set_object_terms( $result, $ids, $taxonomy ) ) ) {
                return Morawp_Directory_Ability::indeterminate();
            }
        }
        if ( isset( $args['featured_image_id'] ) ) {
            if ( $item['featured_image_id'] ) {
                set_post_thumbnail( $result, $item['featured_image_id'] );
            } else {
                delete_post_thumbnail( $result );
            }
        }
        $readback = Morawp_Directory_Editorial::post( $result, 'edit_post', true );
        if ( ! $readback ) {
            return Morawp_Directory_Ability::indeterminate();
        }
        $saved = self::project( $readback ) + self::stored_body( $readback );
        if ( $publishing || isset( $args['featured_image_id'] ) ) {
            $saved['featured_image_id'] = Morawp_Directory_Editorial::raw_thumbnail_id( $result );
            if ( $saved['featured_image_id'] !== $item['featured_image_id'] ) {
                return Morawp_Directory_Ability::indeterminate();
            }
        }
        foreach ( array_intersect_key( $item, $args ) as $field => $value ) {
            if ( 'slug' !== $field && $saved[ $field ] !== $value ) {
                return Morawp_Directory_Ability::indeterminate();
            }
        }
        return array( 'dry_run' => false, 'changed' => true, 'item' => self::bound_body( $saved ) );
    }

    private static function stored_row( $id ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the post and its raw thumbnail together, bypassing both Core caches.
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT p.*, (SELECT m.meta_value FROM %i AS m WHERE m.post_id = p.ID AND m.meta_key = %s ORDER BY m.meta_id LIMIT 1) AS thumbnail
             FROM %i AS p WHERE p.ID = %d',
            $wpdb->postmeta, '_thumbnail_id', $wpdb->posts, $id
        ), ARRAY_A );
        return '' === $wpdb->last_error ? $row : null;
    }

    private static function exposure_fields( $row ) {
        return array_intersect_key( $row, array_flip( array(
            'post_content', 'post_excerpt', 'post_status', 'post_password', 'post_type', 'post_date_gmt', 'thumbnail',
        ) ) );
    }

    private static function update_post( $changes, $item, $initial_status, $exposure_snapshot, $publishing_parent_id ) {
        $id = $item['post_id'];
        $save_token = wp_generate_uuid4();
        $veto = null;
        $conflict = false;
        $own_save = static function ( $postarr ) use ( $id, $save_token ) {
            return $id === (int) ( $postarr['ID'] ?? 0 ) && $save_token === ( $postarr['morawp_editorial_save'] ?? null );
        };
        $exposure_allowed = static function ( $fresh ) use ( $id, $item, $exposure_snapshot, $publishing_parent_id ) {
            return ! $exposure_snapshot || ( $fresh && self::exposure_unchanged( $id, $fresh, $exposure_snapshot, $publishing_parent_id, $item['featured_image_id'] ) );
        };
        $verify = static function ( $empty, $postarr ) use ( $own_save, $id, $item, $exposure_allowed, &$veto ) {
            if ( $empty || ! $own_save( $postarr ) ) {
                return $empty;
            }

            $fresh = self::stored_row( $id );
            if ( $fresh && self::schedule_blocks_update( $item['status'], $fresh['post_status'], $fresh['post_date_gmt'] ) ) {
                $veto = self::schedule_conflict();
            } elseif ( ! $fresh || ! $exposure_allowed( $fresh ) || ! self::schedule_allows_update( $postarr, $item['status'] ) ) {
                $veto = Morawp_Directory_Editorial::exposure_conflict();
            }
            return null !== $veto;
        };
        $guard_data = static function ( $data, $postarr, $original ) use ( $own_save, $id, $item, $changes, $initial_status, $exposure_allowed, $exposure_snapshot, &$conflict ) {
            if ( ! $own_save( $postarr ) ) {
                return $data;
            }

            $fresh = self::stored_row( $id );
            $status = $data['post_status'];
            $exposure_valid = $exposure_allowed( $fresh );
            $unsafe_schedule = 'future' === $status && ( 'future' !== $item['status'] || self::schedule_due( $data['post_date_gmt'] ) );
            $baseline_status = $initial_status;
            if ( $fresh ) {
                // On a tie the stored status wins, so a concurrent trash stays in the trash.
                if ( self::status_exposure( $fresh['post_status'] ) <= self::status_exposure( $baseline_status ) ) {
                    $baseline_status = $fresh['post_status'];
                }
                $data = self::merge_untouched_fields( $data, $original, $fresh, $changes );
                if ( $unsafe_schedule ) {
                    $data['post_date'] = $fresh['post_date'];
                    $data['post_date_gmt'] = $fresh['post_date_gmt'];
                }
                $unsafe_schedule = $unsafe_schedule || ( 'future' === $data['post_status'] && self::schedule_due( $data['post_date_gmt'] ) );
            }
            $unexpected_exposure = self::status_exposure( $status ) > self::status_exposure( $baseline_status )
                && ( $status !== $item['status'] || ! $exposure_snapshot || ! $exposure_valid || $unsafe_schedule );
            if ( $unexpected_exposure ) {
                $data['post_status'] = $baseline_status;
            }
            $conflict = $unexpected_exposure || $unsafe_schedule || ! $exposure_valid;
            return $data;
        };
        // The first filter can stop Core. The data guard runs last and keeps untouched fields as stored,
        // discarding other plugins' changes to those fields during Mora AI's own save.
        add_filter( 'wp_insert_post_empty_content', $verify, PHP_INT_MAX, 2 );
        add_filter( 'wp_insert_post_data', $guard_data, PHP_INT_MAX, 3 );
        try {
            $saved_post = wp_update_post( wp_slash( array( 'ID' => $id, 'morawp_editorial_save' => $save_token ) + $changes ), true );
        } finally {
            remove_filter( 'wp_insert_post_data', $guard_data, PHP_INT_MAX );
            remove_filter( 'wp_insert_post_empty_content', $verify, PHP_INT_MAX );
        }
        if ( $veto && is_wp_error( $saved_post ) && 'empty_content' === $saved_post->get_error_code() ) {
            return $veto;
        }
        return $conflict ? Morawp_Directory_Ability::indeterminate() : $saved_post;
    }

    private static function status_exposure( $status ) {
        $ranks = array( 'auto-draft' => 0, 'draft' => 0, 'pending' => 0, 'private' => 1, 'future' => 2, 'publish' => 3 );
        if ( isset( $ranks[ $status ] ) ) {
            return $ranks[ $status ];
        }
        $registered = get_post_status_object( $status );
        return ! empty( $registered->public ) ? $ranks['publish'] : ( ! empty( $registered->private ) ? $ranks['private'] : 0 );
    }

    private static function merge_untouched_fields( $data, $original, $fresh, $changes ) {
        $untouched = array_diff_key( array_intersect_key( $fresh, $data ), $changes, array(
            'ID' => true, 'thumbnail' => true, 'post_modified' => true, 'post_modified_gmt' => true,
        ) );
        if ( isset( $changes['post_parent'] ) || isset( $changes['post_status'] )
            || wp_unslash( $original['post_name'] ) === $fresh['post_name'] ) {
            // Core may have chosen a unique slug for the destination parent or status.
            unset( $untouched['post_name'] );
        }
        if ( '' === $original['post_date_gmt'] && in_array( $fresh['post_date_gmt'], array( '', '0000-00-00 00:00:00' ), true )
            && ( in_array( $data['post_status'], array( 'draft', 'pending' ), true )
                || ( $original['post_status'] === $data['post_status'] && in_array( $data['post_status'], array( 'publish', 'private' ), true ) ) ) ) {
            // Core refreshes the local date on undated drafts and supplies a date when publishing them.
            unset( $untouched['post_date'], $untouched['post_date_gmt'] );
        }
        return wp_slash( $untouched ) + $data;
    }

    private static function schedule_blocks_update( $requested_status, $stored_status, $stored_gmt ) {
        return 'future' === $stored_status && ! in_array( $requested_status, array( 'draft', 'pending' ), true )
            && self::schedule_due( $stored_gmt );
    }

    private static function schedule_conflict() {
        return Morawp_Directory_Ability::error( 'morawp_ability_conflict',
            __( 'This post is about to publish on its schedule. Move it to draft first, then edit or publish it.', 'mora-ai' ), 409 );
    }

    private static function schedule_allows_update( $postarr, $requested_status ) {
        if ( 'publish' === $requested_status ) {
            return true;
        }
        if ( 'publish' === $postarr['post_status'] ) {
            return false;
        }
        if ( 'future' !== $postarr['post_status'] ) {
            return true;
        }

        $gmt = $postarr['post_date_gmt'];
        if ( '' === $gmt || '0000-00-00 00:00:00' === $gmt ) {
            $local = wp_resolve_post_date( $postarr['post_date'], $gmt );
            $gmt = $local ? get_gmt_from_date( $local ) : '';
        }
        return ! self::schedule_due( $gmt );
    }

    private static function schedule_due( $gmt ) {
        // Allow time for Core to finish the write and normalize the status after our veto runs.
        $timestamp = strtotime( $gmt . ' UTC' );
        return false === $timestamp || $timestamp <= time() + 5 * MINUTE_IN_SECONDS;
    }

    private static function exposure_unchanged( $id, $fresh, $snapshot, $publishing_parent_id, $featured_image_id ) {
        if ( $snapshot !== self::exposure_fields( $fresh ) || Morawp_Directory_Editorial::builder_document( (object) ( $fresh + array( 'ID' => $id ) ), true ) ) {
            return false;
        }
        foreach ( array_unique( array_filter( array( (int) $fresh['thumbnail'], $featured_image_id ) ) ) as $image ) {
            if ( ! Morawp_Directory_Editorial::image( $image, $publishing_parent_id, true ) ) {
                return false;
            }
        }
        return true;
    }

    public static function transition( $args, $type, $restore ) {
        $id = $args['post_id'];
        $post = Morawp_Directory_Editorial::post( $id, $restore ? 'edit_post' : 'delete_post' );
        if ( ! $post || $type !== $post->post_type ) {
            return Morawp_Directory_Ability::missing();
        }
        if ( Morawp_Directory_Editorial::site_post( $id ) || ( ! $restore && ( ! defined( 'EMPTY_TRASH_DAYS' ) || ! EMPTY_TRASH_DAYS
            || Morawp_Directory_Editorial::site_menu_item_for( $id, 'post_type' ) ) ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        $changed = $restore === ( 'trash' === $post->post_status );
        if ( $changed && $restore && ! Morawp_Directory_Editorial::stored_body_allowed( $post ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        $status = $changed ? ( $restore ? 'draft' : 'trash' ) : $post->post_status;
        if ( $changed && ! $args['dry_run'] ) {
            if ( $restore ) {
                // Keep Core's safe draft default for this exact restoration.
                $restore_as_draft = static function ( $selected, $post_id ) use ( $id ) {
                    return $id === (int) $post_id ? 'draft' : $selected;
                };
                add_filter( 'wp_untrash_post_status', $restore_as_draft, PHP_INT_MAX, 2 );
                try {
                    $result = Morawp_Directory_Ability::without_trashed_slug_reclamation( static fn() => wp_untrash_post( $id ) );
                } finally {
                    remove_filter( 'wp_untrash_post_status', $restore_as_draft, PHP_INT_MAX );
                }
            } else {
                $result = Morawp_Directory_Ability::without_trashed_slug_reclamation( static fn() => wp_trash_post( $id ) );
            }
            if ( ! $result || get_post_status( $id ) !== $status ) {
                return Morawp_Directory_Ability::indeterminate();
            }
        }
        return array( 'dry_run' => $args['dry_run'], 'changed' => $changed, 'post_id' => $id, 'status' => $status );
    }

    public static function transition_custom( $args, $restore ) {
        $type = Morawp_Directory_Editorial::type( $args['post_type'] );
        return $type && ! $type->_builtin ? self::transition( $args, $type->name, $restore ) : Morawp_Directory_Ability::missing();
    }

    public static function revisions( $args ) {
        $post = Morawp_Directory_Editorial::post( $args['post_id'], 'edit_post', true );
        if ( ! $post ) {
            return Morawp_Directory_Ability::missing();
        }
        return Morawp_Directory_Ability::page( $args, 'editorial-revisions', static function ( $offset, $number ) use ( $post ) {
            return wp_get_post_revisions( $post->ID, array( 'offset' => $offset, 'posts_per_page' => $number, 'orderby' => 'ID', 'order' => 'DESC' ) );
        }, static function ( $revision ) use ( $post ) {
            return (int) $revision->post_parent === (int) $post->ID && ! wp_is_post_autosave( $revision )
                ? self::revision_item( $revision, false ) : null;
        } );
    }

    public static function revision( $args ) {
        $post = Morawp_Directory_Editorial::post( $args['post_id'], 'edit_post', true );
        $revision = $post ? wp_get_post_revision( $args['revision_id'] ) : null;
        return $revision && (int) $revision->post_parent === (int) $post->ID && ! wp_is_post_autosave( $revision )
            ? array( 'item' => self::revision_item( $revision, true ) ) : Morawp_Directory_Ability::missing();
    }

    private static function revision_item( $post, $full ) {
        $item = array( 'post_id' => (int) $post->post_parent, 'revision_id' => (int) $post->ID, 'date' => Morawp_Directory_Editorial::local_date( $post->post_date ) );
        if ( $full ) {
            $item += array( 'title' => Morawp_Directory_Ability::plain( $post->post_title ), 'content' => Morawp_Directory_Ability::bounded_html( $post->post_content, 300000 ),
                'excerpt' => Morawp_Directory_Ability::bounded_html( $post->post_excerpt ) );
        }
        return $item;
    }
}


return static function () {
    return array(
        'morawp/wordpress-core-list-editorial-posts' => array( Morawp_Directory_Core_Posts::class, 'listing' ),
        'morawp/wordpress-core-search-content' => array( Morawp_Directory_Core_Posts::class, 'listing' ),
        'morawp/wordpress-core-get-editorial-post' => array( Morawp_Directory_Core_Posts::class, 'get' ),
        'morawp/wordpress-core-create-editorial-post' => array( Morawp_Directory_Core_Posts::class, 'save' ),
        'morawp/wordpress-core-update-editorial-post' => array( Morawp_Directory_Core_Posts::class, 'save' ),
        'morawp/wordpress-core-trash-post' => static function ( $args ) { return Morawp_Directory_Core_Posts::transition( $args, 'post', false ); },
        'morawp/wordpress-core-restore-post' => static function ( $args ) { return Morawp_Directory_Core_Posts::transition( $args, 'post', true ); },
        'morawp/wordpress-core-trash-page' => static function ( $args ) { return Morawp_Directory_Core_Posts::transition( $args, 'page', false ); },
        'morawp/wordpress-core-restore-page' => static function ( $args ) { return Morawp_Directory_Core_Posts::transition( $args, 'page', true ); },
        'morawp/wordpress-core-trash-custom-post' => static function ( $args ) { return Morawp_Directory_Core_Posts::transition_custom( $args, false ); },
        'morawp/wordpress-core-restore-custom-post' => static function ( $args ) { return Morawp_Directory_Core_Posts::transition_custom( $args, true ); },
        'morawp/wordpress-core-list-editorial-revisions' => array( Morawp_Directory_Core_Posts::class, 'revisions' ),
        'morawp/wordpress-core-get-editorial-revision' => array( Morawp_Directory_Core_Posts::class, 'revision' ),
    );
};
