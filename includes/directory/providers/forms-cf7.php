<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Local pagination and positive projections shared by the Forms providers. */
final class Morawp_Directory_Forms {
    public static function missing() {
        return Morawp_Directory_Ability::error( 'morawp_object_not_found', __( 'The requested form or entry is unavailable.', 'mora-ai' ), 404 );
    }

    public static function posts( $type, $offset, $number, $scope = array() ) {
        return get_posts( $scope + array(
            'post_type' => $type, 'post_status' => array( 'publish', 'private', 'draft', 'pending' ),
            'offset' => $offset, 'posts_per_page' => $number, 'orderby' => 'ID', 'order' => 'ASC',
            'update_post_term_cache' => false, 'no_found_rows' => true,
        ) );
    }

    public static function title( $id, $title ) {
        return array( 'form_id' => (int) $id, 'title' => self::literal( $title ) ?? '' );
    }

    public static function fields( $args, $scope, $fields ) {
        $page = Morawp_Directory_Ability::page(
            $args,
            $scope,
            static fn( $offset, $number ) => array_slice( $fields, $offset, $number ),
            static fn( $field ) => $field
        );
        return is_wp_error( $page ) ? $page : $page + array( 'form_id' => $args['form_id'] );
    }

    // Text in a form definition or answer can itself contain a stored URL or
    // path. Only return literal text, and check again after normalizing markup
    // and HTML entities. A list of answers never includes structured objects.
    public static function literal( $value ) {
        if ( ! is_scalar( $value ) || strlen( (string) $value ) > 8000 ) {
            return null;
        }
        $value = (string) $value;
        $decoded = html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        if ( preg_match( '~[/\\\\]|(?:[a-z][a-z0-9+.-]*:|www\.)\S|(?:^|\s)[a-z0-9.-]+\.[a-z]{2,}(?=\s|$|[?#])|[\[\]]~i', rawurldecode( $decoded ) ) ) {
            return null;
        }
        return Morawp_Directory_Ability::plain( $decoded );
    }

    public static function field( $id, $label, $type, $required, $choices = array() ) {
        $items = array();
        foreach ( array_slice( $choices, 0, 100 ) as $choice ) {
            $text = self::literal( $choice['label'] ?? null );
            $value = self::literal( $choice['value'] ?? null );
            if ( null !== $text && null !== $value ) {
                $items[] = array( 'label' => $text, 'value' => $value );
            }
        }
        return array( 'field_id' => (string) $id, 'label' => self::literal( $label ) ?? '',
            'type' => $type, 'required' => (bool) $required, 'choices' => $items );
    }

    public static function answers( $fields, $read ) {
        $answers = array();
        foreach ( array_slice( $fields, 0, 500 ) as $field ) {
            $value = $read( $field['field_id'] );
            if ( is_array( $value ) && array_values( $value ) !== $value ) {
                continue;
            }
            $values = array();
            foreach ( array_slice( (array) $value, 0, 50 ) as $part ) {
                $literal = is_bool( $part ) || is_int( $part ) || ( is_float( $part ) && is_finite( $part ) ) ? $part : self::literal( $part );
                if ( null !== $literal ) {
                    $values[] = $literal;
                }
            }
            if ( $values ) {
                $answers[] = array( 'field_id' => $field['field_id'], 'values' => $values );
            }
        }
        return $answers;
    }

    public static function entries( $args, $scope, $fetch, $project ) {
        foreach ( array( 'date_from', 'date_to' ) as $key ) {
            if ( isset( $args[ $key ] ) && null === self::date( $args[ $key ], 'Y-m-d' ) ) {
                return Morawp_Directory_Ability::invalid();
            }
        }
        $from = $args['date_from'] ?? '0000-00-00';
        $to = $args['date_to'] ?? '9999-12-31';
        if ( $from > $to ) {
            return Morawp_Directory_Ability::invalid();
        }
        return Morawp_Directory_Ability::page( $args, $scope, $fetch, static function ( $row ) use ( $project, $from, $to, $args ) {
            $item = $project( $row );
            $date = substr( $item['created_at'] ?? '', 0, 10 );
            if ( ! $item || ( '' !== $date && ( $date < $from || $date > $to ) )
                || ( '' === $date && ( isset( $args['date_from'] ) || isset( $args['date_to'] ) ) ) ) {
                return null;
            }
            return $item;
        } );
    }

