<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-connection-access.php';
require_once __DIR__ . '/class-gateway-client.php';
class Morawp_Connection_Service {
    private const RECONNECT_FAILURE_REASONS = array( 'credential_missing', 'credential_invalid', 'plugin_disconnected', 'site_identity_mismatch' );

    private const CONFIRM_TOKEN_PURPOSE = 'wordpress-signing-confirm-token';

    const RECOVERY_OPTION = 'morawp_connection_recovery';
    const ATTEMPT_SEQ_OPTION = 'morawp_connection_attempt_seq';
    const VERIFICATION_STATES = array( 'healthy', 'degraded', 'offline', 'blocked', 'unknown', 'checking', 'deferred' );
    const AGENT_ACCESS_BLOCKS = array( 'workspace', 'website' );
    const VERIFICATION_FAILED_STATES = array( 'degraded', 'offline', 'blocked', 'deferred' );
    const VERIFICATION_FAILURE_REASONS = array(
        'request_blocked', 'credential_missing', 'credential_invalid', 'credential_unchecked',
        'plugin_unreachable', 'plugin_inactive', 'plugin_disconnected', 'site_identity_mismatch',
        'health_check_failed', 'probe_error', 'unknown_failure',
    );

    /** A runtime response may arrive after a newer connection has replaced it. */
    public static function clear_removed_connection( $settings ) {
        $cleared = Morawp_Connection_State::surrender( $settings );
        if ( is_wp_error( $cleared ) ) {
            return $cleared;
        }
        Morawp_Admin_Notices::queue(
            'site_removed_from_morawp',
            'warning',
            '',
            get_current_user_id() ?: absint( $settings['signing_user_id'] ?? 0 )
        );
        return true;
    }

    public static function is_reconnect_failure_reason( $reason ) {
        return in_array( $reason, self::RECONNECT_FAILURE_REASONS, true );
    }

    public static function requires_reconnect( $settings ) {
        require_once __DIR__ . '/class-connection-mode.php';
        if ( empty( $settings['connected'] ) ) {
            return false;
        }
        $verification = self::stored_verification( $settings );
        // Older plugin versions could save invalid; keep recognizing those records.
        $mode = Morawp_Connection_Mode::current();
        return ! $mode->matches_binding( $settings ) || $mode->credential_needs_reconnect( $settings )
            || 'revoked' === sanitize_key( $settings['remote_status'] ?? '' )
            || 'invalid' === ( $settings['remote_credential_state'] ?? '' )
            || self::is_reconnect_failure_reason( $verification['failureReason'] ?? null );
    }

    /** The last Gateway verification in settings, normalized, or null when none was stored. */
    public static function stored_verification( $settings ) {
        return isset( $settings['remote_verification'] ) && is_array( $settings['remote_verification'] )
            ? self::normalize_verification( $settings['remote_verification'] ) : null;
    }

    /**
     * $attempt carries the caller's fence: array( 'seq' => int ) allocated
     * by the admin connection-start flow. Completion segments that settle
     * local state require it to equal the durable attempt counter, so an
     * older attempt returning from Gateway network calls — or a completion
     * whose site was cleared meanwhile — can never overwrite a newer
     * completion or resurrect a cleared connection. Pending attempts saved
     * by earlier releases carry no sequence; they safely adopt the current
     * counter value.
     */
    public static function complete( $gateway_url, $connection_code, $connection_token, $user_id, $attempt = array() ) {
        require_once __DIR__ . '/class-connection-mode.php';
        $context = self::connection_context( $gateway_url, $connection_code, $connection_token, $user_id, $attempt );
        if ( is_wp_error( $context ) ) {
            return $context;
        }

        $fenced = self::attempt_fence_blocks( $context['attempt_seq'] );
        if ( false !== $fenced ) {
            return is_wp_error( $fenced ) ? $fenced : self::approval_unavailable();
        }
        $mode = Morawp_Connection_Mode::current();
        $context['connection_request_id'] = $attempt['request_id'] ?? '';
        $current_pending = $mode->pending_snapshot( $context );
        if ( is_wp_error( $current_pending ) ) {
            return $current_pending;
        }
        if ( ! empty( $current_pending['value']['activation'] ) ) {
            return array( 'status' => 'awaiting_local' );
        }

        $claim = self::claim_connection( $context );
        if ( is_wp_error( $claim ) ) {
            return $claim;
        }

        $request_id = self::claim_request_id( $claim );
        if ( is_wp_error( $request_id ) ) {
            return $request_id;
        }
        $claim_check = $mode->check_claim_request( $attempt, $request_id );
        if ( is_wp_error( $claim_check ) ) {
            return $claim_check;
        }
        $context['connection_request_id'] = $request_id;

        $credential = $mode->prepare_credential( $context, $claim );
        if ( is_wp_error( $credential ) ) {
            return $credential;
        }

        $workspace_id = $claim['connectionRequest']['workspaceId'] ?? null;
        if ( ! is_string( $workspace_id ) || '' === $workspace_id ) {
            return self::approval_unavailable();
        }

        $staged = self::send_credentials( $context, $credential );
        if ( is_wp_error( $staged ) ) {
            return $staged;
        }

        $credential_id = self::staged_credential_id( $staged );
        if ( is_wp_error( $credential_id ) ) {
            return $credential_id;
        }

        $candidate = self::provisional_settings( $context, $claim, $credential );
        if ( is_wp_error( $candidate ) ) {
            return $candidate;
        }
        $expires_at = is_string( $staged['activationExpiresAt'] ?? null ) ? strtotime( $staged['activationExpiresAt'] ) : false;
        $identity = self::workspace_identity_settings( $staged );
        if ( ! $expires_at || $expires_at <= time() || empty( $identity['workspace_name'] )
            || ( $staged['connectionRequest']['id'] ?? null ) !== $request_id
            || ( $staged['connectionRequest']['workspaceId'] ?? null ) !== $workspace_id
            || ( $staged['connectionRequest']['siteId'] ?? null ) !== $candidate['site_id']
            || 'staged' !== ( $staged['credential']['status'] ?? null ) ) {
            return self::approval_unavailable();
        }
        $token = Morawp_Secret_Box::seal( $context['connection_token'], self::CONFIRM_TOKEN_PURPOSE );
        if ( is_wp_error( $token ) ) {
            return $token;
        }
        $confirmation = array( 'credential_id' => $credential_id, 'token' => $token, 'expires_at' => $expires_at );
        $stored = self::store_candidate( $context, $candidate + $identity, $confirmation );
        return is_wp_error( $stored ) ? $stored : array( 'status' => 'awaiting_local' );
    }

