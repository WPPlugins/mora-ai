<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use FluentForm\App\Models\Form;
use FluentForm\App\Models\Submission;
use FluentForm\App\Modules\Acl\Acl;

final class Morawp_Directory_Fluent_Forms {
    private static function form( $id, $capability ) {
        $form = Form::find( $id );
        return $form && (int) $form->id === $id && Acl::hasPermission( $capability, $id ) ? $form : null;
    }

    public static function listing( $args ) {
        if ( ! Acl::hasPermission( 'fluentform_forms_manager' ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        return Morawp_Directory_Ability::page( $args, 'fluent-forms',
            static fn( $offset, $number ) => Form::orderBy( 'id', 'ASC' )->offset( $offset )->limit( $number )->get( array( 'id', 'title' ) )->all(),
            static fn( $row ) => Acl::hasPermission( 'fluentform_forms_manager', (int) $row->id )
                ? Morawp_Directory_Forms::title( $row->id, $row->title ) : null
        );
    }

    private static function walk( $definitions, $depth = 0 ) {
        if ( ! is_array( $definitions ) || $depth > 4 ) {
            return;
        }
        foreach ( array_slice( $definitions, 0, 500 ) as $field ) {
            if ( 'container' === ( $field['element'] ?? '' ) ) {
                foreach ( array_slice( (array) ( $field['columns'] ?? array() ), 0, 12 ) as $column ) {
                    yield from self::walk( $column['fields'] ?? array(), $depth + 1 );
                }
            } elseif ( is_array( $field ) && isset( $field['element'] ) ) {
                yield $field;
            }
        }
    }

    private static function definitions( $form, &$truncated = false ) {
        $types = array( 'input_text', 'input_email', 'input_number', 'input_url', 'input_date', 'input_tel', 'textarea',
            'select', 'select_country', 'input_radio', 'input_checkbox', 'input_name', 'address', 'phone', 'terms_and_condition', 'gdpr_agreement' );
        $json = json_decode( (string) $form->form_fields, true );
        $definitions = array();
        $names = array();
        foreach ( self::walk( $json['fields'] ?? array() ) as $field ) {
            $key = $field['attributes']['name'] ?? '';
            if ( '' !== $key && is_string( $key ) ) {
                $definitions[] = $field;
                $names[ $key ] = ( $names[ $key ] ?? 0 ) + 1;
            }
            if ( count( $definitions ) > Morawp_Directory_Ability::MAX_SCAN ) {
                $truncated = true;
                return array();
            }
        }
        $fields = array();
        foreach ( $definitions as $field ) {
            $type = $field['element'];
            $key = $field['attributes']['name'] ?? '';
            if ( 1 !== $names[ $key ] || ! in_array( $type, $types, true ) || ! preg_match( '/\A[a-zA-Z0-9_-]{1,128}\z/D', $key )
                || ! empty( $field['settings']['admin_only'] )
                || ! in_array( $field['attributes']['type'] ?? '', array( '', 'text', 'email', 'number', 'url', 'date',
                    'tel', 'textarea', 'select', 'radio', 'checkbox' ), true ) ) {
                continue;
            }
            $settings = $field['settings'] ?? array();
            $choices = array();
            if ( in_array( $type, array( 'select', 'select_country', 'input_radio', 'input_checkbox' ), true ) ) {
                foreach ( (array) ( $settings['advanced_options'] ?? array() ) as $option ) {
                    $choices[] = array( 'label' => $option['label'] ?? null, 'value' => $option['value'] ?? null );
                }
            }
            $fields[] = Morawp_Directory_Forms::field( $key, $settings['label'] ?? '', $type,
                $settings['validation_rules']['required']['value'] ?? false, $choices );
        }
        return $fields;
    }

    public static function fields( $args ) {
        $form = self::form( $args['form_id'], 'fluentform_forms_manager' );
        if ( ! $form ) {
            return Morawp_Directory_Forms::missing();
        }
        $truncated = false;
        $definitions = self::definitions( $form, $truncated );
        $page = Morawp_Directory_Forms::fields( $args, 'fluent-fields', $definitions );
        return $truncated && ! is_wp_error( $page ) ? $page + array( 'truncated' => true ) : $page;
    }

    private static function entry( $args ) {
        return Submission::where( 'form_id', $args['form_id'] )->where( 'id', $args['entry_id'] )->first();
    }

    private static function summary( $row ) {
        $status = in_array( $row->status, array( 'read', 'unread', 'spam', 'trashed' ), true ) ? $row->status : null;
        return Morawp_Directory_Forms::summary( $row->id, $row->form_id, $row->created_at, $status )
            + array( 'read' => 'read' === $row->status, 'starred' => (bool) $row->is_favourite );
    }

    private static function answers( $row, $fields ) {
        $response = json_decode( (string) $row->response, true );
        return Morawp_Directory_Forms::answers( $fields, static fn( $id ) => $response[ $id ] ?? null );
    }

    public static function entries( $args ) {
        $form = self::form( $args['form_id'], 'fluentform_entries_viewer' );
        if ( ! $form ) {
            return Morawp_Directory_Forms::missing();
        }
        return Morawp_Directory_Forms::entries( $args, 'fluent-entries',
            static fn( $offset, $number ) => Submission::where( 'form_id', $args['form_id'] )->orderBy( 'id', 'ASC' )->offset( $offset )->limit( $number )->get()->all(),
            static fn( $row ) => (int) $row->form_id === $args['form_id'] ? self::summary( $row ) : null
        );
    }

    public static function get( $args ) {
        $form = self::form( $args['form_id'], 'fluentform_entries_viewer' );
        $row = $form ? self::entry( $args ) : null;
        return $row && (int) $row->form_id === $args['form_id'] && (int) $row->id === $args['entry_id']
            ? array( 'item' => self::summary( $row ) + array( 'answers' => self::answers( $row, self::definitions( $form ) ) ) )
            : Morawp_Directory_Forms::missing();
    }

    public static function flags( $args ) {
        $row = self::form( $args['form_id'], 'fluentform_manage_entries' ) ? self::entry( $args ) : null;
        if ( ! $row || (int) $row->form_id !== $args['form_id'] || (int) $row->id !== $args['entry_id'] ) {
            return Morawp_Directory_Forms::missing();
        }
        $status = $row->status;
        $starred = $args['starred'] ?? (bool) $row->is_favourite;
        $changes = array();
        if ( isset( $args['read'] ) && ! in_array( $status, array( 'read', 'unread' ), true ) ) {
            return Morawp_Directory_Ability::conflict();
        }
        if ( isset( $args['read'] ) ) {
            $status = $args['read'] ? 'read' : 'unread';
            if ( $status !== $row->status ) {
                $changes['status'] = $status;
            }
        }
        if ( $starred !== (bool) $row->is_favourite ) {
            $changes['is_favourite'] = (int) $starred;
        }
        if ( $changes && ! $args['dry_run'] ) {
            // The submission model's query update stores these columns without
            // the admin status service's submission-status action.
            $query = Submission::where( 'form_id', $args['form_id'] )->where( 'id', $args['entry_id'] );
            if ( isset( $changes['status'] ) ) {
                $query->where( 'status', $row->status );
            }
            $result = $query->update( $changes );
            $saved = self::entry( $args );
            if ( false === $result || is_wp_error( $result ) || ! $saved
                || $status !== $saved->status || $starred !== (bool) $saved->is_favourite ) {
                return Morawp_Directory_Ability::indeterminate();
            }
        }
        return Morawp_Directory_Forms::mutation( $args, (bool) $changes ) + array( 'read' => 'read' === $status, 'starred' => $starred );
    }
}

return static function () {
    if ( ! defined( 'FLUENTFORM_VERSION' ) || version_compare( FLUENTFORM_VERSION, '6.2.17', '<' )
        || ! class_exists( Acl::class ) || ! is_callable( array( Acl::class, 'hasPermission' ) )
        || ! class_exists( Form::class ) || ! class_exists( Submission::class ) ) {
        return array();
    }
    return array(
        'morawp/forms-fluentforms-list-forms' => array( Morawp_Directory_Fluent_Forms::class, 'listing' ),
        'morawp/forms-fluentforms-list-form-fields' => array( Morawp_Directory_Fluent_Forms::class, 'fields' ),
        'morawp/forms-fluentforms-list-entry-summaries' => array( Morawp_Directory_Fluent_Forms::class, 'entries' ),
        'morawp/forms-fluentforms-get-entry-answers' => array( Morawp_Directory_Fluent_Forms::class, 'get' ),
        'morawp/forms-fluentforms-set-entry-flags' => array( Morawp_Directory_Fluent_Forms::class, 'flags' ),
    );
};