    private static function date( $value, $format, $utc = false ) {
        if ( false !== strpos( $value, chr( 0 ) ) ) {
            return null;
        }
        $zone = $utc ? new DateTimeZone( 'UTC' ) : wp_timezone();
        $date = DateTimeImmutable::createFromFormat( '!' . $format, $value, $zone );
        return $date && $date->format( $format ) === $value ? $date->setTimezone( wp_timezone() ) : null;
    }

    public static function summary( $id, $form_id, $date, $status, $utc = false ) {
        $created = self::date( (string) $date, 'Y-m-d H:i:s', $utc );
        return array( 'entry_id' => (int) $id, 'form_id' => (int) $form_id,
            'created_at' => $created ? $created->format( DATE_ATOM ) : null, 'status' => $status );
    }

    public static function mutation( $args, $changed ) {
        return array( 'dry_run' => $args['dry_run'], 'changed' => $changed,
            'form_id' => $args['form_id'], 'entry_id' => $args['entry_id'] );
    }
}

final class Morawp_Directory_CF7 {
    public static function form( $id ) {
        $post = get_post( $id );
        if ( ! $post || 'wpcf7_contact_form' !== $post->post_type || (int) $post->ID !== $id
            || ! current_user_can( 'wpcf7_read_contact_forms' ) || ! current_user_can( 'wpcf7_read_contact_form', $id ) ) {
            return null;
        }
        return $post;
    }