    /**
     * Apply a signed sync response to local state. $expected carries the
     * connection identity the request was made with; under the state lock
     * the current identity must still match before any write. A stale response —
     * e.g. one fetched for a connection a newer attempt replaced — is
     * explicitly refused and resurrects nothing.
     */
    public static function apply_runtime_sync( $response, $expected = array() ) {
        require_once __DIR__ . '/class-connection-mode.php';
        if ( array_key_exists( 'identityAction', $response ) ) {
            return Morawp_Connection_Identity::apply_sync_action( $response['identityAction'], $expected );
        }
        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }

        try {
            $settings_snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
            if ( is_wp_error( $settings_snapshot ) ) {
                return $settings_snapshot;
            }
            $secret_error = Morawp_Runtime_Secret_Storage::snapshot_error( $settings_snapshot );
            if ( is_wp_error( $secret_error ) ) {
                return $secret_error;
            }
            $settings = $settings_snapshot['value'];
            if ( ! is_array( $settings ) || empty( $settings ) ) {
                return new WP_Error(
                    'morawp_connection_state_missing',
                    __( 'MoraWP connection state is missing; the site was disconnected during the status refresh.', 'mora-ai' )
                );
            }

            if ( ! self::response_matches_expected_for_state( $settings, $expected ) ) {
                return new WP_Error(
                    'morawp_connection_superseded',
                    __( 'MoraWP connection state changed while the status refresh ran; the refresh result was discarded.', 'mora-ai' )
                );
            }

            if ( Morawp_Connection_State::is_staged_signing_binding( $settings ) ) {
                return self::approval_unavailable();
            }
            $settings['remote_status'] = isset( $response['status'] ) ? sanitize_key( $response['status'] ) : '';
            $settings['remote_credential_state'] = isset( $response['credentialState'] ) ? sanitize_key( $response['credentialState'] ) : '';
            $settings['remote_synced_at'] = gmdate( 'c' );
            unset( $settings['remote_refresh_failed'], $settings['remote_verification'], $settings['remote_setup'] );
            if ( isset( $response['verification'] ) && is_array( $response['verification'] ) ) {
                $settings['remote_verification'] = self::normalize_verification( $response['verification'] );
            }
            $setup = self::normalize_setup( $response['setup'] ?? null );
            if ( null !== $setup ) {
                $settings['remote_setup'] = $setup;
            }
            $settings['remote_agent_access_block'] = self::agent_access_block( $response );
            $settings['remote_copy_decision_pending'] = isset( $response['copyDecisionPending'] ) && true === $response['copyDecisionPending'];
            $settings = array_merge( $settings, self::workspace_identity_settings( $response ) );
            $settings = self::retry_application_password_revocations( $settings, $lock );

            $stored = Morawp_Persistence::update_option_owned( $settings_snapshot, $settings, Morawp_Connection_State::STATE_LOCK, $lock );
            if ( true !== $stored ) {
                return is_wp_error( $stored ) ? $stored : Morawp_Persistence::concurrent_write_error();
            }

            $final_snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
            if ( is_wp_error( $final_snapshot ) ) {
                return $final_snapshot;
            }
            $secret_error = Morawp_Runtime_Secret_Storage::snapshot_error( $final_snapshot );
            if ( is_wp_error( $secret_error ) ) {
                return $secret_error;
            }
            $final_settings = is_array( $final_snapshot['value'] ) ? $final_snapshot['value'] : array();
            if ( ! self::response_matches_expected_for_state( $final_settings, self::sync_expectation( $settings ) ) ) {
                return Morawp_Persistence::concurrent_write_error();
            }
            $expected_binding = Morawp_Connection_Access::binding_from_settings( $settings );
            $final_binding = Morawp_Connection_Access::binding_from_settings( $final_settings );
            if ( is_array( $expected_binding )
                && ( ! is_array( $final_binding ) || ! Morawp_Connection_Access::bindings_equal( $expected_binding, $final_binding ) ) ) {
                return Morawp_Persistence::concurrent_write_error();
            }

            return $final_settings;
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    public static function stored_setup( $settings ) {
        return self::normalize_setup( $settings['remote_setup'] ?? null );
    }

    /** Unknown or malformed Gateway setup is absent, never a locally inferred state. */
    public static function normalize_setup( $setup ) {
        if ( ! is_array( $setup )
            || ! in_array( $setup['phase'] ?? null, array( 'setting_up', 'ready', 'attention' ), true )
            || ! isset( $setup['done'] ) || ! is_array( $setup['done'] )
            || ! array_key_exists( 'stalledStep', $setup )
            || ! in_array( $setup['stalledStep'], array( null, 'connected', 'details', 'reachable' ), true )
            || ! array_key_exists( 'failureReason', $setup )
            || ( null !== $setup['failureReason'] && ! in_array( $setup['failureReason'], self::VERIFICATION_FAILURE_REASONS, true ) ) ) {
            return null;
        }
        $done = array();
        foreach ( array( 'connected', 'details', 'reachable' ) as $step ) {
            if ( ! isset( $setup['done'][ $step ] ) || ! is_bool( $setup['done'][ $step ] ) ) {
                return null;
            }
            $done[ $step ] = $setup['done'][ $step ];
        }
        $started_at = $setup['startedAt'] ?? null;
        if ( ! is_string( $started_at ) || strlen( $started_at ) > 40
            || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $started_at ) ) {
            return null;
        }
        $parsed = date_parse( $started_at );
        if ( $parsed['error_count'] || $parsed['warning_count'] ) {
            return null;
        }
        return array(
            'phase' => $setup['phase'],
            'done' => $done,
            'stalledStep' => $setup['stalledStep'],
            'failureReason' => $setup['failureReason'],
            'startedAt' => $started_at,
        );
    }

