<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-signing-runtime.php';

final class Morawp_Signing_Connection_Mode {
    const POLICY_VERSION = 'wordpress-signing-key-v1';

    public function matches_binding( $settings ) {
        return Morawp_Signing_Connection::is_binding( $settings );
    }

    public function preflight() { return Morawp_Signing_Protocol::crypto_ready(); }
    public function should_restore_pending() { return false; }
    public function context_fields( $capabilities ) { return compact( 'capabilities' ); }
    public function network_checks() { return array(); }
    public function additional_diagnostic_checks( $settings ) { return array(); }
    public function saved_credential_checks( $settings ) { return array(); }
    public function prepare_lifecycle( $settings ) { return $settings; }

    public function binding_health( $settings ) {
        return empty( $settings['connected'] ) ? true : Morawp_Signing_Protocol::binding_health( $settings );
    }

    public function credential_needs_reconnect( $settings ) {
        $health = $this->binding_health( $settings );
        return is_wp_error( $health ) && ! Morawp_Signing_Protocol::is_address_health_error( $health );
    }

    public function start_fields() {
        $transport = Morawp_Signing_Protocol::check_connection_start_transport();
        if ( is_wp_error( $transport ) ) {
            return $transport;
        }
        return array( 'credentialMode' => Morawp_Signing_Connection::MODE, 'restPrefix' => rest_get_url_prefix() );
    }

    public function pending_fields( $start ) {
        if ( Morawp_Signing_Connection::MODE !== ( $start['credentialMode'] ?? null ) ) {
            return Morawp_Connection_Mode::mismatch();
        }
        $transport = Morawp_Signing_Protocol::check_connection_start_transport();
        return is_wp_error( $transport ) ? $transport : array(
            'signing_rest_base' => $transport,
            'signing_rest_prefix' => rest_get_url_prefix(),
            'signing_site_audience' => Morawp_Signing_Protocol::site_audience( $start['connectionRequest']['requestedSiteUrl'] ?? null ),
            'identity_request_revision' => $start['identityRequestRevision'] ?? '',
        );
    }

    /** The key policy the setup link shows next to Connect. */
    public function setup_policy() {
        return array(
            'version' => self::POLICY_VERSION,
            'text' => __( 'MoraWP keeps a key for this website, not a WordPress password.', 'mora-ai' ),
        );
    }

    /** Approval sends only the policy the administrator agreed to on Connect. */
    public function approval_fields( $user, $acknowledged = '' ) {
        if ( ! user_can( $user, 'manage_options' ) ) {
            return Morawp_Signing_Protocol::ineligible_owner();
        }
        if ( self::POLICY_VERSION !== $acknowledged ) {
            return self::policy_required();
        }
        return array(
            'applicationPasswordStorageAcknowledged' => true,
            'applicationPasswordStoragePolicyVersion' => self::POLICY_VERSION,
        );
    }

    public static function policy_required() {
        return new WP_Error( 'morawp_setup_policy_required', __( 'Open the setup link again and press Connect to agree to how MoraWP connects to this website.', 'mora-ai' ), array( 'status' => 409 ) );
    }

    public function claim_fields( $context ) {
        return array( 'credentialMode' => Morawp_Signing_Connection::MODE, 'wordpressUserId' => $context['user_id'] );
    }

    public function check_claim_request( $attempt, $request_id ) {
        return ( $attempt['request_id'] ?? null ) === $request_id ? true : Morawp_Connection_Mode::mismatch();
    }

    public function admit_callback( $pending, $snapshot, $lock ) {
        // Keep the sealed candidate available if stage has to be retried.
        return array(
            'seq' => $pending['attempt_seq'],
            'request_id' => $pending['connection_request_id'],
            'rest_base' => $pending['signing_rest_base'] ?? '',
            'rest_prefix' => $pending['signing_rest_prefix'] ?? null,
        );
    }

    public function connection_owner( $user_id ) {
        return Morawp_Signing_Protocol::owner( absint( $user_id ) ) ?: Morawp_Signing_Protocol::ineligible_owner();
    }

    public function validate_attempt( $user, $attempt ) {
        $crypto = $this->preflight();
        if ( is_wp_error( $crypto ) ) {
            return $crypto;
        }
        $transport = Morawp_Signing_Protocol::check_local_transport();
        if ( is_wp_error( $transport ) ) {
            return $transport;
        }
        return ( $attempt['rest_base'] ?? null ) === $transport
            && ( $attempt['rest_prefix'] ?? null ) === rest_get_url_prefix()
            ? true : Morawp_Signing_Protocol::address_mismatch();
    }

    public function stage_fields( $context, $credential ) {
        return array(
            'connectionToken' => $context['connection_token'],
            'credentialMode' => Morawp_Signing_Connection::MODE,
            'requestKeyId' => $credential['binding']['signing_request_key_id'],
            'lifecycleKeyId' => $credential['binding']['signing_lifecycle_key_id'],
            'lifecyclePublicKey' => $credential['public'],
            'capabilities' => $context['capabilities'],
        );
    }

    public function settings_binding( $context, $credential ) { return $credential['binding']; }

    public function disconnect_signed_binding( $request, $settings ) {
        $disconnected = Morawp_Connection_State::surrender( $settings );
        if ( is_wp_error( $disconnected ) ) {
            return $disconnected;
        }
        $notify = Morawp_Gateway_Client::notify_disconnect( Morawp_Gateway_Client::SHORT_REQUEST_TIMEOUT_SECONDS, $settings );
        return rest_ensure_response( array( 'ok' => true, 'connected' => false, 'remote_notified' => ! is_wp_error( $notify ) ) );
    }

