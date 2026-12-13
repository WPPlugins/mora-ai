<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Morawp_Connection_State {

    private static function clear_signing_nonces( $settings, $recovery ) {
        require_once __DIR__ . '/class-signing-connection.php';
        if ( ! Morawp_Signing_Connection::is_binding( $settings ) && ! Morawp_Signing_Connection::is_binding( $recovery['previous_settings'] ?? array() ) ) {
            return true;
        }
        return Morawp_Signing_Connection::clear_nonces();
    }

    const RECOVERY_OPTION = 'morawp_connection_recovery';
    const STATE_LOCK = 'morawp_connection_state_lock';

    public static function clear( $expected = array(), $capture_signing_disconnect = false ) {
        $lock = Morawp_Persistence::acquire_lock( self::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }

        try {
            return self::clear_owned( $expected, $lock, $capture_signing_disconnect );
        } finally {
            Morawp_Persistence::release_lock( self::STATE_LOCK, $lock );
        }
    }

    public static function clear_owned( $expected, $lock, $capture_signing_disconnect = false ) {
        if ( ! Morawp_Persistence::verify_lock( self::STATE_LOCK, $lock ) ) {
            return Morawp_Persistence::concurrent_write_error();
        }
        $settings_snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
        if ( is_wp_error( $settings_snapshot ) ) {
            return $settings_snapshot;
        }
        $matches = is_array( $expected ) && array_key_exists( 'settings_raw', $expected )
            ? $expected['settings_raw'] === $settings_snapshot['raw']
            : Morawp_Connection_Service::response_matches_expected_for_state( $settings_snapshot['value'], $expected );
        if ( ! $matches ) {
            return new WP_Error(
                'morawp_connection_superseded',
                __( 'MoraWP connection state changed while the status refresh ran; the refresh result was discarded.', 'mora-ai' )
            );
        }

        // Advance the attempt fence before touching credentials: an
        // in-flight completion still inside its Gateway network phase
        // must settle as superseded instead of resurrecting the cleared
        // connection.
        $attempt_seq = Morawp_Connection_Service::advance_attempt_sequence( $lock, true );
        if ( is_wp_error( $attempt_seq ) ) {
            return $attempt_seq;
        }

        $settings_snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
        if ( is_wp_error( $settings_snapshot ) ) {
            return $settings_snapshot;
        }
        $settings = is_array( $settings_snapshot['value'] ) ? $settings_snapshot['value'] : array();

        $recovery_snapshot = Morawp_Persistence::read_option_snapshot( self::RECOVERY_OPTION, array() );
        if ( is_wp_error( $recovery_snapshot ) ) {
            return $recovery_snapshot;
        }
        $recovery = is_array( $recovery_snapshot['value'] ) ? $recovery_snapshot['value'] : array();

        if ( self::revoke_application_password_records( self::application_password_records( $settings, $recovery ), $lock ) ) {
            return self::password_revocation_failed();
        }

        $settings_cleared = Morawp_Persistence::delete_option_owned( $settings_snapshot, self::STATE_LOCK, $lock );
        if ( is_wp_error( $settings_cleared ) ) {
            return $settings_cleared;
        }
        $pending_snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_pending_connection', array() );
        if ( is_wp_error( $pending_snapshot ) ) {
            return $pending_snapshot;
        }
        $pending_cleared = Morawp_Persistence::delete_option_owned( $pending_snapshot, self::STATE_LOCK, $lock );
        if ( is_wp_error( $pending_cleared ) ) {
            return $pending_cleared;
        }
        $recovery_cleared = Morawp_Persistence::delete_option_owned( $recovery_snapshot, self::STATE_LOCK, $lock );
        if ( is_wp_error( $recovery_cleared ) ) {
            return $recovery_cleared;
        }

        // A failed sweep leaves replay rows for the existing expiry cleanup.
        self::clear_signing_nonces( $settings, $recovery );

        if ( ! $capture_signing_disconnect ) {
            return true;
        }
        if ( ! Morawp_Signing_Connection::is_binding( $settings ) ) {
            return array();
        }

        $candidate_id = $settings['connection_request_id'] ?? '';
        $previous = $recovery['previous_settings'] ?? array();
        $has_previous = self::is_staged_signing_binding( $settings )
            && ( $recovery['connection_request_id'] ?? null ) === $candidate_id
            && Morawp_Signing_Connection::is_binding( $previous )
            && ! empty( $previous['site_id'] ) && ! empty( $previous['connection_request_id'] )
            && $candidate_id !== $previous['connection_request_id']
            && 'staged' !== ( $previous['remote_credential_state'] ?? null );
        return array( 'candidate' => $settings, 'previous' => $has_previous ? $previous : null );
    }

    private static function password_revocation_failed() {
        return new WP_Error(
            'morawp_application_password_revocation_failed',
            __( 'Mora AI could not revoke every WordPress Application Password. Try disconnecting again.', 'mora-ai' )
        );
    }

    /** Collect only credentials attributed by the stored direct-edition connection. */
    public static function application_password_records( $settings, $recovery = array() ) {
        $records = is_array( $recovery['pending_revocations'] ?? null ) ? $recovery['pending_revocations'] : array();
        foreach ( array( $settings, $recovery['previous_settings'] ?? array() ) as $binding ) {
            if ( is_array( $binding['revocation_pending'] ?? null ) ) {
                $records = array_merge( $records, $binding['revocation_pending'] );
            }
            $records[] = array(
                'user_id' => $binding['application_password_user_id'] ?? 0,
                'uuid' => $binding['application_password_uuid'] ?? '',
            );
        }
        $records[] = array(
            'user_id' => $recovery['new_application_password_user_id'] ?? 0,
            'uuid' => $recovery['new_application_password_uuid'] ?? '',
        );

        $unique = array();
        foreach ( $records as $record ) {
            $uuid = is_string( $record['uuid'] ?? null ) ? sanitize_text_field( $record['uuid'] ) : '';
            if ( '' !== $uuid ) {
                $user_id = absint( $record['user_id'] ?? 0 );
                $unique[ $user_id . ':' . $uuid ] = array( 'user_id' => $user_id, 'uuid' => $uuid );
            }
        }
        return array_values( $unique );
    }

    public static function revoke_application_password_records( $records, $lock = null ) {
        if ( ! class_exists( 'WP_Application_Passwords' ) ) {
            return $records;
        }
        $remaining = array();
        foreach ( $records as $record ) {
            try {
                if ( 0 === $record['user_id'] ) {
                    $owner = self::application_password_owner( $record['uuid'] );
                    if ( is_wp_error( $owner ) ) {
                        $remaining[] = $record;
                        continue;
                    }
                    if ( 0 === $owner ) {
                        continue;
                    }
                    $record['user_id'] = $owner;
                }
                if ( null !== $lock && ! Morawp_Persistence::verify_lock( self::STATE_LOCK, $lock ) ) {
                    $remaining[] = $record;
                    continue;
                }
                $revoked = WP_Application_Passwords::delete_application_password( $record['user_id'], $record['uuid'] );
                if ( true === $revoked || ( is_wp_error( $revoked ) && 'application_password_not_found' === $revoked->get_error_code() ) ) {
                    continue;
                }
            } catch ( Throwable $exception ) {
                // Keep the exact credential reference if a WordPress deletion hook fails.
            }
            $remaining[] = $record;
        }
        return $remaining;
    }

    /** Recover legacy ownership without attributing a credential to the current operator. */
    private static function application_password_owner( $uuid ) {
        global $wpdb;
        if ( '' === $uuid ) {
            return 0;
        }
        if ( ! class_exists( 'WP_Application_Passwords' ) ) {
            return new WP_Error( 'morawp_credential_owner_unavailable', __( 'MoraWP could not determine the Application Password owner.', 'mora-ai' ) );
        }
        $owner = 0;
        $offset = 0;
        $deadline = microtime( true ) + 2;
        do {
            $wpdb->last_error = '';
            $users = get_users( array(
                'blog_id' => 0,
                'fields' => 'ID',
                'number' => 100,
                'offset' => $offset,
                'orderby' => 'ID',
                'order' => 'ASC',
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Legacy owner recovery must find the exact credential, including users whose role or site membership changed.
                'meta_key' => '_application_passwords',
                'meta_value' => $uuid,
                'meta_compare' => 'LIKE',
                'count_total' => false,
            ) );
            if ( ! is_array( $users ) || '' !== $wpdb->last_error ) {
                return new WP_Error( 'morawp_credential_owner_unavailable', __( 'MoraWP could not determine the Application Password owner.', 'mora-ai' ) );
            }
            foreach ( $users as $user_id ) {
                if ( is_array( WP_Application_Passwords::get_user_application_password( $user_id, $uuid ) ) ) {
                    if ( 0 !== $owner && $owner !== (int) $user_id ) {
                        return new WP_Error( 'morawp_credential_owner_ambiguous', __( 'MoraWP found more than one Application Password owner.', 'mora-ai' ) );
                    }
                    $owner = (int) $user_id;
                }
            }
            if ( '' !== $wpdb->last_error ) {
                return new WP_Error( 'morawp_credential_owner_unavailable', __( 'MoraWP could not determine the Application Password owner.', 'mora-ai' ) );
            }
            $offset += 100;
            if ( count( $users ) === 100 && ( $offset >= 1000 || microtime( true ) >= $deadline ) ) {
                return new WP_Error( 'morawp_credential_owner_unavailable', __( 'The legacy Application Password owner scan reached its work budget. The credential remains pending revocation.', 'mora-ai' ) );
            }
        } while ( count( $users ) === 100 );
        return $owner;
    }

    /** Gateway can surrender the binding it used, independently of local approval attempts. */
    public static function surrender( $authenticated ) {
        require_once __DIR__ . '/class-signing-connection.php';
        $lock = Morawp_Persistence::acquire_lock( self::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            $snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
            if ( is_wp_error( $snapshot ) ) {
                return $snapshot;
            }
            $current = $snapshot['value'];
            if ( ! Morawp_Signing_Connection::is_binding( $current )
                || ! Morawp_Signing_Connection::is_binding( $authenticated )
                || self::binding_identity( $current ) !== self::binding_identity( $authenticated ) ) {
                return new WP_Error( 'morawp_connection_superseded', __( 'The connection changed during the refresh. Reload this page.', 'mora-ai' ) );
            }
            $pending = self::application_password_records( array( 'revocation_pending' => $current['revocation_pending'] ?? array() ) );
            if ( self::revoke_application_password_records( $pending, $lock ) ) {
                return self::password_revocation_failed();
            }
            return Morawp_Persistence::delete_option_owned( $snapshot, self::STATE_LOCK, $lock );
        } finally {
            Morawp_Persistence::release_lock( self::STATE_LOCK, $lock );
        }
    }

    public static function binding_identity( $settings ) {
        $fields = array(
            'connection_request_id', 'connection_epoch', 'site_id', 'gateway_url',
            'signing_request_key_id', 'signing_request_public_key', 'signing_lifecycle_key_id',
        );
        return array_replace( array_fill_keys( $fields, null ), array_intersect_key( $settings, array_flip( $fields ) ) );
    }

    public static function is_staged_signing_binding( $settings ) {
        require_once __DIR__ . '/class-signing-connection.php';
        return 'staged' === ( $settings['remote_credential_state'] ?? null )
            && ! empty( $settings['connection_request_id'] )
            && Morawp_Signing_Connection::is_binding( $settings );
    }

}

