<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/editorial.php';

final class Morawp_Directory_Core_Comments {
    private static function resolve( $id ) {
        $comment = get_comment( $id );
        if ( ! $comment || ! in_array( $comment->comment_type, array( '', 'comment' ), true )
            || ! current_user_can( 'edit_comment', $id ) || ! Morawp_Directory_Editorial::post( (int) $comment->comment_post_ID ) ) {
            return null;
        }
        return $comment;
    }

    private static function project( $comment ) {
        return array(
            'comment_id' => (int) $comment->comment_ID, 'post_id' => (int) $comment->comment_post_ID,
            'parent_id' => (int) $comment->comment_parent, 'author_display_name' => Morawp_Directory_Ability::plain( $comment->comment_author ),
            'date' => Morawp_Directory_Editorial::local_date( $comment->comment_date ),
            'status' => self::status( $comment->comment_approved ),
            'content' => Morawp_Directory_Ability::bounded_html( $comment->comment_content ),
        );
    }

    private static function status( $value ) {
        return array( '0' => 'hold', '1' => 'approved', 'spam' => 'spam', 'trash' => 'trash' )[ $value ] ?? null;
    }

    public static function listing( $args ) {
        if ( isset( $args['post_id'] ) && ! Morawp_Directory_Editorial::post( $args['post_id'] ) ) {
            return Morawp_Directory_Ability::missing();
        }
        return Morawp_Directory_Ability::page( $args, 'editorial-comments', static function ( $offset, $number ) use ( $args ) {
            $query = new class extends WP_Comment_Query {
                protected function get_search_sql( $search, $columns ) {
                    return parent::get_search_sql( $search, array( 'comment_content', 'comment_author' ) );
                }
            };
            $status = $args['status'] ?? 'approved';
            return $query->query( array(
                'post_id' => $args['post_id'] ?? 0, 'status' => 'approved' === $status ? 'approve' : $status,
                'type' => 'comment', 'search' => Morawp_Directory_Ability::plain( $args['search'] ?? '' ),
                'number' => $number, 'offset' => $offset, 'orderby' => 'comment_ID', 'order' => 'ASC',
                'update_comment_meta_cache' => false, 'no_found_rows' => true,
            ) );
        }, static function ( $comment ) use ( $args ) {
            $safe = self::resolve( (int) $comment->comment_ID );
            return $safe && ( ! isset( $args['post_id'] ) || $args['post_id'] === (int) $safe->comment_post_ID ) ? self::project( $safe ) : null;
        } );
    }

    public static function get( $args ) {
        $comment = self::resolve( $args['comment_id'] );
        return $comment ? array( 'item' => self::project( $comment ) ) : Morawp_Directory_Ability::missing();
    }

