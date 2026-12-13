<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Encrypts MoraWP secrets with authenticated, purpose-separated keys. */
final class Morawp_Secret_Box {
    const ENVELOPE_PREFIX = 'morawp:secretbox:';
    const VERSION_PREFIX = 'morawp:secretbox:v1:';
    const KEY_BYTES = 32;
    const NONCE_BYTES = 24;
    const MAC_BYTES = 16;
    const MAX_PLAINTEXT_BYTES = 4096;
    const MAX_CIPHERTEXT_BYTES = 4136;
    const MAX_ENCODED_BYTES = 5515;
    const PLACEHOLDER_SECRETS = array(
        'putyouruniquephrasehere',
        'saisissezvotrephrasesecrteuniqueici',
        'gebensiehierihreeindeutigephraseein',
        'pontufraseunicaaqui',
    );

    public static function seal( $plaintext, $purpose ) {
        $request_error = self::validate_plaintext_request( $plaintext, $purpose );
        if ( is_wp_error( $request_error ) ) {
            return $request_error;
        }

        $payload = self::seal_payload( $plaintext, $purpose );
        return is_wp_error( $payload ) ? $payload : self::VERSION_PREFIX . self::encode_base64url( $payload );
    }

    public static function open( $ciphertext, $purpose ) {
        if ( ! self::supports_purpose( $purpose ) ) {
            return self::error( 'invalid_purpose', __( 'MoraWP cannot decrypt this value for an unsupported purpose.', 'mora-ai' ) );
        }

        $payload = self::decode_envelope( $ciphertext );
        if ( is_wp_error( $payload ) ) {
            return $payload;
        }

        $key = self::derive_key( $purpose );
        if ( is_wp_error( $key ) ) {
            return $key;
        }

        return self::open_payload( $payload, $key );
    }

    private static function validate_plaintext_request( $plaintext, $purpose ) {
        if ( ! self::supports_purpose( $purpose ) ) {
            return self::error( 'invalid_purpose', __( 'MoraWP cannot encrypt this value for an unsupported purpose.', 'mora-ai' ) );
        }
        if ( ! is_string( $plaintext ) ) {
            return self::error( 'invalid_plaintext', __( 'MoraWP could not encrypt an invalid value.', 'mora-ai' ) );
        }
        if ( strlen( $plaintext ) > self::MAX_PLAINTEXT_BYTES ) {
            return self::error( 'plaintext_too_large', __( 'MoraWP could not encrypt a value that exceeds its size limit.', 'mora-ai' ) );
        }

        return true;
    }

    private static function seal_payload( $plaintext, $purpose ) {
        $key = self::derive_key( $purpose );
        return is_wp_error( $key ) ? $key : self::encrypt_payload( $plaintext, $key );
    }

    private static function encrypt_payload( $plaintext, $key ) {
        $backend = self::backend();
        if ( is_wp_error( $backend ) ) {
            return $backend;
        }

        $nonce = self::secure_nonce();
        if ( is_wp_error( $nonce ) ) {
            return $nonce;
        }
        try {
            $sealed = self::encrypt( $backend, $plaintext, $nonce, $key );
        } catch ( \Throwable $exception ) {
            return self::error( 'encryption_failed', __( 'MoraWP could not encrypt this value.', 'mora-ai' ) );
        }
        if ( ! is_string( $sealed ) ) {
            return self::error( 'encryption_failed', __( 'MoraWP could not encrypt this value.', 'mora-ai' ) );
        }

        return $nonce . $sealed;
    }

    private static function secure_nonce() {
        try {
            return random_bytes( self::NONCE_BYTES );
        } catch ( \Exception $exception ) {
            return self::error( 'randomness_unavailable', __( 'MoraWP could not obtain secure randomness.', 'mora-ai' ) );
        }
    }

    private static function open_payload( $payload, $key ) {
        $backend = self::backend();
        if ( is_wp_error( $backend ) ) {
            return $backend;
        }

        $nonce = substr( $payload, 0, self::NONCE_BYTES );
        $sealed = substr( $payload, self::NONCE_BYTES );
        try {
            $plaintext = self::decrypt( $backend, $sealed, $nonce, $key );
        } catch ( \Throwable $exception ) {
            return self::authentication_error();
        }

        return is_string( $plaintext ) ? $plaintext : self::authentication_error();
    }

    public static function is_envelope( $value ) {
        return is_string( $value ) && 0 === strpos( $value, self::ENVELOPE_PREFIX );
    }

    private static function supports_purpose( $purpose ) {
        return in_array( $purpose, array( 'runtime-secret', 'admin-session-token', 'identity-callback', 'identity-cancellation', 'website-setup-token', 'wordpress-signing-lifecycle', 'wordpress-signing-confirm-token' ), true );
    }

    private static function derive_key( $purpose ) {
        if ( ! function_exists( 'hash_hkdf' ) ) {
            return self::error( 'key_derivation_unavailable', __( 'MoraWP cannot derive its encryption key on this server.', 'mora-ai' ) );
        }
        $materials = self::configured_key_material();
        if ( is_wp_error( $materials ) ) {
            return $materials;
        }

        $key = hash_hkdf( 'sha256', $materials['key'], self::KEY_BYTES, self::VERSION_PREFIX . $purpose, $materials['salt'] );
        if ( ! is_string( $key ) || self::KEY_BYTES !== strlen( $key ) ) {
            return self::error( 'key_derivation_unavailable', __( 'MoraWP cannot derive its encryption key on this server.', 'mora-ai' ) );
        }

        return $key;
    }