/** Keeps clone decisions replay-safe across connection replacement. */
final class Morawp_Connection_Identity {
    const OPTION = 'morawp_identity_receipts';
    const PROOF_PURPOSE = 'identity-callback';
    const MAX_NONCES = 2048;
    const MAX_DECISIONS = 50;

    private static function refusal() {
        return new WP_Error( 'morawp_identity_refused', __( 'MoraWP identity proof does not match the current connection request.', 'mora-ai' ), array( 'status' => 403 ) );
    }

    private static function token( $token ) {
        return is_string( $token ) && 1 === preg_match( '/^[a-zA-Z0-9_-]{1,120}$/D', $token );
    }

    private static function uuid( $uuid ) {
        return is_string( $uuid ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid );
    }

    private static function valid_envelope( $payload ) {
        return is_array( $payload ) && is_string( $payload['message'] ?? null ) && strlen( $payload['message'] ) <= 4096
            && is_string( $payload['signature'] ?? null ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $payload['signature'] );
    }

    private static function valid_command_binding( $command ) {
        return is_array( $command ) && self::token( $command['connectionRequestId'] ?? null )
            && ( ! isset( $command['identityRequestRevision'] ) || self::uuid( $command['identityRequestRevision'] ) )
            && self::token( $command['nonce'] ?? null ) && self::token( $command['expectedInstanceId'] ?? null )
            && is_int( $command['timestamp'] ?? null ) && $command['timestamp'] > 0
            && abs( time() - $command['timestamp'] ) <= 300;
    }