    public static function normalize_verification( $verification ) {
        $checked_at = isset( $verification['checkedAt'] ) && is_string( $verification['checkedAt'] ) && strlen( $verification['checkedAt'] ) <= 40
            ? strtotime( $verification['checkedAt'] ) : false;
        return array(
            'state' => in_array( $verification['state'] ?? null, self::VERIFICATION_STATES, true ) ? $verification['state'] : 'unknown',
            'failureReason' => in_array( $verification['failureReason'] ?? null, self::VERIFICATION_FAILURE_REASONS, true ) ? $verification['failureReason'] : null,
            'checkedAt' => false !== $checked_at ? gmdate( 'c', $checked_at ) : null,
            'pending' => true === ( $verification['pending'] ?? false ) || false === $checked_at,
        );
    }

    /** Persist only a failure flag, fenced against a newer connection. */
    public static function record_refresh_failure( $expected ) {
        return self::mark_current_settings( $expected, array( 'remote_refresh_failed' => true ) );
    }

    /** The sync answered with an owner decision instead of the usual state. */
    public static function record_copy_decision_pending( $expected ) {
        return self::mark_current_settings( $expected, array( 'remote_copy_decision_pending' => true ) );
    }

    private static function mark_current_settings( $expected, $changes ) {
        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            $snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
            if ( is_wp_error( $snapshot ) ) {
                return $snapshot;
            }
            $secret_error = Morawp_Runtime_Secret_Storage::snapshot_error( $snapshot );
            if ( is_wp_error( $secret_error ) ) {
                return $secret_error;
            }
            $settings = $snapshot['value'];
            if ( ! is_array( $settings ) || ! self::response_matches_expected_for_state( $settings, $expected ) ) {
                return new WP_Error( 'morawp_connection_superseded', __( 'The connection changed during the refresh. Reload this page.', 'mora-ai' ) );
            }
            $settings = array_merge( $settings, $changes );
            $stored = Morawp_Persistence::update_option_owned( $snapshot, $settings, Morawp_Connection_State::STATE_LOCK, $lock );
            return true === $stored ? true : ( is_wp_error( $stored ) ? $stored : Morawp_Persistence::concurrent_write_error() );
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    public static function sync_expectation( $settings ) {
        $settings = is_array( $settings ) ? $settings : array();

        return array(
            'attempt_seq' => isset( $settings['connection_attempt_seq'] ) ? absint( $settings['connection_attempt_seq'] ) : 0,
            'connection_request_id' => isset( $settings['connection_request_id'] ) ? sanitize_text_field( (string) $settings['connection_request_id'] ) : '',
            'site_id' => isset( $settings['site_id'] ) ? sanitize_text_field( (string) $settings['site_id'] ) : '',
        );
    }

    /** Advance the local attempt fence before any credentials are created. */
    public static function advance_attempt_sequence( $lock, $allow_runtime_secret_error = false ) {
        $counter = Morawp_Persistence::read_option_snapshot( self::ATTEMPT_SEQ_OPTION, 0 );
        if ( is_wp_error( $counter ) ) {
            return $counter;
        }
        $settings_snapshot = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
        if ( is_wp_error( $settings_snapshot ) ) {
            return $settings_snapshot;
        }
        $settings_secret_error = Morawp_Runtime_Secret_Storage::snapshot_error( $settings_snapshot );
        if ( is_wp_error( $settings_secret_error ) && ! $allow_runtime_secret_error ) {
            return $settings_secret_error;
        }

        $settings = $settings_snapshot['value'];
        $settings_seq = is_array( $settings ) && isset( $settings['connection_attempt_seq'] )
            ? absint( $settings['connection_attempt_seq'] )
            : 0;
        $sequence = max( absint( $counter['value'] ), $settings_seq ) + 1;

        // Persist the visible fence first. If the counter write then fails,
        // future allocations use the maximum of both values and never reuse
        // this sequence. The lock prevents sync settlement in between.
        if ( $settings_snapshot['exists'] && is_array( $settings ) ) {
            $settings['connection_attempt_seq'] = $sequence;
            $stored_settings = Morawp_Persistence::update_option_owned(
                $settings_snapshot,
                $settings,
                Morawp_Connection_State::STATE_LOCK,
                $lock
            );
            if ( is_wp_error( $stored_settings ) ) {
                if ( ! $allow_runtime_secret_error || ! is_wp_error( $settings_secret_error ) ) {
                    return $stored_settings;
                }
                if ( ! Morawp_Persistence::verify_lock( Morawp_Connection_State::STATE_LOCK, $lock ) ) {
                    return Morawp_Persistence::concurrent_write_error();
                }
                // A clear may only tolerate a settings-secret projection
                // error when clearing the signing binding. If that projection cannot be rewritten,
                // the durable counter still fences late connection attempts.
            }
        }

        $stored_counter = Morawp_Persistence::update_option_owned(
            $counter,
            $sequence,
            Morawp_Connection_State::STATE_LOCK,
            $lock
        );
        return is_wp_error( $stored_counter ) ? $stored_counter : $sequence;
    }

    /** The logged-in approving administrator can accept the exact key and Workspace. */
    public static function resolution_view() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return null;
        }
        $options = self::resolution_options();
        $view = array();
        foreach ( $options as $choice => $option ) {
            $settings = $option['settings'];
            $view[ $choice ] = array(
                'nonce' => wp_create_nonce( self::resolution_nonce_action( $choice, $option ) ),
                'attemptId' => $settings['connection_request_id'],
                'workspace' => $settings['workspace_name'] ?? '',
                'expiresAt' => isset( $option['confirmation']['expires_at'] )
                    ? gmdate( 'c', $option['confirmation']['expires_at'] ) : null,
                'confirmationStarted' => ! empty( $option['confirmation']['started'] ),
            );
        }
        return $view ?: null;
    }

    private static function resolution_options() {
        $settings = Morawp_Persistence::read_option_value( 'morawp_settings', array() );
        $pending = Morawp_Persistence::read_option_value( 'morawp_pending_connection', array() );
        $recovery = Morawp_Persistence::read_option_value( self::RECOVERY_OPTION, array() );
        $options = array();
        if ( is_wp_error( $settings ) || is_wp_error( $pending ) || is_wp_error( $recovery ) ) {
            return $options;
        }
        $candidate = $pending['activation'] ?? array();
        if ( Morawp_Signing_Connection::is_binding( $candidate )
            && ! self::unapproved_candidate_expired( $pending )
            && get_current_user_id() === (int) $candidate['signing_user_id']
            && ( $settings['connection_request_id'] ?? '' ) !== $candidate['connection_request_id']
            && false === self::attempt_fence_blocks( $candidate['connection_attempt_seq'] )
            && ! Morawp_Admin::settings_handshake_running( $candidate ) ) {
            $options['activate'] = array(
                'settings' => $candidate, 'source' => 'morawp_pending_connection',
                'attempt_seq' => $candidate['connection_attempt_seq'],
                'confirmation' => $pending['activation_confirmation'] ?? null,
            );
            return $options;
        }

        // Older installations may already have provisional settings and a recovery row.
        $legacy = Morawp_Connection_State::is_staged_signing_binding( $settings ) && self::recovery_matches_settings( $recovery, $settings );
        $seq = $recovery['attempt_seq'] ?? 0;
        if ( ( ! $legacy && ! empty( $settings ) ) || ! $seq || false !== self::attempt_fence_blocks( $seq ) ) {
            return $options;
        }
        if ( $legacy && get_current_user_id() === (int) $settings['signing_user_id'] ) {
            $options['activate'] = array( 'settings' => $settings, 'source' => self::RECOVERY_OPTION, 'attempt_seq' => $seq );
        }
        $previous = $recovery['previous_settings'] ?? array();
        if ( self::has_signing_recovery( $recovery ) && Morawp_Signing_Connection::is_binding( $previous )
            && ! Morawp_Connection_State::is_staged_signing_binding( $previous ) ) {
            $options['restore'] = array( 'settings' => $previous, 'source' => self::RECOVERY_OPTION, 'attempt_seq' => $seq );
        }
        return $options;
    }

    public static function unapproved_candidate_expired( $pending ) {
        $confirmation = $pending['activation_confirmation'] ?? null;
        return is_array( $confirmation ) && empty( $confirmation['started'] )
            && $confirmation['expires_at'] <= time();
    }

    private static function resolution_nonce_action( $choice, $option ) {
        $binding = $option['settings'];
        return 'morawp_resolve_connection_' . $choice . '_' . hash( 'sha256', wp_json_encode( array(
            $option['attempt_seq'], $binding['connection_request_id'], $binding['connection_epoch'] ?? '',
            $binding['site_id'], $binding['connection_workspace_id'] ?? '', $binding['workspace_name'] ?? '',
            $binding['signing_request_key_id'], $binding['signing_request_public_key'],
            $binding['signing_lifecycle_key_id'], $binding['signing_rest_audience'],
            $option['confirmation']['credential_id'] ?? '', $option['confirmation']['expires_at'] ?? null,
        ) ) );
    }

    private static function approval_unavailable() {
        return new WP_Error( 'morawp_connection_finalization_pending', __( 'The signing connection cannot be confirmed yet. Check the approval and try again.', 'mora-ai' ) );
    }

    public static function resolve_locally( $choice, $nonce ) {
        require_once __DIR__ . '/class-signing-protocol.php';
        $legacy = null;
        if ( 'activate' === $choice ) {
            $option = self::authorized_resolution( $choice, $nonce );
            if ( is_wp_error( $option ) ) {
                return $option;
            }
            if ( self::RECOVERY_OPTION === $option['source'] ) {
                $legacy = $option;
                $health = Morawp_Signing_Protocol::binding_health( $legacy['settings'] );
                if ( is_wp_error( $health ) ) {
                    return $health;
                }
                // Sync validates the binding under its own state lock.
                $recovered = self::recover_legacy_candidate( $legacy['settings'] );
                if ( is_wp_error( $recovered ) ) {
                    return $recovered;
                }
            }
        }

        // Keep the attempt fenced through the bounded confirm and local write.
        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            $fresh = self::authorized_resolution( $choice, $nonce );
            if ( is_wp_error( $fresh ) ) {
                return $fresh;
            }
            if ( 'activate' === $choice && ( null !== $legacy || self::RECOVERY_OPTION === $fresh['source'] ) && $legacy !== $fresh ) {
                return self::approval_unavailable();
            }
            $current = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
            $source = Morawp_Persistence::read_option_snapshot( $fresh['source'], array() );
            if ( is_wp_error( $current ) || is_wp_error( $source ) ) {
                return is_wp_error( $current ) ? $current : $source;
            }
            $revocations = array();
            $recovery = null;
            if ( 'activate' === $choice ) {
                $recovery = self::RECOVERY_OPTION === $fresh['source']
                    ? $source : Morawp_Persistence::read_option_snapshot( self::RECOVERY_OPTION, array() );
                if ( is_wp_error( $recovery ) ) {
                    return $recovery;
                }
                $revocations = Morawp_Connection_State::application_password_records( $current['value'], $recovery['value'] );
            }
            $settings = $fresh['settings'];
            $health = Morawp_Signing_Protocol::binding_health( $settings );
            if ( is_wp_error( $health ) ) {
                return $health;
            }
            if ( null !== $legacy ) {
                $settings = $recovered;
            } elseif ( 'activate' === $choice && 'active' !== ( $settings['remote_credential_state'] ?? null ) ) {
                $settings = self::confirm_candidate( $settings, $source, $lock );
                if ( is_wp_error( $settings ) ) {
                    return $settings;
                }
                $source = Morawp_Persistence::read_option_snapshot( $fresh['source'], array() );
                if ( is_wp_error( $source ) ) {
                    return $source;
                }
            }
            if ( $revocations ) {
                // Keep the references durable before replacing the old binding.
                unset( $settings['application_password_uuid'], $settings['application_password_user_id'] );
                $settings['revocation_pending'] = $revocations;
            }
            $settings['connection_attempt_seq'] = $fresh['attempt_seq'];
            $stored = Morawp_Persistence::update_option_owned( $current, $settings, Morawp_Connection_State::STATE_LOCK, $lock );
            if ( true !== $stored ) {
                return is_wp_error( $stored ) ? $stored : Morawp_Persistence::concurrent_write_error();
            }
            if ( $revocations ) {
                $installed = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
                if ( is_wp_error( $installed ) ) {
                    return $installed;
                }
                if ( $installed['value'] !== $settings ) {
                    return Morawp_Persistence::concurrent_write_error();
                }
                $stored = Morawp_Persistence::update_option_owned(
                    $installed, self::retry_application_password_revocations( $settings, $lock ),
                    Morawp_Connection_State::STATE_LOCK, $lock
                );
                if ( true !== $stored ) {
                    return is_wp_error( $stored ) ? $stored : Morawp_Persistence::concurrent_write_error();
                }
                if ( self::RECOVERY_OPTION !== $fresh['source'] && $recovery['exists'] ) {
                    $cleared = Morawp_Persistence::delete_option_owned( $recovery, Morawp_Connection_State::STATE_LOCK, $lock );
                    if ( true !== $cleared ) {
                        return is_wp_error( $cleared ) ? $cleared : Morawp_Persistence::concurrent_write_error();
                    }
                }
            }
            return Morawp_Persistence::delete_option_owned( $source, Morawp_Connection_State::STATE_LOCK, $lock );
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    private static function retry_application_password_revocations( $settings, $lock ) {
        if ( empty( $settings['revocation_pending'] ) ) {
            return $settings;
        }
        $records = Morawp_Connection_State::application_password_records( array( 'revocation_pending' => $settings['revocation_pending'] ) );
        $remaining = Morawp_Connection_State::revoke_application_password_records( $records, $lock );
        unset( $settings['revocation_pending'] );
        if ( $remaining ) {
            $settings['revocation_pending'] = $remaining;
        }
        return $settings;
    }

    private static function confirm_candidate( $settings, $source, $lock ) {
        $pending = $source['value'];
        $confirmation = $pending['activation_confirmation'] ?? null;
        if ( ! is_array( $confirmation ) ) {
            return self::approval_unavailable();
        }
        if ( self::unapproved_candidate_expired( $pending ) ) {
            return self::approval_unavailable();
        }
        $token = Morawp_Secret_Box::open( $confirmation['token'], self::CONFIRM_TOKEN_PURPOSE );
        if ( is_wp_error( $token ) ) {
            return $token;
        }
        if ( empty( $confirmation['started'] ) ) {
            // A lost response can be retried after expiry only for a click already recorded here.
            $pending['activation_confirmation']['started'] = true;
            $saved = Morawp_Persistence::update_option_owned( $source, $pending, Morawp_Connection_State::STATE_LOCK, $lock );
            if ( true !== $saved ) {
                return is_wp_error( $saved ) ? $saved : Morawp_Persistence::concurrent_write_error();
            }
        }

        $credential_id = $confirmation['credential_id'];
        $completed = self::confirm_credentials( $settings + array( 'connection_token' => $token ), $credential_id );
        if ( is_wp_error( $completed ) ) {
            if ( ! self::confirm_failure_is_transient( $completed ) ) {
                $fresh = Morawp_Persistence::read_option_snapshot( 'morawp_pending_connection', array() );
                if ( is_wp_error( $fresh ) ) {
                    return $fresh;
                }
                unset( $pending['activation'], $pending['activation_confirmation'], $pending['signing_candidate'] );
                $cleared = Morawp_Persistence::update_option_owned( $fresh, $pending, Morawp_Connection_State::STATE_LOCK, $lock );
                if ( true !== $cleared ) {
                    return is_wp_error( $cleared ) ? $cleared : Morawp_Persistence::concurrent_write_error();
                }
            }
            return $completed;
        }
        $request = $completed['connectionRequest'] ?? array();
        if ( ( $request['id'] ?? null ) !== $settings['connection_request_id']
            || ( $request['workspaceId'] ?? null ) !== $settings['connection_workspace_id']
            || ( $request['siteId'] ?? null ) !== $settings['site_id']
            || ( $completed['credential']['id'] ?? null ) !== $credential_id
            || 'completed' !== ( $request['status'] ?? null ) || 'active' !== ( $completed['credential']['status'] ?? null ) ) {
            return self::approval_unavailable();
        }
        return self::connected_settings( $settings, $completed );
    }

    private static function recover_legacy_candidate( $settings ) {
        // Old callbacks may already have confirmed upstream. Verify with this binding's lifecycle key.
        $sync = Morawp_Signing_Gateway_Sync::notify_sync( $settings );
        if ( is_wp_error( $sync ) ) {
            return $sync;
        }
        return true === ( $sync['connected'] ?? null ) && 'active' === ( $sync['credentialState'] ?? null )
            ? self::connected_settings( $settings, $sync ) : self::approval_unavailable();
    }

    private static function authorized_resolution( $choice, $nonce ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return self::approval_unavailable();
        }
        $option = self::resolution_options()[ $choice ] ?? null;
        return null !== $option && wp_verify_nonce( $nonce, self::resolution_nonce_action( $choice, $option ) )
            ? $option : self::approval_unavailable();
    }

    /**
     * Why Gateway refuses Agents on this connected website, or '' when it does
     * not (or an older Gateway did not say). The reason stays coarse: no plan
     * or billing detail reaches WordPress.
     */
    public static function agent_access_block( $response ) {
        $access = isset( $response['agentAccess'] ) && is_array( $response['agentAccess'] ) ? $response['agentAccess'] : array();
        if ( ! isset( $access['available'] ) || false !== $access['available'] ) {
            return '';
        }
        $reason = isset( $access['reason'] ) ? sanitize_key( (string) $access['reason'] ) : '';
        return in_array( $reason, self::AGENT_ACCESS_BLOCKS, true ) ? $reason : 'workspace';
    }

    public static function workspace_identity_settings( $response ) {
        if ( ! is_array( $response ) ) {
            return array();
        }

        $workspace = isset( $response['workspace'] ) && is_array( $response['workspace'] ) ? $response['workspace'] : array();
        $settings = array(
            'workspace_name' => isset( $workspace['workspaceName'] ) ? sanitize_text_field( (string) $workspace['workspaceName'] ) : '',
            'workspace_icon' => is_int( $workspace['workspaceIcon'] ?? null ) && $workspace['workspaceIcon'] >= 1 && $workspace['workspaceIcon'] <= 10 ? absint( $workspace['workspaceIcon'] ) : 0,
            'account_name' => isset( $workspace['accountName'] ) ? sanitize_text_field( (string) $workspace['accountName'] ) : '',
            'account_email' => isset( $workspace['email'] ) ? sanitize_email( (string) $workspace['email'] ) : '',
        );

        if ( isset( $response['dashboardUrl'] ) ) {
            $settings['dashboard_url'] = esc_url_raw( (string) $response['dashboardUrl'] );
        }

        $site = isset( $response['site'] ) && is_array( $response['site'] ) ? $response['site'] : array();
        $site_url = isset( $site['normalizedUrl'] ) ? $site['normalizedUrl'] : ( isset( $site['url'] ) ? $site['url'] : '' );
        $site_host = self::host_from_site_url( $site_url );
        if ( '' !== $site_host ) {
            $settings['site_host'] = $site_host;
        }

        return $settings;
    }

    private static function connection_context( $gateway_url, $connection_code, $connection_token, $user_id, $attempt = array() ) {
        require_once __DIR__ . '/class-connection-mode.php';
        $mode = Morawp_Connection_Mode::current();
        $user = $mode->connection_owner( $user_id );
        if ( is_wp_error( $user ) ) {
            return $user;
        }
        $bootstrap_error = Morawp_Runtime_Secret_Storage::bootstrap_error();
        if ( is_wp_error( $bootstrap_error ) ) {
            return $bootstrap_error;
        }
        $attempt_check = $mode->validate_attempt( $user, $attempt );
        if ( is_wp_error( $attempt_check ) ) {
            return $attempt_check;
        }
        $crypto_ready = Morawp_Runtime_Secret_Storage::assert_crypto_available();
        if ( is_wp_error( $crypto_ready ) ) {
            return $crypto_ready;
        }

        $counter = Morawp_Persistence::read_option_snapshot( self::ATTEMPT_SEQ_OPTION, 0 );
        if ( is_wp_error( $counter ) ) {
            return $counter;
        }
        $settings = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
        if ( is_wp_error( $settings ) ) {
            return $settings;
        }
        $secret_error = Morawp_Runtime_Secret_Storage::snapshot_error( $settings );
        if ( is_wp_error( $secret_error ) ) {
            return $secret_error;
        }
        $settings_value = is_array( $settings['value'] ) ? $settings['value'] : array();
        $current_seq = max(
            absint( $counter['value'] ),
            isset( $settings_value['connection_attempt_seq'] ) ? absint( $settings_value['connection_attempt_seq'] ) : 0
        );
        $attempt_seq = is_array( $attempt ) && isset( $attempt['seq'] ) && is_numeric( $attempt['seq'] )
            ? absint( $attempt['seq'] )
            : $current_seq;
        $mode_fields = $mode->context_fields( Morawp_Capabilities::detect() );
        if ( is_wp_error( $mode_fields ) ) {
            return $mode_fields;
        }

        $plugin_instance_id = Morawp_Gateway_Client::require_plugin_instance_id();
        if ( is_wp_error( $plugin_instance_id ) ) { return $plugin_instance_id; }
        return array(
            'gateway_url' => Morawp_Gateway_Client::sanitize_gateway_url( $gateway_url ),
            'connection_code' => $connection_code,
            'connection_token' => $connection_token,
            'user_id' => absint( $user_id ),
            'user' => $user,
            'plugin_instance_id' => $plugin_instance_id,
            'attempt_seq' => $attempt_seq,
        ) + $mode_fields;
    }

    private static function claim_connection( $context ) {
        require_once __DIR__ . '/class-connection-mode.php';
        return Morawp_Gateway_Client::post_json(
            trailingslashit( $context['gateway_url'] ) . 'api/public/wordpress/connection/claim',
            array(
                'connectionCode' => $context['connection_code'],
                'connectionToken' => $context['connection_token'],
                'siteUrl' => Morawp_Gateway_Client::reported_site_url(),
                'pluginInstanceId' => $context['plugin_instance_id'],
                'wordpressVersion' => get_bloginfo( 'version' ),
                'pluginVersion' => MORAWP_VERSION,
                'capabilities' => $context['capabilities'],
            ) + Morawp_Connection_Mode::current()->claim_fields( $context )
        );
    }

    private static function claim_request_id( $claim ) {
        $request = isset( $claim['connectionRequest'] ) && is_array( $claim['connectionRequest'] ) ? $claim['connectionRequest'] : array();
        $request_id = isset( $request['id'] ) ? $request['id'] : '';

        return '' === $request_id
            ? new WP_Error( 'morawp_missing_request_id', __( 'MoraWP connection claim did not return a request ID.', 'mora-ai' ) )
            : $request_id;
    }

    private static function send_credentials( $context, $credential ) {
        require_once __DIR__ . '/class-connection-mode.php';
        $url = trailingslashit( $context['gateway_url'] ) . 'api/public/wordpress/connection/' . rawurlencode( $context['connection_request_id'] ) . '/credentials';
        return Morawp_Gateway_Client::post_json( $url, Morawp_Connection_Mode::current()->stage_fields( $context, $credential ) );
    }

    private static function staged_credential_id( $response ) {
        $credential = isset( $response['credential'] ) && is_array( $response['credential'] ) ? $response['credential'] : array();
        $credential_id = isset( $credential['id'] ) ? sanitize_text_field( $credential['id'] ) : '';

        return '' === $credential_id
            ? new WP_Error( 'morawp_missing_credential_id', __( 'MoraWP did not return the staged credential ID.', 'mora-ai' ) )
            : $credential_id;
    }

    private static function confirm_credentials( $context, $credential_id ) {
        $url = trailingslashit( $context['gateway_url'] )
            . 'api/public/wordpress/connection/' . rawurlencode( $context['connection_request_id'] )
            . '/credentials/' . rawurlencode( $credential_id ) . '/confirm';
        $payload = array( 'connectionToken' => $context['connection_token'] );
        $result = Morawp_Gateway_Client::post_json( $url, $payload, 8 );

        if ( is_wp_error( $result ) && self::confirm_failure_is_transient( $result ) ) {
            // The endpoint is explicitly idempotent, so one immediate retry
            // safely resolves committed-but-lost responses and ambiguous
            // transport outcomes. Definitive rejections fail once.
            return Morawp_Gateway_Client::post_json( $url, $payload, 8 );
        }

        return $result;
    }

    /**
     * Retry policy for the idempotent confirm call, over the concrete error
     * shapes Morawp_Gateway_Client::post_json() returns:
     * - 'morawp_gateway_error' with a 4xx status is a definitive rejection
     *   that fails once, except the documented transient statuses 429 (rate
     *   limited) and 408 (request timeout).
     * - 5xx leaves the commit state unknown, and 'morawp_invalid_response'
     *   means a 2xx response arrived with an unreadable body; both retry
     *   once against the idempotent endpoint.
     * - Any other WP_Error is a transport-layer failure whose outcome is
     *   unknown and retries once. Local encoding failures cannot change on
     *   retry and fail immediately.
     */
    private static function confirm_failure_is_transient( $error ) {
        $data = $error->get_error_data();
        $code = $error->get_error_code();

        if ( 'morawp_gateway_error' === $code ) {
            $status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
            if ( $status >= 400 && $status < 500 ) {
                return 429 === $status || 408 === $status;
            }

            return true;
        }

        if ( 'morawp_invalid_response' === $code ) {
            return true;
        }

        return 'morawp_json_encode_failed' !== $code;
    }

    private static function provisional_settings( $context, $claim, $credential ) {
        require_once __DIR__ . '/class-connection-mode.php';
        $epoch = Morawp_Connection_Access::new_epoch();
        if ( is_wp_error( $epoch ) ) {
            return $epoch;
        }
        $settings = array(
            'connected' => true,
            'gateway_url' => $context['gateway_url'],
            'site_id' => isset( $claim['siteId'] ) ? sanitize_text_field( $claim['siteId'] ) : '',
            'connection_workspace_id' => $claim['connectionRequest']['workspaceId'],
            'connection_request_id' => $context['connection_request_id'],
            'connection_attempt_seq' => $context['attempt_seq'],
            'connection_epoch' => $epoch,
            'connected_at' => gmdate( 'c' ),
            'remote_status' => 'degraded',
            'remote_credential_state' => 'staged',
            'remote_synced_at' => gmdate( 'c' ),
        );
        return $settings + Morawp_Connection_Mode::current()->settings_binding( $context, $credential );
    }

    private static function store_candidate( $context, $settings, $confirmation ) {
        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            $fenced = self::attempt_fence_blocks( $context['attempt_seq'] );
            if ( false !== $fenced || $confirmation['expires_at'] <= time() ) {
                return is_wp_error( $fenced ) ? $fenced : self::approval_unavailable();
            }
            $pending = Morawp_Connection_Mode::current()->pending_snapshot( $context );
            if ( is_wp_error( $pending ) ) {
                return $pending;
            }
            $value = $pending['value'];
            $value['activation'] = $settings;
            $value['activation_confirmation'] = $confirmation;
            $stored = Morawp_Persistence::update_option_owned( $pending, $value, Morawp_Connection_State::STATE_LOCK, $lock );
            return true === $stored ? true : ( is_wp_error( $stored ) ? $stored : Morawp_Persistence::concurrent_write_error() );
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    /**
     * The durable counter is advanced by every connection start and by
     * every clear(). A completion segment may only settle when its own
     * attempt still is the latest started one; the read is fresh because
     * get_option() can serve this request's stale cached copy.
     */
    private static function attempt_fence_blocks( $candidate_seq ) {
        $counter = Morawp_Persistence::read_option_snapshot( self::ATTEMPT_SEQ_OPTION, 0 );
        if ( is_wp_error( $counter ) ) {
            return $counter;
        }

        $settings = Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
        if ( is_wp_error( $settings ) ) {
            return $settings;
        }
        $secret_error = Morawp_Runtime_Secret_Storage::snapshot_error( $settings );
        if ( is_wp_error( $secret_error ) ) {
            return $secret_error;
        }
        $settings_value = is_array( $settings['value'] ) ? $settings['value'] : array();
        $current_seq = max(
            absint( $counter['value'] ),
            isset( $settings_value['connection_attempt_seq'] ) ? absint( $settings_value['connection_attempt_seq'] ) : 0
        );

        return $current_seq !== absint( $candidate_seq );
    }

    public static function response_matches_expected_for_state( $settings, $expected ) {
        if ( ! is_array( $expected ) || empty( $expected ) ) {
            return true;
        }

        $settings = is_array( $settings ) ? $settings : array();

        $expected_id = isset( $expected['connection_request_id'] ) ? sanitize_text_field( (string) $expected['connection_request_id'] ) : '';
        $current_id = isset( $settings['connection_request_id'] ) ? sanitize_text_field( (string) $settings['connection_request_id'] ) : '';
        if ( '' === $expected_id || $expected_id !== $current_id ) {
            return false;
        }

        $expected_seq = isset( $expected['attempt_seq'] ) ? absint( $expected['attempt_seq'] ) : 0;
        $current_seq = isset( $settings['connection_attempt_seq'] ) ? absint( $settings['connection_attempt_seq'] ) : 0;
        if ( $expected_seq !== $current_seq ) {
            return false;
        }

        $expected_site_id = isset( $expected['site_id'] ) ? sanitize_text_field( (string) $expected['site_id'] ) : '';
        $current_site_id = isset( $settings['site_id'] ) ? sanitize_text_field( (string) $settings['site_id'] ) : '';
        if ( '' !== $expected_site_id && $expected_site_id !== $current_site_id ) {
            return false;
        }

        return true;
    }

    private static function connected_settings( $settings, $completed ) {
        $settings['connected'] = true;
        $settings['remote_status'] = 'healthy';
        $settings['remote_credential_state'] = 'active';
        $settings['remote_synced_at'] = gmdate( 'c' );
        return array_merge( $settings, self::workspace_identity_settings( $completed ) );
    }

    /**
     * A retained direct-edition recovery row cannot be resumed by Mora AI.
     */
    private static function has_signing_recovery( $recovery ) {
        return is_array( $recovery ) && ! empty( $recovery['connection_request_id'] )
            && ! isset( $recovery['new_application_password_uuid'] );
    }

    private static function recovery_matches_settings( $recovery, $settings ) {
        return self::has_signing_recovery( $recovery )
            && ! empty( $settings['connection_request_id'] )
            && sanitize_text_field( $recovery['connection_request_id'] ) === sanitize_text_field( $settings['connection_request_id'] );
    }

    private static function host_from_site_url( $url ) {
        $candidate = trim( (string) $url );
        if ( '' === $candidate ) {
            return '';
        }

        foreach ( array( $candidate, 'https://' . $candidate ) as $url_candidate ) {
            $host = wp_parse_url( $url_candidate, PHP_URL_HOST );
            if ( is_string( $host ) && '' !== $host ) {
                return strtolower( $host );
            }
        }

        return '';
    }
}

