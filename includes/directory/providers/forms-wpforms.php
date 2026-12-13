<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Morawp_Directory_WPForms {
    private static function form( $id, $capability ) {
        $post = get_post( $id );
        return $post && 'wpforms' === $post->post_type && $id === (int) $post->ID
            && wpforms_current_user_can( $capability, $id ) ? $post : null;
    }

    public static function listing( $args ) {
        return Morawp_Directory_Ability::page( $args, 'wpforms-forms',
            static fn( $offset, $number ) => Morawp_Directory_Forms::posts( 'wpforms', $offset, $number ),
            static function ( $row ) {
                $form = self::form( (int) $row->ID, 'view_form_single' );
                return $form ? Morawp_Directory_Forms::title( $form->ID, $form->post_title ) : null;
            }
        );
    }

    private static function definitions( $form ) {
        $types = array( 'text', 'textarea', 'select', 'checkbox', 'radio', 'number', 'number-slider', 'name',
            'email', 'url', 'address', 'phone', 'date-time', 'rating', 'likert_scale', 'net_promoter_score', 'gdpr-checkbox' );
        $document = wpforms_decode( $form->post_content );
        $fields = array();
        foreach ( (array) ( $document['fields'] ?? array() ) as $field ) {
            if ( ! in_array( $field['type'] ?? '', $types, true ) || ! preg_match( '/\A[0-9]{1,16}\z/D', (string) ( $field['id'] ?? '' ) )
                || ! empty( $field['hidden'] ) ) {
                continue;
            }
            $choices = array();
            if ( in_array( $field['type'], array( 'radio', 'checkbox', 'select', 'likert_scale' ), true ) ) {
                foreach ( (array) ( $field['choices'] ?? array() ) as $choice ) {
                    $label = $choice['label'] ?? null;
                    $choices[] = array( 'label' => $label, 'value' => ! empty( $field['show_values'] ) ? ( $choice['value'] ?? null ) : $label );
                }
            }
            $fields[] = Morawp_Directory_Forms::field( $field['id'], $field['label'] ?? '', $field['type'], $field['required'] ?? false, $choices );
        }
        return $fields;
    }

    public static function fields( $args ) {
        $form = self::form( $args['form_id'], 'view_form_single' );
        return $form ? Morawp_Directory_Forms::fields( $args, 'wpforms-fields', self::definitions( $form ) ) : Morawp_Directory_Forms::missing();
    }

    public static function storage() {
        $entry = wpforms()->obj( 'entry' );
        return is_object( $entry ) && is_callable( array( $entry, 'get_entries' ) ) && is_callable( array( $entry, 'get' ) )
            && is_callable( array( $entry, 'table_exists' ) ) && $entry->table_exists() ? $entry : null;
    }

    private static function owns( $row, $form_id ) {
        return is_object( $row ) && (int) ( $row->form_id ?? 0 ) === $form_id && (int) ( $row->entry_id ?? 0 ) > 0;
    }

    private static function entry( $storage, $args, $capability ) {
        if ( ! wpforms_current_user_can( $capability, $args['entry_id'] ) ) {
            return null;
        }
        $row = $storage->get( $args['entry_id'], array( 'cap' => $capability ) );
        return self::owns( $row, $args['form_id'] ) && (int) $row->entry_id === $args['entry_id'] ? $row : null;
    }

    private static function summary( $row ) {
        $status = in_array( $row->status, array( '', 'spam', 'trash', 'partial', 'abandoned' ), true ) ? $row->status : null;
        return Morawp_Directory_Forms::summary( $row->entry_id, $row->form_id, $row->date, $status )
            + array( 'read' => (bool) $row->viewed, 'starred' => (bool) $row->starred );
    }

    private static function answers( $row, $fields ) {
        $stored = json_decode( (string) $row->fields, true );
        $types = array_column( $fields, 'type', 'field_id' );
        return Morawp_Directory_Forms::answers( $fields, static function ( $id ) use ( $stored, $types ) {
            $answer = $stored[ $id ] ?? null;
            if ( ! is_array( $answer ) || (string) ( $answer['id'] ?? $id ) !== $id || ( $answer['type'] ?? null ) !== $types[ $id ] ) {
                return null;
            }
            return $answer['value'] ?? null;
        } );
    }

    public static function entries( $args ) {
        $form = self::form( $args['form_id'], 'view_entries_form_single' );
        $storage = $form ? self::storage() : null;
        if ( ! $storage ) {
            return Morawp_Directory_Forms::missing();
        }
        return Morawp_Directory_Forms::entries( $args, 'wpforms-entries',
            static fn( $offset, $number ) => $storage->get_entries( array(
                'form_id' => $args['form_id'], 'number' => $number, 'offset' => $offset, 'orderby' => 'entry_id', 'order' => 'ASC',
                'status' => 'any',
            ) ),
            static fn( $row ) => self::owns( $row, $args['form_id'] ) && wpforms_current_user_can( 'view_entry_single', (int) $row->entry_id ) ? self::summary( $row ) : null
        );
    }

    public static function get( $args ) {
        $form = self::form( $args['form_id'], 'view_entries_form_single' );
        $storage = $form ? self::storage() : null;
        $row = $storage ? self::entry( $storage, $args, 'view_entry_single' ) : null;
        return $row ? array( 'item' => self::summary( $row ) + array(
            'answers' => self::answers( $row, self::definitions( $form ) ),
        ) ) : Morawp_Directory_Forms::missing();
    }

    public static function read( $args ) {
        return self::flag( $args, 'viewed', 'read' );
    }

    public static function starred( $args ) {
        return self::flag( $args, 'starred', 'starred' );
    }

    private static function flag( $args, $column, $key ) {
        $form = self::form( $args['form_id'], 'view_entries_form_single' );
        $storage = $form ? self::storage() : null;
        $row = $storage ? self::entry( $storage, $args, 'edit_entry_single' ) : null;
        if ( ! $row ) {
            return Morawp_Directory_Forms::missing();
        }
        $value = $args['value'];
        $changed = $value !== (bool) $row->$column;
        if ( $changed && ! $args['dry_run'] ) {
            $result = $storage->update( $args['entry_id'], array( $column => (int) $value ), '', 'entry_flag',
                array( 'cap' => 'edit_entry_single' ) );
            $saved = self::entry( $storage, $args, 'edit_entry_single' );
            if ( ! $result || is_wp_error( $result ) || ! $saved || $value !== (bool) $saved->$column ) {
                return Morawp_Directory_Ability::indeterminate();
            }
        }
        return Morawp_Directory_Forms::mutation( $args, $changed ) + array( $key => $value );
    }
}

return static function () {
    if ( ! function_exists( 'wpforms' ) || ! function_exists( 'wpforms_current_user_can' ) || ! function_exists( 'wpforms_decode' ) || ! post_type_exists( 'wpforms' ) ) {
        return array();
    }
    $handlers = array(
        'morawp/forms-wpforms-list-forms' => array( Morawp_Directory_WPForms::class, 'listing' ),
        'morawp/forms-wpforms-list-form-fields' => array( Morawp_Directory_WPForms::class, 'fields' ),
    );
    if ( Morawp_Directory_WPForms::storage() ) {
        $handlers += array(
            'morawp/forms-wpforms-list-entry-summaries' => array( Morawp_Directory_WPForms::class, 'entries' ),
            'morawp/forms-wpforms-get-entry-answers' => array( Morawp_Directory_WPForms::class, 'get' ),
            'morawp/forms-wpforms-set-entry-read' => array( Morawp_Directory_WPForms::class, 'read' ),
            'morawp/forms-wpforms-set-entry-starred' => array( Morawp_Directory_WPForms::class, 'starred' ),
        );
    }
    return $handlers;
};