    private static function command( $payload ) {
        if ( ! self::valid_envelope( $payload ) ) {
            return self::refusal();
        }
        $command = json_decode( $payload['message'], true );
        if ( ! self::valid_command_binding( $command ) ) {
            return self::refusal();
        }
        if ( 'replace_instance_id' === ( $command['command'] ?? null ) ) {
            return self::uuid( $command['replacementInstanceId'] ?? null ) && self::uuid( $command['decisionId'] ?? null )
                && $command['expectedInstanceId'] !== $command['replacementInstanceId'] ? $command : self::refusal();
        }
        // Receipts are looked up by decisionId before the signature is checked,
        // so a probe may carry one only in the shape the journal keys use.
        return 'probe' === ( $command['command'] ?? null )
            && ( ! array_key_exists( 'decisionId', $command ) || self::uuid( $command['decisionId'] ) )
            ? $command : self::refusal();
    }

    public static function authenticate( $payload ) {
        $command = self::command( $payload );
        if ( is_wp_error( $command ) ) {
            return $command;
        }
        $pending = Morawp_Persistence::read_option_value( 'morawp_pending_connection', array() );
        $journal = Morawp_Persistence::read_option_value( self::OPTION, array() );
        if ( is_wp_error( $pending ) || is_wp_error( $journal ) ) {
            return is_wp_error( $pending ) ? $pending : $journal;
        }
        $proof = self::callback_proof( $command, $pending, $journal );
        if ( is_wp_error( $proof ) ) {
            return $proof;
        }
        $signature = hash_hmac( 'sha256', "request\n" . $payload['message'], $proof['callback_secret'] );
        return hash_equals( $signature, $payload['signature'] ) ? array( 'command' => $command, 'proof' => $proof ) : self::refusal();
    }

