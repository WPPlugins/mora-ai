<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Morawp_Directory_Ninja_Forms {
    private static function form( $id ) {
        global $wpdb;
        // A Ninja model constructed with an unknown ID still reports that ID.
        // Verify the persisted form before using its settings or submissions.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Resolve one form against current Ninja Forms storage for authorization.
        return $wpdb->get_row( $wpdb->prepare( 'SELECT id, title FROM %i WHERE id = %d', $wpdb->prefix . 'nf3_forms', $id ) );
    }

    private static function can_view_form( $id = 0 ) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Ninja Forms owns the ninja_forms_admin_all_forms_capabilities filter.
        $capability = apply_filters( 'ninja_forms_admin_all_forms_capabilities', 'manage_options', $id );
        return is_string( $capability ) && '' !== $capability && current_user_can( $capability, $id );
    }

    public static function listing( $args ) {
        if ( ! self::can_view_form() ) {
            return Morawp_Directory_Ability::forbidden();
        }
        return Morawp_Directory_Ability::page( $args, 'ninja-forms', static function ( $offset, $number ) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read a bounded Ninja Forms list from current vendor storage.
            return $wpdb->get_results( $wpdb->prepare( 'SELECT id, title FROM %i ORDER BY id ASC LIMIT %d OFFSET %d', $wpdb->prefix . 'nf3_forms', $number, $offset ) );
        }, static fn( $row ) => self::can_view_form( (int) $row->id ) ? Morawp_Directory_Forms::title( $row->id, $row->title ) : null );
    }

    private static function definitions( $id ) {
        $types = array( 'textbox', 'textarea', 'email', 'phone', 'number', 'date', 'checkbox', 'listcheckbox', 'listradio',
            'listselect', 'listmultiselect', 'firstname', 'lastname', 'address', 'city', 'zip', 'liststate', 'listcountry', 'starrating' );
        $fields = array();
        foreach ( Ninja_Forms()->form( $id )->get_fields() as $field ) {
            $type = $field->get_setting( 'type' );
            if ( ! in_array( $type, $types, true ) || $field->get_id() < 1 ) {
                continue;
            }
            $choices = array();
            if ( in_array( $type, array( 'listcheckbox', 'listradio', 'listselect', 'listmultiselect', 'liststate', 'listcountry' ), true ) ) {
                foreach ( (array) $field->get_setting( 'options' ) as $option ) {
                    $choices[] = array( 'label' => $option['label'] ?? null, 'value' => $option['value'] ?? null );
                }
            }
            $fields[] = Morawp_Directory_Forms::field( $field->get_id(), $field->get_setting( 'label' ), $type,
                $field->get_setting( 'required' ), $choices );
        }
        return $fields;
    }

    public static function fields( $args ) {
        $id = $args['form_id'];
        return self::can_view_form( $id ) && self::form( $id )
            ? Morawp_Directory_Forms::fields( $args, 'ninja-fields', self::definitions( $id ) )
            : Morawp_Directory_Forms::missing();
    }

    private static function can_read_entries( $form_id, $entry_id = 0 ) {
        $request = new WP_REST_Request( 'GET', '/ninja-forms-submissions/submissions/get' );
        $request->set_param( 'form_ids', array( $form_id ) );
        if ( $entry_id ) {
            $request->set_param( 'entry_id', $entry_id );
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Ninja Forms owns the ninja_forms_api_allow_get_submissions filter.
        $allowed = apply_filters( 'ninja_forms_api_allow_get_submissions', current_user_can( 'manage_options' ), $request );
        return ! is_wp_error( $allowed ) && (bool) $allowed;
    }

    private static function can_trash( $form_id, $entry_id ) {
        $request = new WP_REST_Request( 'POST', '/ninja-forms-submissions/submissions/delete' );
        $request->set_param( 'form_ids', array( $form_id ) );
        $body = array( 'submissions' => array( array(
            'submissionRecordId' => (string) $entry_id, 'formId' => (string) $form_id, 'dataSource' => 'nf_post',
        ) ) );
        $request->set_param( 'submissions', $body['submissions'] );
        $request->set_body( wp_json_encode( $body ) );
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Ninja Forms owns the ninja_forms_api_allow_delete_submissions filter.
        $allowed = apply_filters( 'ninja_forms_api_allow_delete_submissions', current_user_can( 'manage_options' ), $request );
        return current_user_can( 'delete_post', $entry_id ) && ! is_wp_error( $allowed ) && (bool) $allowed;
    }

    private static function owns( $post, $form_id ) {
        return $post && 'nf_sub' === $post->post_type && in_array( $post->post_status, array( 'publish', 'trash' ), true )
            && (string) $form_id === (string) get_post_meta( $post->ID, '_form_id', true );
    }

    private static function summary( $post, $form_id ) {
        return Morawp_Directory_Forms::summary( $post->ID, $form_id, $post->post_date, $post->post_status );
    }

    private static function answers( $post, $fields ) {
        return Morawp_Directory_Forms::answers( $fields, static fn( $id ) => metadata_exists( 'post', $post->ID, '_field_' . $id )
            ? get_post_meta( $post->ID, '_field_' . $id, true ) : null );
    }

    public static function entries( $args ) {
        $form_id = $args['form_id'];
        if ( ! self::form( $form_id ) || ! self::can_read_entries( $form_id ) ) {
            return Morawp_Directory_Forms::missing();
        }
        return Morawp_Directory_Forms::entries( $args, 'ninja-entries',
            static fn( $offset, $number ) => Morawp_Directory_Forms::posts( 'nf_sub', $offset, $number, array(
                'post_status' => array( 'publish', 'trash' ),
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Ninja Forms stores the owning form ID in this key; results are bounded and query-cached.
                'meta_key' => '_form_id', 'meta_value' => (string) $form_id,
            ) ),
            static fn( $post ) => self::owns( $post, $form_id ) && self::can_read_entries( $form_id, (int) $post->ID )
                && current_user_can( 'read_post', $post->ID ) ? self::summary( $post, $form_id ) : null
        );
    }

    public static function get( $args ) {
        $form_id = $args['form_id'];
        $post = get_post( $args['entry_id'] );
        if ( ! self::form( $form_id ) || ! self::owns( $post, $form_id ) ) {
            return Morawp_Directory_Forms::missing();
        }
        if ( ! self::can_read_entries( $form_id, $args['entry_id'] ) || ! current_user_can( 'read_post', $args['entry_id'] ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        return array( 'item' => self::summary( $post, $form_id ) + array(
            'answers' => self::answers( $post, self::definitions( $form_id ) ),
        ) );
    }

    private static function plain_entry( $entry_id, $form_id ) {
        global $wpdb;
        // A normal saved Ninja submission has only these core keys and the
        // answers for known, ordinary form fields. Extra data can be a payment
        // record stored on the submission itself.
        $keys = array( '_form_id', '_seq_num' );
        foreach ( self::definitions( $form_id ) as $field ) {
            $keys[] = '_field_' . $field['field_id'];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the fresh native metadata key set before destructive trash.
        $stored = $wpdb->get_col( $wpdb->prepare( 'SELECT meta_key FROM %i WHERE post_id = %d LIMIT %d', $wpdb->postmeta, $entry_id, count( $keys ) + 1 ) );
        return is_array( $stored ) && in_array( '_form_id', $stored, true ) && count( $stored ) === count( array_unique( $stored ) ) && ! array_diff( $stored, $keys );
    }

    public static function trash( $args ) {
        $form_id = $args['form_id'];
        $entry_id = $args['entry_id'];
        $post = get_post( $entry_id );
        if ( ! self::form( $form_id ) || ! self::owns( $post, $form_id ) ) {
            return Morawp_Directory_Forms::missing();
        }
        if ( ! self::can_trash( $form_id, $entry_id ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $changed = 'trash' !== $post->post_status;
        if ( $changed ) {
            $entry = Ninja_Forms()->form()->get_sub( $entry_id );
            // Trash can become permanent in WordPress. Only admit a plain
            // submission, without add-on data, comments, or attached records.
            if ( Morawp_Directory_Editorial::site_post( $entry_id ) || ! defined( 'EMPTY_TRASH_DAYS' ) || ! EMPTY_TRASH_DAYS
                || (int) $entry->get_form_id() !== $form_id || ! self::plain_entry( $entry_id, $form_id )
                || get_comments( array( 'post_id' => $entry_id, 'status' => 'all', 'number' => 1, 'fields' => 'ids' ) )
                || get_posts( array( 'post_parent' => $entry_id, 'post_type' => array_values( get_post_types() ),
                    'post_status' => array_values( get_post_stati() ), 'posts_per_page' => 1, 'fields' => 'ids' ) ) ) {
                return Morawp_Directory_Ability::conflict();
            }
            if ( ! $args['dry_run'] ) {
                $entry->trash();
                $saved = get_post( $entry_id );
                if ( ! self::owns( $saved, $form_id ) || 'trash' !== $saved->post_status ) {
                    return Morawp_Directory_Ability::indeterminate();
                }
            }
        }
        return Morawp_Directory_Forms::mutation( $args, $changed ) + array( 'trashed' => true );
    }
}

return static function () {
    if ( ! function_exists( 'Ninja_Forms' ) ) {
        return array();
    }
    $handlers = array(
        'morawp/forms-ninja-forms-list-forms' => array( Morawp_Directory_Ninja_Forms::class, 'listing' ),
        'morawp/forms-ninja-forms-list-form-fields' => array( Morawp_Directory_Ninja_Forms::class, 'fields' ),
    );
    if ( post_type_exists( 'nf_sub' ) && class_exists( 'NF_Routes_Submissions' ) ) {
        $handlers += array(
            'morawp/forms-ninja-forms-list-entry-summaries' => array( Morawp_Directory_Ninja_Forms::class, 'entries' ),
            'morawp/forms-ninja-forms-get-entry-answers' => array( Morawp_Directory_Ninja_Forms::class, 'get' ),
            'morawp/forms-ninja-forms-trash-entry' => array( Morawp_Directory_Ninja_Forms::class, 'trash' ),
        );
    }
    return $handlers;
};