    public function lifecycle_fields( $settings ) {
        $instance_id = Morawp_Gateway_Client::require_plugin_instance_id();
        return is_wp_error( $instance_id ) ? $instance_id : array( 'pluginInstanceId' => $instance_id );
    }

    public function lifecycle_headers( $url, $body, $settings ) {
        return Morawp_Signing_Protocol::lifecycle_headers( $url, $body, $settings );
    }

    public function start_blockers( $wordpress ) {
        $crypto = $this->preflight();
        return is_wp_error( $crypto ) ? array( array( 'title' => __( 'Signing unavailable', 'mora-ai' ), 'message' => $crypto->get_error_message() ) ) : array();
    }

    public function https_blocker() {
        $transport = Morawp_Signing_Protocol::check_local_transport();
        return is_wp_error( $transport ) ? $transport->get_error_message() : null;
    }

    public function prepare_credential( $context, $claim ) {
        $lock = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            $pending = $this->pending_snapshot( $context );
            if ( is_wp_error( $pending ) ) {
                return $pending;
            }
            $saved = $pending['value']['signing_candidate'] ?? null;
            if ( null !== $saved && ( $saved['site_id'] ?? null ) !== ( $claim['siteId'] ?? null ) ) {
                return Morawp_Signing_Protocol::missing_key();
            }
            $credential = Morawp_Signing_Protocol::prepare_credential(
                $claim, $context['user_id'], $pending['value']['signing_rest_base'] ?? '',
                $pending['value']['signing_rest_prefix'] ?? null, $saved, $pending['value']['signing_site_audience'] ?? null
            );
            if ( is_wp_error( $credential ) || null !== $saved ) {
                return $credential;
            }
            $value = $pending['value'];
            $value['signing_candidate'] = $credential + array( 'site_id' => $claim['siteId'] );
            $stored = Morawp_Persistence::update_option_owned( $pending, $value, Morawp_Connection_State::STATE_LOCK, $lock );
            return is_wp_error( $stored ) ? $stored : $credential;
        } finally {
            Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock );
        }
    }

    public function pending_snapshot( $context ) {
        $pending = Morawp_Persistence::read_option_snapshot( 'morawp_pending_connection', array() );
        if ( is_wp_error( $pending ) ) {
            return $pending;
        }
        $value = $pending['value'];
        if ( ( $value['connection_request_id'] ?? null ) !== $context['connection_request_id']
            || ! is_numeric( $value['attempt_seq'] ?? null ) || (int) $value['attempt_seq'] !== (int) $context['attempt_seq']
            || ( $value['user_id'] ?? null ) !== $context['user_id'] ) {
            return new WP_Error( 'morawp_connection_superseded', __( 'A newer Mora AI connection attempt or disconnect already owns this site.', 'mora-ai' ) );
        }
        return $pending;
    }

    public function diagnostic_checks( $wordpress, $settings ) {
        $checks = array();
        $transport = Morawp_Signing_Protocol::check_local_transport();
        if ( is_wp_error( $transport ) ) {
            $checks[] = Morawp_Connection_Diagnostics::check( $transport->get_error_code(), 'blocked', __( 'Secure REST address required', 'mora-ai' ), $transport->get_error_message() );
        }
        $crypto = Morawp_Signing_Protocol::crypto_ready();
        if ( is_wp_error( $crypto ) ) {
            $checks[] = Morawp_Connection_Diagnostics::check( $crypto->get_error_code(), 'blocked', __( 'Signing unavailable', 'mora-ai' ), $crypto->get_error_message() );
            return $checks;
        }
        if ( empty( $settings['connected'] ) ) {
            if ( ! current_user_can( 'manage_options' ) ) {
                $checks[] = Morawp_Connection_Diagnostics::check( 'account', 'blocked', __( 'WordPress administrator required', 'mora-ai' ), __( 'Ask a WordPress administrator to connect this website.', 'mora-ai' ) );
            }
            return $checks;
        }

        $health = Morawp_Signing_Protocol::binding_health( $settings );
        if ( is_wp_error( $health ) ) {
            $address_changed = Morawp_Signing_Protocol::is_address_health_error( $health );
            $checks[] = Morawp_Connection_Diagnostics::check( $health->get_error_code(), $address_changed ? 'warning' : 'blocked', __( 'Mora AI signing connection', 'mora-ai' ), $health->get_error_message(), '', $address_changed ? '' : 'reconnect' );
            return $checks;
        }
        $failure = get_transient( Morawp_Signing_Connection::DIAGNOSTIC_TRANSIENT );
        $messages = array(
            'morawp_runtime_nonce_unavailable' => __( 'WordPress could not save a signing request nonce. Check the website database.', 'mora-ai' ),
        );
        $code = $failure['code'] ?? '';
        if ( ( $failure['key'] ?? null ) === $settings['signing_request_key_id'] && isset( $messages[ $code ] ) ) {
            $checks[] = Morawp_Connection_Diagnostics::check( $code, 'warning', __( 'Recent signing request refused', 'mora-ai' ), $messages[ $code ] );
        }
        $checks[] = Morawp_Connection_Diagnostics::check( 'signing_connection', 'ready', __( 'Saved Mora AI signing connection', 'mora-ai' ), __( 'The signing keys are available and the connecting account has administrator access.', 'mora-ai' ) );
        return $checks;
    }

    public function reconnect_notice() {
        return __( 'Mora AI needs a new approved signing connection for this website. Reconnect it so Agents can use it again.', 'mora-ai' );
    }

}