    private static function callback_proof( $command, $pending, $journal ) {
        $receipt = $journal['decisions'][ $command['decisionId'] ?? '' ] ?? null;
        if ( is_array( $receipt ) && self::same_command( $receipt, $command ) ) {
            $proof = $receipt['proof'] ?? array();
            $secret = Morawp_Secret_Box::open( $proof['callback_secret'] ?? '', self::PROOF_PURPOSE );
            if ( is_wp_error( $secret ) ) {
                return self::refusal();
            }
            $proof['callback_secret'] = $secret;
        } else {
            $proof = $pending;
        }
        if ( ! is_array( $proof ) || ( $proof['connection_request_id'] ?? null ) !== $command['connectionRequestId']
            || ( isset( $command['identityRequestRevision'], $proof['identity_request_revision'] )
                && '' !== $proof['identity_request_revision'] && $proof['identity_request_revision'] !== $command['identityRequestRevision'] )
            || ! is_string( $proof['callback_secret'] ?? null ) || '' === $proof['callback_secret']
            || self::proof_expired( $proof ) ) {
            return self::refusal();
        }
        return $proof;
    }

    private static function same_command( $receipt, $command ) {
        return 'replace_instance_id' === $command['command']
            && $receipt['expectedInstanceId'] === $command['expectedInstanceId']
            && $receipt['pluginInstanceId'] === $command['replacementInstanceId']
            && ( $receipt['proof']['connection_request_id'] ?? null ) === $command['connectionRequestId'];
    }