    public static function listing( $args ) {
        if ( ! current_user_can( 'wpcf7_read_contact_forms' ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        return Morawp_Directory_Ability::page( $args, 'cf7-forms',
            static fn( $offset, $number ) => Morawp_Directory_Forms::posts( 'wpcf7_contact_form', $offset, $number ),
            static function ( $row ) {
                $form = self::form( (int) $row->ID );
                return $form ? Morawp_Directory_Forms::title( $form->ID, $form->post_title ) : null;
            }
        );
    }

    public static function definitions( $id ) {
        $form = WPCF7_ContactForm::get_instance( $id );
        $fields = array();
        if ( ! $form || (int) $form->id() !== $id ) {
            return $fields;
        }
        $types = array( 'text', 'email', 'url', 'tel', 'number', 'range', 'date', 'textarea', 'select', 'checkbox', 'radio', 'acceptance', 'quiz' );
        $tags = $form->scan_form_tags();
        $names = array_count_values( array_column( $tags, 'name' ) );
        foreach ( $tags as $tag ) {
            if ( 1 !== ( $names[ $tag->name ] ?? 0 ) || ! in_array( $tag->basetype, $types, true ) || ! preg_match( '/\A[a-zA-Z][a-zA-Z0-9_.:-]{0,127}\z/D', $tag->name ) ) {
                continue;
            }
            $choices = array();
            if ( in_array( $tag->basetype, array( 'select', 'checkbox', 'radio' ), true ) ) {
                // CF7 displays and stores the pre-pipe values; the other side
                // can contain mail routing destinations.
                foreach ( (array) $tag->values as $value ) {
                    $choices[] = array( 'label' => $value, 'value' => $value );
                }
            }
            $fields[] = Morawp_Directory_Forms::field( $tag->name, $tag->name, $tag->basetype, $tag->is_required() || 'radio' === $tag->basetype, $choices );
        }
        return $fields;
    }

    public static function fields( $args ) {
        return self::form( $args['form_id'] )
            ? Morawp_Directory_Forms::fields( $args, 'cf7-fields', self::definitions( $args['form_id'] ) )
            : Morawp_Directory_Forms::missing();
    }
}

final class Morawp_Directory_Flamingo {
    private static function channel( $form ) {
        $meta = get_post_meta( $form->ID, '_flamingo', true );
        $channel = ! empty( $meta['channel'] ) ? get_term( (int) $meta['channel'], Flamingo_Inbound_Message::channel_taxonomy ) : null;
        if ( ! $channel || is_wp_error( $channel ) || 'contact-form-7' === $channel->slug ) {
            return null;
        }

        // Include inactive forms in the ownership check. An incomplete scan
        // cannot establish that an older channel belongs to just one form.
        $number = 100;
        for ( $offset = 0; $offset < Morawp_Directory_Ability::MAX_SCAN; $offset += $number ) {
            $batch = Morawp_Directory_Forms::posts( 'wpcf7_contact_form', $offset, $number, array(
                'post_status' => array_values( get_post_stati() ),
            ) );
            foreach ( $batch as $candidate ) {
                if ( (int) $candidate->ID === (int) $form->ID ) {
                    continue;
                }
                $meta = get_post_meta( $candidate->ID, '_flamingo', true );
                if ( $candidate->post_name === $channel->slug || (int) ( $meta['channel'] ?? 0 ) === (int) $channel->term_id ) {
                    return null;
                }
            }
            if ( count( $batch ) < $number ) {
                return $channel;
            }
        }
        return null;
    }

    private static function owns( $post, $channel ) {
        if ( ! $post || Flamingo_Inbound_Message::post_type !== $post->post_type
            || ! in_array( $post->post_status, array( 'publish', 'flamingo-spam', 'trash' ), true ) ) {
            return false;
        }
        $channels = wp_get_object_terms( $post->ID, Flamingo_Inbound_Message::channel_taxonomy, array( 'fields' => 'ids' ) );
        return is_array( $channels ) && array( (int) $channel->term_id ) === array_map( 'intval', $channels );
    }

    private static function summary( $post, $form_id ) {
        return Morawp_Directory_Forms::summary( $post->ID, $form_id, $post->post_date, $post->post_status );
    }

    private static function answers( $post, $fields ) {
        return Morawp_Directory_Forms::answers( $fields, static fn( $id ) => metadata_exists( 'post', $post->ID, '_field_' . $id )
            ? get_post_meta( $post->ID, '_field_' . $id, true ) : null );
    }

    public static function listing( $args ) {
        if ( ! current_user_can( 'flamingo_edit_inbound_messages' ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $form = Morawp_Directory_CF7::form( $args['form_id'] );
        $channel = $form ? self::channel( $form ) : null;
        if ( ! $channel ) {
            return Morawp_Directory_Forms::missing();
        }
        return Morawp_Directory_Forms::entries( $args, 'flamingo-entries',
            static fn( $offset, $number ) => Morawp_Directory_Forms::posts( Flamingo_Inbound_Message::post_type, $offset, $number, array(
                'post_status' => array( 'publish', 'flamingo-spam', 'trash' ),
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Flamingo channels use this indexed term relation; results are bounded and query-cached.
                'tax_query' => array( array( 'taxonomy' => Flamingo_Inbound_Message::channel_taxonomy, 'field' => 'term_id',
                    'terms' => array( (int) $channel->term_id ), 'include_children' => false ) ),
            ) ),
            static fn( $post ) => self::owns( $post, $channel ) && current_user_can( 'flamingo_edit_inbound_message', (int) $post->ID )
                ? self::summary( $post, $args['form_id'] ) : null
        );
    }

    public static function get( $args ) {
        $form = Morawp_Directory_CF7::form( $args['form_id'] );
        $channel = $form ? self::channel( $form ) : null;
        $post = get_post( $args['entry_id'] );
        if ( ! $channel || ! self::owns( $post, $channel ) ) {
            return Morawp_Directory_Forms::missing();
        }
        if ( ! current_user_can( 'flamingo_edit_inbound_message', $args['entry_id'] ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        return array( 'item' => self::summary( $post, $args['form_id'] ) + array(
            'answers' => self::answers( $post, Morawp_Directory_CF7::definitions( $args['form_id'] ) ),
        ) );
    }
}

return static function () {
    if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
        return array();
    }
    $handlers = array(
        'morawp/forms-cf7-list-forms' => array( Morawp_Directory_CF7::class, 'listing' ),
        'morawp/forms-cf7-list-form-fields' => array( Morawp_Directory_CF7::class, 'fields' ),
    );
    if ( class_exists( 'Flamingo_Inbound_Message' ) ) {
        $handlers += array(
            'morawp/forms-flamingo-list-entry-summaries' => array( Morawp_Directory_Flamingo::class, 'listing' ),
            'morawp/forms-flamingo-get-entry-answers' => array( Morawp_Directory_Flamingo::class, 'get' ),
        );
    }
    return $handlers;
};
