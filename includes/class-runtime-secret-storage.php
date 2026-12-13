<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Morawp_Runtime_Secret_Storage {
    const SETTINGS_OPTION = 'morawp_settings';
    const RECOVERY_OPTION = 'morawp_connection_recovery';
    const SECRET_FIELD = 'runtime_secret';
    const PURPOSE = 'runtime-secret';
    const MIGRATION_OPTION = 'morawp_runtime_secret_storage_v1';
    const MIGRATION_VALUE = 'complete';
    const MIGRATION_ATTENTION_VALUE = 'needs-recovery';

    private static $bootstrap_error;

    public static function owns_option( $option_name ) {
        return in_array( $option_name, array( self::SETTINGS_OPTION, self::RECOVERY_OPTION ), true );
    }

    public static function decode_option_value( $option_name, $value ) {
        if ( self::SETTINGS_OPTION === $option_name ) {
            return self::decode_settings( $value );
        }
        if ( self::RECOVERY_OPTION === $option_name ) {
            return self::decode_recovery( $value );
        }

        return self::projection( $value );
    }

    public static function encode_option_value( $snapshot, $value ) {
        if ( self::SETTINGS_OPTION === $snapshot['name'] ) {
            return self::encode_settings( $snapshot, $value );
        }
        if ( self::RECOVERY_OPTION === $snapshot['name'] ) {
            return self::encode_recovery( $snapshot, $value );
        }

        return $value;
    }

    public static function snapshot_error( $snapshot ) {
        if ( isset( $snapshot['name'] ) && self::SETTINGS_OPTION === $snapshot['name'] && ! is_array( $snapshot['value'] ) ) {
            return new WP_Error(
                'morawp_connection_settings_invalid',
                __( 'MoraWP connection settings are damaged. Restore a recent backup of this website, or contact MoraWP support before reconnecting.', 'mora-ai' )
            );
        }
        if ( isset( $snapshot['runtime_secret_error'] ) ) {
            return $snapshot['runtime_secret_error'];
        }
        if ( ! empty( $snapshot['runtime_secret_needs_migration'] ) ) {
            return new WP_Error(
                'morawp_runtime_secret_migration_required',
                __( 'MoraWP is securing the saved connection. Refresh the page and try again.', 'mora-ai' )
            );
        }

        return null;
    }

    public static function bootstrap() {
        $migration_state = get_option( self::MIGRATION_OPTION, false );
        if ( in_array( $migration_state, array( self::MIGRATION_VALUE, self::MIGRATION_ATTENTION_VALUE ), true ) ) {
            self::$bootstrap_error = null;
            return true;
        }

        self::$bootstrap_error = self::migrate_legacy_options( 0 );
        if ( is_wp_error( self::$bootstrap_error ) ) {
            return self::$bootstrap_error;
        }
        self::$bootstrap_error = self::assert_crypto_available();
        return self::$bootstrap_error;
    }

    public static function assert_crypto_available() {
        if ( ! class_exists( 'Morawp_Secret_Box' ) ) {
            return self::storage_error( 'morawp_secret_box_backend_unavailable' );
        }

        // A disconnected site has no ciphertext to prove that encryption is ready before its first Gateway request.
        $secret = Morawp_Gateway_Client::generate_callback_secret();
        if ( is_wp_error( $secret ) ) {
            return $secret;
        }
        $probe = Morawp_Secret_Box::seal( $secret, self::PURPOSE );
        return is_wp_error( $probe ) ? self::storage_error( $probe ) : true;
    }

    public static function bootstrap_error() {
        return self::$bootstrap_error;
    }

    public static function migrate_legacy_options( $wait_milliseconds = null ) {
        $wait_milliseconds = null === $wait_milliseconds
            ? Morawp_Persistence::DEFAULT_LOCK_WAIT_MILLISECONDS
            : max( 0, (int) $wait_milliseconds );
        $lock = Morawp_Persistence::acquire_lock(
            Morawp_Connection_State::STATE_LOCK,
            Morawp_Persistence::DEFAULT_LOCK_TTL_SECONDS,
            $wait_milliseconds
        );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }

        try {
            $migrated = self::migrate_owned_options( $lock );
            if ( is_wp_error( $migrated ) ) {
                Morawp_Persistence::update_option( self::MIGRATION_OPTION, self::MIGRATION_ATTENTION_VALUE );
                return $migrated;
            }

            $marker_saved = Morawp_Persistence::update_option( self::MIGRATION_OPTION, self::MIGRATION_VALUE );
            if ( is_wp_error( $marker_saved ) ) {
                return $marker_saved;
            }

            return true;
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    private static function migrate_owned_options( $lock ) {
        $migration_error = null;
        foreach ( array( self::SETTINGS_OPTION, self::RECOVERY_OPTION ) as $option_name ) {
            $snapshot = Morawp_Persistence::read_option_snapshot( $option_name, array() );
            if ( is_wp_error( $snapshot ) ) {
                return $snapshot;
            }
            if ( isset( $snapshot['runtime_secret_error'] ) ) {
                $migration_error = $migration_error ?: $snapshot['runtime_secret_error'];
                continue;
            }
            if ( empty( $snapshot['runtime_secret_needs_migration'] ) ) {
                continue;
            }

            $stored = Morawp_Persistence::update_option_owned(
                $snapshot,
                $snapshot['value'],
                Morawp_Connection_State::STATE_LOCK,
                $lock
            );
            if ( is_wp_error( $stored ) ) {
                $migration_error = $migration_error ?: $stored;
                continue;
            }
            if ( ! $stored ) {
                $migration_error = $migration_error ?: Morawp_Persistence::concurrent_write_error();
            }
        }

        return $migration_error ?: true;
    }

    private static function decode_settings( $settings ) {
        $projection = self::projection( $settings );
        if ( ! is_array( $settings ) || ! array_key_exists( self::SECRET_FIELD, $settings ) ) {
            return $projection;
        }

        $secret = self::decode_secret( $settings[ self::SECRET_FIELD ] );
        if ( is_wp_error( $secret ) ) {
            unset( $projection['value'][ self::SECRET_FIELD ] );
            $projection['runtime_secret_error'] = $secret;
            return $projection;
        }

        $projection['runtime_secret_needs_migration'] = $secret['needs_migration'];
        if ( ! $secret['needs_migration'] ) {
            $projection['value'][ self::SECRET_FIELD ] = $secret['value'];
        } else {
            unset( $projection['value'][ self::SECRET_FIELD ] );
        }
        return $projection;
    }

    private static function decode_recovery( $recovery ) {
        $projection = self::projection( $recovery );
        if ( ! is_array( $recovery ) || ! isset( $recovery['previous_settings'] ) || ! is_array( $recovery['previous_settings'] ) ) {
            return $projection;
        }

        $previous = self::decode_settings( $recovery['previous_settings'] );
        $projection['value']['previous_settings'] = $previous['value'];
        $projection['runtime_secret_needs_migration'] = ! empty( $previous['runtime_secret_needs_migration'] );
        if ( isset( $previous['runtime_secret_error'] ) ) {
            $projection['runtime_secret_error'] = $previous['runtime_secret_error'];
        }
        return $projection;
    }

    private static function decode_secret( $secret ) {
        if ( ! is_string( $secret ) ) {
            return self::storage_error( 'morawp_runtime_secret_invalid_type' );
        }
        if ( ! class_exists( 'Morawp_Secret_Box' ) ) {
            return self::storage_error( 'morawp_secret_box_backend_unavailable' );
        }
        if ( Morawp_Secret_Box::is_envelope( $secret ) ) {
            $opened = Morawp_Secret_Box::open( $secret, self::PURPOSE );
            return is_wp_error( $opened ) ? self::storage_error( $opened ) : self::projection_secret( $opened, false );
        }
        if ( 1 === preg_match( '/^[A-Za-z0-9]{64}$/D', $secret ) ) {
            return self::projection_secret( $secret, true );
        }

        return self::storage_error( 'morawp_runtime_secret_unknown_format' );
    }

    private static function encode_settings( $snapshot, $settings ) {
        if ( ! is_array( $settings ) ) {
            return new WP_Error( 'morawp_runtime_settings_invalid', __( 'MoraWP could not save the connection settings.', 'mora-ai' ) );
        }

        if ( isset( $settings['credential_mode'] ) && 'active' === ( $settings['remote_credential_state'] ?? null ) ) {
            require_once __DIR__ . '/class-signing-connection.php';
            if ( Morawp_Signing_Connection::is_binding( $settings ) ) {
                // An active signing binding uses its own keys. Any legacy rollback secret lives in recovery.
                unset( $settings[ self::SECRET_FIELD ] );
                return $settings;
            }
        }

        $stored = self::raw_option_value( $snapshot );
        $old = isset( $snapshot['value'] ) && is_array( $snapshot['value'] ) ? $snapshot['value'] : array();
        return self::encode_secret_field( $snapshot, $settings, $old, $stored );
    }

    private static function encode_recovery( $snapshot, $recovery ) {
        if ( ! is_array( $recovery ) || ! isset( $recovery['previous_settings'] ) || ! is_array( $recovery['previous_settings'] ) ) {
            return $recovery;
        }

        $stored = self::raw_option_value( $snapshot );
        $old = isset( $snapshot['value']['previous_settings'] ) && is_array( $snapshot['value']['previous_settings'] )
            ? $snapshot['value']['previous_settings']
            : array();
        $stored_previous = isset( $stored['previous_settings'] ) && is_array( $stored['previous_settings'] )
            ? $stored['previous_settings']
            : array();
        $recovery['previous_settings'] = self::encode_secret_field(
            $snapshot,
            $recovery['previous_settings'],
            $old,
            $stored_previous
        );
        return is_wp_error( $recovery['previous_settings'] ) ? $recovery['previous_settings'] : $recovery;
    }

    private static function encode_secret_field( $snapshot, $settings, $old, $stored ) {
        if ( ! array_key_exists( self::SECRET_FIELD, $settings ) ) {
            if ( ! array_key_exists( self::SECRET_FIELD, $stored ) ) {
                return $settings;
            }
            $preserved = self::preserve_or_secure_secret( $snapshot, $stored[ self::SECRET_FIELD ] );
            if ( is_wp_error( $preserved ) ) {
                return $preserved;
            }
            $settings[ self::SECRET_FIELD ] = $preserved;
            return $settings;
        }

        $secret = $settings[ self::SECRET_FIELD ];
        $old_secret = isset( $old[ self::SECRET_FIELD ] ) && is_string( $old[ self::SECRET_FIELD ] )
            ? $old[ self::SECRET_FIELD ]
            : null;
        $stored_secret = isset( $stored[ self::SECRET_FIELD ] ) && is_string( $stored[ self::SECRET_FIELD ] )
            ? $stored[ self::SECRET_FIELD ]
            : null;
        $encoded = self::encode_secret( $snapshot, $secret, $old_secret, $stored_secret );
        if ( is_wp_error( $encoded ) ) {
            return $encoded;
        }
        $settings[ self::SECRET_FIELD ] = $encoded;
        return $settings;
    }

    private static function preserve_or_secure_secret( $snapshot, $stored_secret ) {
        if ( ! is_string( $stored_secret ) ) {
            return self::storage_error( 'morawp_runtime_secret_invalid_type' );
        }
        if ( class_exists( 'Morawp_Secret_Box' ) && Morawp_Secret_Box::is_envelope( $stored_secret ) ) {
            return $stored_secret;
        }
        if ( ! empty( $snapshot['runtime_secret_needs_migration'] ) && 1 === preg_match( '/^[A-Za-z0-9]{64}$/D', $stored_secret ) ) {
            if ( ! class_exists( 'Morawp_Secret_Box' ) ) {
                return self::storage_error( 'morawp_secret_box_backend_unavailable' );
            }
            return Morawp_Secret_Box::seal( $stored_secret, self::PURPOSE );
        }
        if ( '' === $stored_secret ) {
            return '';
        }

        return self::storage_error( 'morawp_runtime_secret_unknown_format' );
    }

    private static function encode_secret( $snapshot, $secret, $old_secret, $stored_secret ) {
        if ( ! is_string( $secret ) ) {
            return new WP_Error( 'morawp_runtime_secret_invalid', __( 'MoraWP could not save the connection secret.', 'mora-ai' ) );
        }
        if ( '' === $secret ) {
            return '' === $stored_secret || null === $stored_secret
                ? ''
                : new WP_Error( 'morawp_runtime_secret_removal_refused', __( 'Disconnect MoraWP before removing its saved connection secret.', 'mora-ai' ) );
        }
        if ( ! class_exists( 'Morawp_Secret_Box' ) ) {
            return self::storage_error( 'morawp_secret_box_backend_unavailable' );
        }
        if ( is_string( $stored_secret ) && $secret === $old_secret && empty( $snapshot['runtime_secret_needs_migration'] ) && Morawp_Secret_Box::is_envelope( $stored_secret ) ) {
            return $stored_secret;
        }
        if ( Morawp_Secret_Box::is_envelope( $secret ) ) {
            $opened = Morawp_Secret_Box::open( $secret, self::PURPOSE );
            return is_wp_error( $opened ) ? self::storage_error( $opened ) : $secret;
        }

        $sealed = Morawp_Secret_Box::seal( $secret, self::PURPOSE );
        return $sealed;
    }

    private static function raw_option_value( $snapshot ) {
        if ( empty( $snapshot['exists'] ) || ! isset( $snapshot['raw'] ) ) {
            return array();
        }

        $stored = maybe_unserialize( $snapshot['raw'] );
        return is_array( $stored ) ? $stored : array();
    }

    private static function projection( $value ) {
        return array(
            'runtime_secret_needs_migration' => false,
            'value' => $value,
        );
    }

    private static function projection_secret( $value, $needs_migration ) {
        return array(
            'needs_migration' => $needs_migration,
            'value' => $value,
        );
    }

    /** The secret opens with neither key: wp-config.php security keys changed since it was saved. */
    public static function keys_changed( $error ) {
        $data = is_wp_error( $error ) ? $error->get_error_data() : null;
        return is_wp_error( $error ) && 'morawp_runtime_secret_unavailable' === $error->get_error_code()
            && is_array( $data ) && self::is_keys_changed_cause( $data['cause'] ?? '' );
    }

    /** Morawp_Secret_Box could not authenticate the envelope with the current keys. */
    public static function is_keys_changed_cause( $cause ) {
        return 'morawp_secret_box_authentication_failed' === $cause;
    }

    /** One wording for the notice, the MoraWP screen and the storage error. */
    public static function unavailable_message( $cause = '' ) {
        $edition = defined( 'MORAWP_DISTRIBUTION' ) && 'directory' === MORAWP_DISTRIBUTION ? 'Mora AI' : 'MoraWP';
        if ( self::is_keys_changed_cause( $cause ) ) {
            // Disconnecting works without the secret, and the next connection replaces the old one in MoraWP.
            /* translators: %s: the installed plugin name, MoraWP or Mora AI. */
            return sprintf( __( '%s can’t open this website’s saved connection because its WordPress security keys changed, which happens when a website is moved, copied or restored. Disconnect the website, then connect it again: the new connection replaces the old one, and your content isn’t changed.', 'mora-ai' ), $edition );
        }
        /* translators: %s: the installed plugin name, MoraWP or Mora AI. */
        return sprintf( __( '%s cannot open this website’s saved connection. If the WordPress security keys in wp-config.php changed, put the previous keys back. If you cannot, contact MoraWP support before reconnecting, so the old connection can be shut off.', 'mora-ai' ), $edition );
    }

    /** Errors that already say what to do; anything else gets the general wording. */
    public static function describe_unavailable( $error ) {
        $explained = array( 'morawp_runtime_secret_unavailable', 'morawp_runtime_secret_migration_required', 'morawp_connection_settings_invalid' );
        return is_wp_error( $error ) && in_array( $error->get_error_code(), $explained, true )
            ? $error->get_error_message()
            : self::unavailable_message();
    }

    private static function storage_error( $cause ) {
        $cause_code = is_wp_error( $cause ) ? $cause->get_error_code() : (string) $cause;
        return new WP_Error(
            'morawp_runtime_secret_unavailable',
            self::unavailable_message( $cause_code ),
            array( 'cause' => $cause_code )
        );
    }
}