    private static function configured_key_material() {
        if ( ! defined( 'SECURE_AUTH_KEY' ) || ! defined( 'SECURE_AUTH_SALT' ) ) {
            return self::invalid_key_error();
        }

        $auth_key = constant( 'SECURE_AUTH_KEY' );
        $auth_salt = constant( 'SECURE_AUTH_SALT' );
        if ( ! self::is_strong_key_material( $auth_key )
            || ! self::is_strong_key_material( $auth_salt )
            || hash_equals( $auth_key, $auth_salt ) ) {
            return self::invalid_key_error();
        }

        return array( 'key' => $auth_key, 'salt' => $auth_salt );
    }

    private static function is_strong_key_material( $secret ) {
        if ( ! is_string( $secret ) || self::is_placeholder_secret( $secret ) || strlen( $secret ) < 32 ) {
            return false;
        }

        return 1 !== preg_match( '/\A(.)\1+\z/s', $secret );
    }

    private static function is_placeholder_secret( $secret ) {
        $normalized_secret = self::normalize_secret_words( $secret );
        return in_array( $normalized_secret, self::PLACEHOLDER_SECRETS, true );
    }

    private static function normalize_secret_words( $secret ) {
        return strtolower( preg_replace( '/[^a-z0-9]+/i', '', $secret ) );
    }

    private static function backend() {
        if ( function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'sodium_crypto_secretbox_open' ) ) {
            return 'native';
        }
        if ( class_exists( 'ParagonIE_Sodium_Compat', false )
            && is_callable( array( 'ParagonIE_Sodium_Compat', 'crypto_secretbox' ) )
            && is_callable( array( 'ParagonIE_Sodium_Compat', 'crypto_secretbox_open' ) ) ) {
            return 'wordpress-compat';
        }

        return self::error( 'backend_unavailable', __( 'MoraWP encryption is unavailable on this server.', 'mora-ai' ) );
    }

    private static function encrypt( $backend, $plaintext, $nonce, $key ) {
        if ( 'native' === $backend ) {
            return sodium_crypto_secretbox( $plaintext, $nonce, $key );
        }

        return ParagonIE_Sodium_Compat::crypto_secretbox( $plaintext, $nonce, $key );
    }

    private static function decrypt( $backend, $ciphertext, $nonce, $key ) {
        if ( 'native' === $backend ) {
            return sodium_crypto_secretbox_open( $ciphertext, $nonce, $key );
        }

        return ParagonIE_Sodium_Compat::crypto_secretbox_open( $ciphertext, $nonce, $key );
    }

    private static function decode_envelope( $envelope ) {
        if ( ! is_string( $envelope ) || strlen( $envelope ) > strlen( self::VERSION_PREFIX ) + self::MAX_ENCODED_BYTES
            || 0 !== strpos( $envelope, self::ENVELOPE_PREFIX ) ) {
            return self::malformed_envelope_error();
        }

        $encoded = self::current_version_payload( substr( $envelope, strlen( self::ENVELOPE_PREFIX ) ) );
        if ( is_wp_error( $encoded ) ) {
            return $encoded;
        }
        $payload = self::decode_base64url( $encoded );
        if ( is_wp_error( $payload ) ) {
            return self::malformed_envelope_error();
        }
        if ( strlen( $payload ) < self::NONCE_BYTES + self::MAC_BYTES
            || strlen( $payload ) > self::MAX_CIPHERTEXT_BYTES ) {
            return self::malformed_envelope_error();
        }

        return $payload;
    }

    private static function current_version_payload( $versioned_payload ) {
        if ( 1 !== preg_match( '/\Av([0-9]+):(.*)\z/sD', $versioned_payload, $parts ) ) {
            return self::malformed_envelope_error();
        }
        if ( '1' !== $parts[1] ) {
            return self::error( 'unsupported_version', __( 'MoraWP cannot open this secret format version.', 'mora-ai' ) );
        }

        return $parts[2];
    }

    private static function encode_base64url( $bytes ) {
        return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
    }

    private static function decode_base64url( $encoded ) {
        if ( ! is_string( $encoded ) || '' === $encoded || strlen( $encoded ) > self::MAX_ENCODED_BYTES
            || 1 !== preg_match( '/\A[A-Za-z0-9_-]+\z/D', $encoded ) || 1 === strlen( $encoded ) % 4 ) {
            return self::malformed_envelope_error();
        }

        $base64 = strtr( $encoded, '-_', '+/' );
        $remainder = strlen( $base64 ) % 4;
        if ( 0 !== $remainder ) {
            $base64 .= str_repeat( '=', 4 - $remainder );
        }

        $decoded = base64_decode( $base64, true );
        return is_string( $decoded ) && self::encode_base64url( $decoded ) === $encoded
            ? $decoded
            : self::malformed_envelope_error();
    }

    private static function invalid_key_error() {
        return self::error( 'invalid_key', __( 'MoraWP requires strong, explicit WordPress SECURE_AUTH_KEY and SECURE_AUTH_SALT values.', 'mora-ai' ) );
    }

    private static function malformed_envelope_error() {
        return self::error( 'malformed_envelope', __( 'MoraWP could not open an invalid encrypted value.', 'mora-ai' ) );
    }

    private static function authentication_error() {
        return self::error( 'authentication_failed', __( 'MoraWP could not authenticate this encrypted value.', 'mora-ai' ) );
    }

    private static function error( $reason, $message ) {
        return new WP_Error( 'morawp_secret_box_' . $reason, $message );
    }
}