/** Mora AI reports waiting identity decisions only on signed sync. */
final class Morawp_Signing_Gateway_Sync extends Morawp_Gateway_Client {
    public static function notify_sync( $settings ) {
        $gateway_url = self::runtime_gateway_url_or_error( $settings );
        if ( is_wp_error( $gateway_url ) ) {
            return $gateway_url;
        }
        $payload = self::get_runtime_payload( $settings );
        if ( is_wp_error( $payload ) ) {
            return $payload;
        }
        $instance_id = Morawp_Connection_Identity::sync_instance_id( $settings );
        if ( is_wp_error( $instance_id ) ) {
            return $instance_id;
        }
        $payload['pluginInstanceId'] = $instance_id;
        $payload['connected'] = ! empty( $settings['connected'] );
        $payload['capabilities'] = Morawp_Capabilities::detect();
        $payload['health'] = Morawp_Health::get();
        if ( $payload['connected'] ) {
            $address = Morawp_Signing_Protocol::record_sync_address( $settings );
            if ( is_wp_error( $address ) ) {
                return $address;
            }
            $payload = array_replace( $payload, $address );
        }
        $decision_id = Morawp_Connection_Identity::pending_decision();
        if ( '' !== $decision_id ) {
            $payload['pendingIdentityDecisionId'] = $decision_id;
        }
        return self::post_runtime_json( trailingslashit( $gateway_url ) . 'api/public/wordpress/connection/sync', $payload, $settings );
    }
}