    public static function reply( $args ) {
        $parent = self::resolve( $args['comment_parent'] );
        $post = Morawp_Directory_Editorial::post( $args['post_id'] );
        $user = wp_get_current_user();
        if ( ! $parent || ! $post || $args['post_id'] !== (int) $parent->comment_post_ID || '1' !== (string) $parent->comment_approved
            || in_array( $post->post_status, array( 'draft', 'pending', 'trash' ), true ) || ! comments_open( $post->ID ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $content = self::comment_content( $args['content'] );
        if ( is_wp_error( $content ) || '' === trim( $content ) ) {
            return Morawp_Directory_Ability::invalid();
        }
        $data = array(
            'comment_post_ID' => $post->ID, 'comment_parent' => $parent->comment_ID, 'comment_type' => 'comment',
            'comment_author' => Morawp_Directory_Ability::plain( $user->display_name ), 'comment_author_email' => sanitize_email( $user->user_email ),
            'user_id' => $user->ID, 'comment_content' => $content,
            'comment_approved' => 1, 'comment_date' => current_time( 'mysql' ),
        );
        if ( $args['dry_run'] ) {
            return array( 'dry_run' => true, 'created' => false, 'item' => self::project( (object) ( $data + array( 'comment_ID' => 0 ) ) ) );
        }
        $id = wp_new_comment( wp_slash( $data ), true );
        $saved = $id && ! is_wp_error( $id ) ? self::resolve( $id ) : null;
        if ( ! $saved || $saved->comment_content !== $content ) {
            return Morawp_Directory_Ability::indeterminate();
        }
        return array( 'dry_run' => false, 'created' => true, 'item' => self::project( $saved ) );
    }

    public static function edit( $args ) {
        $comment = self::resolve( $args['comment_id'] );
        if ( ! $comment ) {
            return Morawp_Directory_Ability::missing();
        }
        $content = self::comment_content( $args['content'] );
        if ( is_wp_error( $content ) || '' === trim( $content ) ) {
            return Morawp_Directory_Ability::invalid();
        }
        $changed = $comment->comment_content !== $content;
        $item = self::project( $comment );
        if ( $args['dry_run'] ) {
            $item['content'] = $content;
        }
        if ( $changed && ! $args['dry_run'] ) {
            $updated = wp_update_comment( wp_slash( array( 'comment_ID' => $args['comment_id'], 'comment_content' => $content ) ), true );
            $saved = self::resolve( $args['comment_id'] );
            if ( is_wp_error( $updated ) || ! $saved || $saved->comment_content !== $content ) {
                return Morawp_Directory_Ability::indeterminate();
            }
            $item = self::project( $saved );
        }
        return array( 'dry_run' => $args['dry_run'], 'changed' => $changed, 'item' => $item );
    }

    private static function comment_content( $value ) {
        $clean = Morawp_Directory_Ability::inert_text( $value, 'pre_comment_content' );
        if ( is_wp_error( $clean ) ) {
            return $clean;
        }
        return balanceTags( convert_invalid_entities( wp_unslash( wp_rel_ugc( wp_slash( $clean ) ) ) ) );
    }

    public static function moderate( $args ) {
        $id = $args['comment_id'];
        $comment = self::resolve( $id );
        if ( ! $comment ) {
            return Morawp_Directory_Ability::missing();
        }
        $before = self::status( $comment->comment_approved );
        $action = $args['action'];
        $status = array( 'approve' => 'approved', 'unapprove' => 'hold', 'spam' => 'spam', 'trash' => 'trash' )[ $action ] ?? $before;
        if ( 'trash' === $action && ( ! defined( 'EMPTY_TRASH_DAYS' ) || ! EMPTY_TRASH_DAYS ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        if ( 'restore' === $action && in_array( $before, array( 'trash', 'spam' ), true ) ) {
            $status = self::status( get_comment_meta( $id, 'trash' === $before ? '_wp_trash_meta_status' : '_wp_spam_meta_status', true ) );
        }
        if ( null === $status ) {
            return Morawp_Directory_Ability::conflict();
        }
        $changed = $before !== $status;
        if ( $changed && ( 'approved' === $status || 'restore' === $action )
            && $comment->comment_content !== self::comment_content( $comment->comment_content ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        if ( $changed && ! $args['dry_run'] ) {
            switch ( $action ) {
                case 'restore':
                    $result = 'trash' === $before ? wp_untrash_comment( $id ) : wp_unspam_comment( $id );
                    break;
                case 'trash':
                    $result = wp_trash_comment( $id );
                    break;
                case 'spam':
                    $result = wp_spam_comment( $id );
                    break;
                default:
                    $result = wp_set_comment_status( $id, 'approve' === $action ? 'approve' : 'hold', true );
            }
            $saved = self::resolve( $id );
            if ( is_wp_error( $result ) || ! $result || ! $saved || self::status( $saved->comment_approved ) !== $status ) {
                return Morawp_Directory_Ability::indeterminate();
            }
        }
        return array( 'dry_run' => $args['dry_run'], 'changed' => $changed, 'comment_id' => $id, 'status' => $status );
    }
}

return static function () {
    return array(
        'morawp/wordpress-core-list-editorial-comments' => array( Morawp_Directory_Core_Comments::class, 'listing' ),
        'morawp/wordpress-core-get-editorial-comment' => array( Morawp_Directory_Core_Comments::class, 'get' ),
        'morawp/wordpress-core-reply-comment' => array( Morawp_Directory_Core_Comments::class, 'reply' ),
        'morawp/wordpress-core-edit-comment-content' => array( Morawp_Directory_Core_Comments::class, 'edit' ),
        'morawp/wordpress-core-moderate-comment' => array( Morawp_Directory_Core_Comments::class, 'moderate' ),
    );
};
