<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Morawp_Directory_Formidable {
    private static function form( $id, $capability ) {
        if ( ! current_user_can( $capability, $id ) ) {
            return null;
        }
        $form = FrmForm::getOne( $id );
        return is_object( $form ) && $id === (int) $form->id && empty( $form->is_template ) ? $form : null;
    }

    public static function listing( $args ) {
        if ( ! current_user_can( 'frm_view_forms' ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        return Morawp_Directory_Ability::page( $args, 'formidable-forms', static function ( $offset, $number ) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read a bounded list from Formidable storage; the vendor owns cache invalidation.
            return $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE is_template = 0 ORDER BY id ASC LIMIT %d OFFSET %d', $wpdb->prefix . 'frm_forms', $number, $offset ) );
        }, static function ( $id ) {
            $form = self::form( (int) $id, 'frm_view_forms' );
            return $form ? Morawp_Directory_Forms::title( $id, $form->name ) : null;
        } );
    }

    private static function definitions( $id ) {
        $types = array( 'text', 'textarea', 'select', 'radio', 'checkbox', 'email', 'url', 'number', 'phone',
            'date', 'time', 'scale', 'star', 'toggle', 'name', 'address' );
        $fields = array();
        foreach ( (array) FrmField::get_all_for_form( $id ) as $field ) {
            if ( ! is_object( $field ) || (int) $field->form_id !== $id || (int) $field->id < 1
                || ! in_array( $field->type, $types, true ) || ! empty( $field->field_options['visibility'] )
                || ! empty( $field->field_options['admin_only'] ) ) {
                continue;
            }
            $choices = array();
            if ( in_array( $field->type, array( 'select', 'radio', 'checkbox' ), true ) ) {
                foreach ( (array) $field->options as $choice ) {
                    $choices[] = is_array( $choice ) ? array( 'label' => $choice['label'] ?? null, 'value' => $choice['value'] ?? $choice['label'] ?? null )
                        : array( 'label' => $choice, 'value' => $choice );
                }
            }
            $fields[] = Morawp_Directory_Forms::field( $field->id, $field->name, $field->type, $field->required, $choices );
        }
        return $fields;
    }

    public static function fields( $args ) {
        return self::form( $args['form_id'], 'frm_view_forms' )
            ? Morawp_Directory_Forms::fields( $args, 'formidable-fields', self::definitions( $args['form_id'] ) )
            : Morawp_Directory_Forms::missing();
    }

    private static function permitted( $row, $form ) {
        return is_object( $row ) && (int) ( $row->id ?? 0 ) > 0 && (int) ( $row->form_id ?? 0 ) === (int) $form->id
            && current_user_can( 'frm_view_entries', (int) $form->id, (int) $row->id );
    }

    private static function summary( $row ) {
        $status = array( 0 => 'published', 1 => 'draft' )[ (string) $row->is_draft ] ?? null;
        return Morawp_Directory_Forms::summary( $row->id, $row->form_id, $row->created_at, $status, true );
    }

    private static function answers( $row, $fields ) {
        return Morawp_Directory_Forms::answers( $fields, static fn( $id ) => $row->metas[ $id ] ?? null );
    }

    public static function entries( $args ) {
        $form = self::form( $args['form_id'], 'frm_view_entries' );
        if ( ! $form ) {
            return Morawp_Directory_Forms::missing();
        }
        return Morawp_Directory_Forms::entries( $args, 'formidable-entries',
            static fn( $offset, $number ) => FrmEntry::getAll( array( 'it.form_id' => $args['form_id'] ),
                ' ORDER BY it.id ASC', ' LIMIT ' . $number . ' OFFSET ' . $offset, false ),
            static fn( $row ) => self::permitted( $row, $form ) ? self::summary( $row ) : null
        );
    }

    public static function get( $args ) {
        $form = self::form( $args['form_id'], 'frm_view_entries' );
        $row = $form ? FrmEntry::getOne( $args['entry_id'], true ) : null;
        return $form && self::permitted( $row, $form ) && (int) $row->id === $args['entry_id']
            ? array( 'item' => self::summary( $row ) + array( 'answers' => self::answers( $row, self::definitions( (int) $form->id ) ) ) )
            : Morawp_Directory_Forms::missing();
    }
}

return static function () {
    if ( ! class_exists( 'FrmForm' ) || ! class_exists( 'FrmField' ) || ! class_exists( 'FrmEntry' ) ) {
        return array();
    }
    return array(
        'morawp/forms-formidable-list-forms' => array( Morawp_Directory_Formidable::class, 'listing' ),
        'morawp/forms-formidable-list-form-fields' => array( Morawp_Directory_Formidable::class, 'fields' ),
        'morawp/forms-formidable-list-entry-summaries' => array( Morawp_Directory_Formidable::class, 'entries' ),
        'morawp/forms-formidable-get-entry-answers' => array( Morawp_Directory_Formidable::class, 'get' ),
    );
};