    public static function execute( $payload ) {
        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            return self::execute_owned( $payload, $lock );
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    private static function execute_owned( $payload, $lock ) {
        $authenticated = self::authenticate( $payload );
        if ( is_wp_error( $authenticated ) ) {
            return $authenticated;
        }
        $command = $authenticated['command'];
        $snapshot = self::journal_snapshot( $lock );
        if ( is_wp_error( $snapshot ) ) {
            return $snapshot;
        }
        $journal = self::without_expired_proofs( $snapshot['value'] );
        $receipt = $journal['decisions'][ $command['decisionId'] ?? '' ] ?? null;
        $repeated = is_array( $receipt ) && self::same_command( $receipt, $command );
        $current = $repeated ? true : self::pending_is_current( $authenticated['proof'] );
        if ( true !== $current ) {
            return is_wp_error( $current ) ? $current : self::refusal();
        }
        $nonces = self::consumed_nonces( $journal, $command );
        if ( is_wp_error( $nonces ) ) {
            return $nonces;
        }
        $journal['nonces'] = $nonces;
        return self::command_response_owned( $authenticated, $snapshot, $journal, $lock );
    }

    private static function pending_is_current( $proof ) {
        $sequence = Morawp_Persistence::read_option_value( Morawp_Connection_Service::ATTEMPT_SEQ_OPTION, 0 );
        $settings = Morawp_Persistence::read_option_value( 'morawp_settings', array() );
        if ( is_wp_error( $sequence ) || is_wp_error( $settings ) ) {
            return is_wp_error( $sequence ) ? $sequence : $settings;
        }
        $current = max( absint( $sequence ), absint( $settings['connection_attempt_seq'] ?? 0 ) );
        return absint( $proof['attempt_seq'] ?? 0 ) === $current
            && ( $settings['connection_request_id'] ?? '' ) !== $proof['connection_request_id'];
    }

    private static function consumed_nonces( $journal, $command ) {
        $nonces = array_filter( $journal['nonces'] ?? array(), static function( $expires_at ) { return $expires_at >= time(); } );
        $key = hash( 'sha256', $command['connectionRequestId'] . "\n" . $command['nonce'] );
        if ( isset( $nonces[ $key ] ) || count( $nonces ) >= self::MAX_NONCES ) {
            return self::refusal();
        }
        // Retain nonce claims through the full acceptance window of future-skewed signatures.
        $nonces[ $key ] = $command['timestamp'] + 300;
        return $nonces;
    }

    private static function command_response_owned( $authenticated, $snapshot, $journal, $lock ) {
        $command = $authenticated['command'];
        $receipt = $journal['decisions'][ $command['decisionId'] ?? '' ] ?? null;
        if ( is_array( $receipt ) && self::same_command( $receipt, $command ) ) {
            if ( ! self::local_url_matches( $receipt['siteUrl'] ) ) {
                return self::refusal();
            }
            $stored = self::write_journal( $snapshot, $journal, $lock );
            if ( is_wp_error( $stored ) ) {
                return $stored;
            }
            return self::signed_response( $authenticated, $receipt );
        }
        $current_id = Morawp_Persistence::read_option_value( 'morawp_instance_id', '' );
        if ( is_wp_error( $current_id ) || $current_id !== $command['expectedInstanceId'] ) {
            return is_wp_error( $current_id ) ? $current_id : self::refusal();
        }
        if ( 'probe' === $command['command'] ) {
            $stored = self::write_journal( $snapshot, $journal, $lock );
            return is_wp_error( $stored ) ? $stored : self::signed_response( $authenticated, array( 'pluginInstanceId' => $command['expectedInstanceId'], 'siteUrl' => Morawp_Gateway_Client::reported_site_url() ) );
        }
        return self::replace_pending_owned( $authenticated, $snapshot, $journal, $lock );
    }

    private static function replace_pending_owned( $authenticated, $snapshot, $journal, $lock ) {
        $command = $authenticated['command'];
        $receipt = self::pending_replacement_receipt( $authenticated );
        if ( is_wp_error( $receipt ) ) {
            return $receipt;
        }
        $receipt['sequence'] = absint( $authenticated['proof']['attempt_seq'] ?? 0 );
        $stored = self::record_proposal( $command['decisionId'], $receipt, $snapshot, $journal, $lock );
        if ( is_wp_error( $stored ) ) {
            return $stored;
        }
        // Sign the identity that is actually installed while approval is pending.
        return self::signed_response( $authenticated, array( 'pluginInstanceId' => $command['expectedInstanceId'] ) )
            + array( 'pendingLocalApproval' => true );
    }

    private static function record_proposal( $decision_id, $receipt, $snapshot, $journal, $lock ) {
        if ( isset( $journal['decisions'][ $decision_id ] ) ) {
            return self::refusal();
        }
        $proposal = $journal['proposal'] ?? array();
        if ( $decision_id === ( $proposal['decisionId'] ?? null ) ) {
            if ( $receipt['sequence'] < $proposal['sequence'] ) {
                return self::refusal();
            }
            foreach ( array( 'expectedInstanceId', 'pluginInstanceId', 'siteUrl' ) as $field ) {
                if ( $proposal[ $field ] !== $receipt[ $field ] ) {
                    return self::refusal();
                }
            }
            // Signed sync can repeat a proposal without a proof. Keep the previous proof only for the same attempt.
            if ( $proposal['sequence'] === $receipt['sequence'] ) {
                $receipt += $proposal;
            }
        }
        $journal['proposal'] = array( 'decisionId' => $decision_id ) + $receipt;
        return self::write_journal( $snapshot, $journal, $lock );
    }

    private static function pending_replacement_receipt( $authenticated ) {
        $command = $authenticated['command'];
        $proof = $authenticated['proof'];
        $secret = Morawp_Secret_Box::seal( $proof['callback_secret'], self::PROOF_PURPOSE );
        if ( is_wp_error( $secret ) ) {
            return $secret;
        }
        $proof['callback_secret'] = $secret;
        return array(
            'expectedInstanceId' => $command['expectedInstanceId'],
            'pluginInstanceId' => $command['replacementInstanceId'],
            'siteUrl' => Morawp_Gateway_Client::reported_site_url(),
            'proof' => $proof,
            'gateway_url' => $proof['gateway_url'],
        );
    }

    private static function signed_response( $authenticated, $receipt ) {
        $command = $authenticated['command'];
        $message = implode( "\n", array( 'response', $command['nonce'], $command['connectionRequestId'], $receipt['pluginInstanceId'], Morawp_Gateway_Client::reported_site_url() ) );
        return array(
            'pluginInstanceId' => $receipt['pluginInstanceId'],
            'siteUrl' => Morawp_Gateway_Client::reported_site_url(),
            'signature' => hash_hmac( 'sha256', $message, $authenticated['proof']['callback_secret'] ),
        );
    }

    private static function journal_snapshot( $lock ) {
        $snapshot = Morawp_Persistence::read_option_snapshot( self::OPTION, false );
        if ( is_wp_error( $snapshot ) ) {
            return $snapshot;
        }
        if ( $snapshot['exists'] ) {
            return is_array( $snapshot['value'] ) ? $snapshot : self::refusal();
        }
        $created = Morawp_Persistence::insert_option_owned( $snapshot, array(), Morawp_Connection_State::STATE_LOCK, $lock );
        return is_wp_error( $created ) ? $created : Morawp_Persistence::read_option_snapshot( self::OPTION, array() );
    }

    private static function proof_expired( $proof ) {
        $expires_at = $proof['expires_at'] ?? null;
        $expires = is_string( $expires_at ) ? strtotime( $expires_at ) : false;
        return false === $expires || $expires <= time();
    }

    private static function without_expired_proofs( $journal ) {
        foreach ( $journal['decisions'] ?? array() as $decision_id => $receipt ) {
            if ( isset( $receipt['proof'] ) && self::proof_expired( $receipt['proof'] ) ) {
                unset( $journal['decisions'][ $decision_id ]['proof'] );
            }
        }
        if ( isset( $journal['decisions'] ) ) {
            $journal['decisions'] = array_slice( $journal['decisions'], -self::MAX_DECISIONS, null, true );
        }
        return $journal;
    }

    private static function write_journal( $snapshot, $journal, $lock ) {
        $stored = Morawp_Persistence::update_option_owned( $snapshot, self::without_expired_proofs( $journal ), Morawp_Connection_State::STATE_LOCK, $lock );
        return true === $stored ? true : ( is_wp_error( $stored ) ? $stored : Morawp_Persistence::concurrent_write_error() );
    }

    public static function sync_instance_id( $settings ) {
        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            $current = Morawp_Persistence::read_option_value( 'morawp_settings', array() );
            if ( is_wp_error( $current ) ) {
                return $current;
            }
            if ( ! empty( $current['identity_replacement_pending'] ) ) {
                return self::refusal();
            }
            if ( ! Morawp_Connection_Service::response_matches_expected_for_state( $current, Morawp_Connection_Service::sync_expectation( $settings ) ) ) {
                // An administrator recovering an ambiguous confirm syncs the saved candidate.
                $pending = Morawp_Persistence::read_option_value( 'morawp_pending_connection', array() );
                if ( is_wp_error( $pending ) ) {
                    return $pending;
                }
                $candidate = $pending['activation'] ?? array();
                if ( ! $candidate || Morawp_Connection_State::binding_identity( $candidate ) !== Morawp_Connection_State::binding_identity( $settings )
                    || (int) ( $candidate['signing_user_id'] ?? 0 ) !== get_current_user_id() ) {
                    return self::refusal();
                }
            }
            return Morawp_Gateway_Client::require_plugin_instance_id();
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    public static function apply_sync_action( $action, $expected ) {
        if ( ! is_array( $action ) || ! self::uuid( $action['decisionId'] ?? null ) ) {
            return self::refusal();
        }
        if ( 'owner_decision_required' === ( $action['type'] ?? null ) ) {
            return array( 'ownerDecisionRequired' => true );
        }
        if ( 'replace_instance_id' !== ( $action['type'] ?? null ) || true !== ( $action['requiresReconnect'] ?? null )
            || ! self::uuid( $action['pluginInstanceId'] ?? null ) || ! self::local_url_matches( $action['siteUrl'] ?? null ) ) {
            return self::refusal();
        }
        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            return self::sync_replacement_owned( $action, $expected, $lock );
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    /** Gateway echoes the address this plugin reported, so compare with the same form. */
    private static function local_url_matches( $url ) {
        require_once __DIR__ . '/class-site-identity-url.php';
        $normalized = Morawp_Site_Identity_Url::normalize( $url );
        return null !== $normalized && $normalized === Morawp_Site_Identity_Url::normalize( Morawp_Gateway_Client::reported_site_url() );
    }

    private static function sync_replacement_owned( $action, $expected, $lock ) {
        $snapshot = self::journal_snapshot( $lock );
        if ( is_wp_error( $snapshot ) ) {
            return $snapshot;
        }
        $journal = self::without_expired_proofs( $snapshot['value'] );
        $receipt = $journal['decisions'][ $action['decisionId'] ] ?? null;
        if ( is_array( $receipt ) ) {
            return $receipt['pluginInstanceId'] === $action['pluginInstanceId'] && self::local_url_matches( $receipt['siteUrl'] )
                ? array( 'repeated' => true ) : self::refusal();
        }
        $settings = Morawp_Persistence::read_option_value( 'morawp_settings', array() );
        if ( is_wp_error( $settings ) ) {
            return $settings;
        }
        if ( empty( $expected ) || ! Morawp_Connection_Service::response_matches_expected_for_state( $settings, $expected ) ) {
            return self::refusal();
        }
        $plugin_instance_id = Morawp_Persistence::read_option_value( 'morawp_instance_id', '' );
        if ( ! self::token( $plugin_instance_id ) || $plugin_instance_id === $action['pluginInstanceId'] ) {
            return is_wp_error( $plugin_instance_id ) ? $plugin_instance_id : self::refusal();
        }
        $receipt = array(
            'expectedInstanceId' => $plugin_instance_id,
            'pluginInstanceId' => $action['pluginInstanceId'],
            'siteUrl' => Morawp_Gateway_Client::reported_site_url(),
            'gateway_url' => Morawp_Gateway_Client::get_reconnect_gateway_url( $settings ),
            'sequence' => absint( $settings['connection_attempt_seq'] ?? 0 ),
        );
        $stored = self::record_proposal( $action['decisionId'], $receipt, $snapshot, $journal, $lock );
        return is_wp_error( $stored ) ? $stored : array( 'pendingLocalApproval' => true );
    }

    private static function proposal_matches( $proposal, $instance_id, $settings, $counter ) {
        return is_array( $proposal ) && is_array( $settings ) && ! is_wp_error( $counter )
            && $instance_id === $proposal['expectedInstanceId']
            && max( absint( $counter ), absint( $settings['connection_attempt_seq'] ?? 0 ) ) === $proposal['sequence']
            && self::local_url_matches( $proposal['siteUrl'] );
    }

    public static function reconnect_nonce_action( $decision_id ) {
        return $decision_id ? 'morawp_reconnect_' . $decision_id : 'morawp_reconnect';
    }

    public static function pending_decision() {
        $journal = Morawp_Persistence::read_option_value( self::OPTION, array() );
        if ( ! is_array( $journal ) || empty( $journal['proposal'] ) ) {
            return '';
        }
        $proposal = $journal['proposal'];
        $instance_id = Morawp_Persistence::read_option_value( 'morawp_instance_id', '' );
        $settings = Morawp_Persistence::read_option_value( 'morawp_settings', array() );
        $counter = Morawp_Persistence::read_option_value( Morawp_Connection_Service::ATTEMPT_SEQ_OPTION, 0 );
        return self::proposal_matches( $proposal, $instance_id, $settings, $counter ) ? $proposal['decisionId'] : '';
    }

    /** Called only by the local, nonce-checked wp-admin Reconnect action. */
    public static function approve_replacement_owned( $decision_id, $lock ) {
        $journal_snapshot = Morawp_Persistence::read_option_snapshot( self::OPTION, array() );
        if ( is_wp_error( $journal_snapshot ) ) {
            return $journal_snapshot;
        }
        $journal = $journal_snapshot['value'];
        $proposal = $journal['proposal'] ?? null;
        if ( ! $decision_id || $decision_id !== ( $proposal['decisionId'] ?? null ) ) {
            return self::refusal();
        }
        $snapshots = self::replacement_snapshots( $lock );
        if ( is_wp_error( $snapshots ) ) {
            return $snapshots;
        }
        $settings = $snapshots['morawp_settings']['value'];
        $counter = $snapshots[ Morawp_Connection_Service::ATTEMPT_SEQ_OPTION ]['value'];
        if ( ! self::proposal_matches( $proposal, $snapshots['morawp_instance_id']['value'], $settings, $counter ) ) {
            return self::refusal();
        }
        $sequence = $proposal['sequence'] + 1;
        unset( $journal['proposal'] );
        $journal['decisions'][ $decision_id ] = $proposal;

        // Fence in-flight callbacks and clear the old binding, pending approval
        // and recovery together with the instance ID change.
        $snapshots[ self::OPTION ] = $journal_snapshot;
        $changes = self::replacement_changes( $snapshots, array(
            'morawp_instance_id' => $proposal['pluginInstanceId'],
            'morawp_settings' => array( 'connection_attempt_seq' => $sequence ),
            Morawp_Connection_Service::ATTEMPT_SEQ_OPTION => $sequence,
            'morawp_pending_connection' => array(),
            Morawp_Connection_State::RECOVERY_OPTION => array(),
            self::OPTION => self::without_expired_proofs( $journal ),
        ) );
        $stored = Morawp_Persistence::update_options_owned( $changes, Morawp_Connection_State::STATE_LOCK, $lock );
        return is_wp_error( $stored ) ? $stored : array( 'gateway_url' => $proposal['gateway_url'], 'attempt_seq' => $sequence );
    }

    private static function replacement_snapshots( $lock ) {
        $snapshots = array();
        foreach ( array( 'morawp_instance_id', 'morawp_settings', Morawp_Connection_Service::ATTEMPT_SEQ_OPTION,
            'morawp_pending_connection', Morawp_Connection_State::RECOVERY_OPTION ) as $name ) {
            $snapshot = Morawp_Persistence::read_option_snapshot( $name, false );
            if ( is_wp_error( $snapshot ) ) {
                return $snapshot;
            }
            if ( ! $snapshot['exists'] ) {
                $initial = 'morawp_instance_id' === $name ? '' : ( Morawp_Connection_Service::ATTEMPT_SEQ_OPTION === $name ? 0 : array() );
                $created = Morawp_Persistence::insert_option_owned( $snapshot, $initial, Morawp_Connection_State::STATE_LOCK, $lock );
                if ( is_wp_error( $created ) ) {
                    return $created;
                }
                $snapshot = Morawp_Persistence::read_option_snapshot( $name, false );
                if ( is_wp_error( $snapshot ) ) {
                    return $snapshot;
                }
            }
            $secret_error = Morawp_Runtime_Secret_Storage::snapshot_error( $snapshot );
            if ( is_wp_error( $secret_error ) ) {
                return $secret_error;
            }
            if ( 'morawp_settings' === $name && ! is_array( $snapshot['value'] ) ) {
                return self::refusal();
            }
            $snapshots[ $name ] = $snapshot;
        }
        return $snapshots;
    }

    private static function replacement_changes( $snapshots, $replacements ) {
        $changes = array();
        foreach ( $replacements as $name => $replacement ) {
            $changes[ $name ] = array( 'snapshot' => $snapshots[ $name ], 'value' => $replacement );
        }
        return $changes;
    }
}
