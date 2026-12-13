<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Morawp_Directory_Gravity_Forms {
    private static function form( $id ) {
        $form = GFAPI::get_form( $id );
        return is_array( $form ) && $id === (int) ( $form['id'] ?? 0 ) ? $form : null;
    }

    private static function permitted( $capability, ...$objects ) {
        return GFCommon::current_user_can_any( $capability ) && (
            ! $objects || current_user_can( $capability, ...$objects ) || current_user_can( 'gform_full_access', ...$objects )
        );
    }

    public static function listing( $args ) {
        if ( ! GFCommon::current_user_can_any( 'gravityforms_edit_forms' ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        return Morawp_Directory_Ability::page( $args, 'gravity-forms', static function ( $offset, $number ) {
            global $wpdb;
            // GFAPI::get_forms() hydrates every form. Page the native form
            // table and resolve only the IDs on the current page.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read a bounded list from Gravity Forms storage; the vendor owns cache invalidation.
            return $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE is_trash = 0 ORDER BY id ASC LIMIT %d OFFSET %d', GFFormsModel::get_form_table_name(), $number, $offset ) );
        }, static function ( $id ) {
            $form = self::form( (int) $id );
            return $form && empty( $form['is_trash'] ) && self::permitted( 'gravityforms_edit_forms', (int) $id )
                ? Morawp_Directory_Forms::title( $id, $form['title'] ) : null;
        } );
    }

    private static function definitions( $form, $inputs = false ) {
        $types = array( 'text', 'textarea', 'select', 'multiselect', 'number', 'checkbox', 'radio', 'name', 'date',
            'time', 'phone', 'address', 'website', 'email', 'consent', 'list' );
        $fields = array();
        foreach ( (array) ( $form['fields'] ?? array() ) as $field ) {
            if ( ! in_array( $field->type, $types, true ) || ! in_array( $field->visibility ?? 'visible', array( '', 'visible' ), true )
                || ! empty( $field->adminOnly ) || ! preg_match( '/\A[1-9][0-9]*\z/D', (string) $field->id ) ) {
                continue;
            }
            $choices = array();
            foreach ( (array) ( $field->choices ?? array() ) as $choice ) {
                $choices[] = array( 'label' => $choice['text'] ?? null, 'value' => $choice['value'] ?? $choice['text'] ?? null );
            }
            if ( $inputs && ! empty( $field->inputs ) ) {
                foreach ( $field->inputs as $input ) {
                    if ( empty( $input['isHidden'] ) && preg_match( '/\A' . $field->id . '\.[0-9]+\z/D', (string) ( $input['id'] ?? '' ) ) ) {
                        $fields[] = array( 'field_id' => (string) $input['id'] );
                    }
                }
                continue;
            }
            $fields[] = Morawp_Directory_Forms::field( $field->id, $field->label, $field->type, $field->isRequired, $choices );
        }
        return $fields;
    }

    public static function fields( $args ) {
        if ( ! self::permitted( 'gravityforms_edit_forms', $args['form_id'] ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $form = self::form( $args['form_id'] );
        return $form ? Morawp_Directory_Forms::fields( $args, 'gravity-fields', self::definitions( $form ) ) : Morawp_Directory_Forms::missing();
    }

    private static function owns( $row, $form_id ) {
        return is_array( $row ) && (int) ( $row['form_id'] ?? 0 ) === $form_id
            && (int) ( $row['id'] ?? 0 ) > 0 && in_array( $row['status'] ?? '', array( 'active', 'spam', 'trash' ), true );
    }

    private static function entry( $args ) {
        $row = GFAPI::get_entry( $args['entry_id'] );
        return self::owns( $row, $args['form_id'] ) && (int) $row['id'] === $args['entry_id'] ? $row : null;
    }

    private static function summary( $row ) {
        return Morawp_Directory_Forms::summary( $row['id'], $row['form_id'], $row['date_created'], $row['status'], true )
            + array( 'read' => (bool) $row['is_read'], 'starred' => (bool) $row['is_starred'] );
    }

    private static function answers( $row, $fields ) {
        return Morawp_Directory_Forms::answers( $fields, static fn( $id ) => $row[ $id ] ?? null );
    }

    public static function entries( $args ) {
        if ( ! self::permitted( 'gravityforms_view_entries', $args['form_id'] ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $form = self::form( $args['form_id'] );
        if ( ! $form ) {
            return Morawp_Directory_Forms::missing();
        }
        return Morawp_Directory_Forms::entries( $args, 'gravity-entries',
            static fn( $offset, $number ) => GFAPI::get_entries( $args['form_id'], array( 'status' => 'active' ),
                array( 'key' => 'id', 'direction' => 'ASC', 'is_numeric' => true ), array( 'offset' => $offset, 'page_size' => $number ) ),
            static fn( $row ) => self::owns( $row, $args['form_id'] )
                && self::permitted( 'gravityforms_view_entries', $args['form_id'], (int) $row['id'] ) ? self::summary( $row ) : null
        );
    }

    public static function get( $args ) {
        if ( ! self::permitted( 'gravityforms_view_entries', $args['form_id'], $args['entry_id'] ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $form = self::form( $args['form_id'] );
        $row = $form ? self::entry( $args ) : null;
        return $row ? array( 'item' => self::summary( $row ) + array(
            'answers' => self::answers( $row, self::definitions( $form, true ) ),
        ) ) : Morawp_Directory_Forms::missing();
    }

    public static function read( $args ) {
        return self::flag( $args, 'is_read', 'read' );
    }

    public static function starred( $args ) {
        return self::flag( $args, 'is_starred', 'starred' );
    }

    private static function flag( $args, $column, $key ) {
        if ( ! self::permitted( 'gravityforms_edit_entries', $args['form_id'], $args['entry_id'] ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        $row = self::form( $args['form_id'] ) ? self::entry( $args ) : null;
        if ( ! $row ) {
            return Morawp_Directory_Forms::missing();
        }
        if ( gf_upgrade()->get_submissions_block() ) {
            return Morawp_Directory_Ability::conflict();
        }
        $value = $args['value'];
        $changed = $value !== (bool) $row[ $column ];
        if ( $changed && ! $args['dry_run'] ) {
            // Gravity Forms exposes a hook-free, one-property update in its
            // model. Do not trigger status integrations for inbox flags.
            $result = GFFormsModel::update_entry_property( $args['entry_id'], $column, (int) $value, false, true );
            $saved = self::entry( $args );
            if ( false === $result || is_wp_error( $result ) || ! $saved || $value !== (bool) $saved[ $column ] ) {
                return Morawp_Directory_Ability::indeterminate();
            }
        }
        return Morawp_Directory_Forms::mutation( $args, $changed ) + array( $key => $value );
    }
}

return static function () {
    if ( ! class_exists( 'GFAPI' ) || ! class_exists( 'GFCommon' ) || ! class_exists( 'GFFormsModel' ) ) {
        return array();
    }
    return array(
        'morawp/forms-gravityforms-list-forms' => array( Morawp_Directory_Gravity_Forms::class, 'listing' ),
        'morawp/forms-gravityforms-list-form-fields' => array( Morawp_Directory_Gravity_Forms::class, 'fields' ),
        'morawp/forms-gravityforms-list-entry-summaries' => array( Morawp_Directory_Gravity_Forms::class, 'entries' ),
        'morawp/forms-gravityforms-get-entry-answers' => array( Morawp_Directory_Gravity_Forms::class, 'get' ),
        'morawp/forms-gravityforms-set-entry-read' => array( Morawp_Directory_Gravity_Forms::class, 'read' ),
        'morawp/forms-gravityforms-set-entry-starred' => array( Morawp_Directory_Gravity_Forms::class, 'starred' ),
    );
};
