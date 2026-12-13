<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-persistence.php';
require_once __DIR__ . '/class-connection-state.php';
require_once __DIR__ . '/class-secure-random.php';

/**
 * Connection binding for one-time links.
 *
 * The key is the connected site id plus connection_epoch. The epoch is
 * created once for a connected site that predates it, replaced only when a
 * new provisional connection is stored, and kept when that staged connection
 * is finalized or when rollback restores the previous settings. The runtime
 * secret is never part of the binding. A public token is live only when
 * connected is boolean true, remote_status is not revoked.
 *
 * Callers that already hold STATE_LOCK must not acquire it again. Persistence
 * locks are not reentrant, so this critical section must not call clear,
 * disconnect, or the REST controller.
 */
class Morawp_Connection_Access {
	const EPOCH_PATTERN = '/^[0-9a-f]{32}$/';

	private static $state_lock_depth = 0;
	private static $state_lock_handle = '';

	public static function new_epoch() {
		return Morawp_Secure_Random::hex( 16 );
	}

	public static function with_state_lock( $callback ) {
		if ( self::$state_lock_depth > 0 ) {
			return self::reenter_state_lock( $callback );
		}

		$lock_handle = Morawp_Persistence::acquire_lock( Morawp_Connection_State::STATE_LOCK );
		if ( is_wp_error( $lock_handle ) ) {
			return $lock_handle;
		}

		self::$state_lock_depth = 1;
		self::$state_lock_handle = $lock_handle;
		try {
			return $callback( $lock_handle );
		} finally {
			self::$state_lock_depth = 0;
			self::$state_lock_handle = '';
			Morawp_Persistence::release_lock( Morawp_Connection_State::STATE_LOCK, $lock_handle );
		}
	}

	public static function ensure_binding( $lock_handle ) {
		if ( ! Morawp_Persistence::verify_lock( Morawp_Connection_State::STATE_LOCK, $lock_handle ) ) {
			return Morawp_Persistence::concurrent_write_error();
		}

		$snapshot = self::settings_snapshot();
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}

		$settings = self::settings_from_snapshot( $snapshot );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}

		$binding = self::settings_accept_public_binding( $settings )
			? self::binding_from_settings( $settings )
			: null;
		if ( is_array( $binding ) ) {
			return $binding;
		}

		return self::store_epoch( $snapshot, $settings, $lock_handle );
	}

	public static function read_current_binding() {
		$settings = self::read_settings();
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}
		if ( ! self::settings_accept_public_binding( $settings ) ) {
			return null;
		}

		return self::binding_from_settings( $settings );
	}

	public static function binding_from_payload( $secret ) {
		if ( ! is_array( $secret ) || ! isset( $secret['binding'] ) || ! is_array( $secret['binding'] ) ) {
			return null;
		}

		return self::normalize_binding( $secret['binding'] );
	}

	public static function bindings_equal( $left, $right ) {
		if ( ! self::binding_complete( $left ) || ! self::binding_complete( $right ) ) {
			return false;
		}

		return hash_equals( $left['site_id'], $right['site_id'] ) && hash_equals( $left['epoch'], $right['epoch'] );
	}

	public static function binding_is_current( $lock_handle, $binding ) {
		if ( ! Morawp_Persistence::verify_lock( Morawp_Connection_State::STATE_LOCK, $lock_handle ) ) {
			return false;
		}

		$current = self::read_current_binding();
		if ( is_wp_error( $current ) ) {
			return $current;
		}

		return is_array( $binding ) && is_array( $current ) && self::bindings_equal( $binding, $current );
	}

	public static function opaque_binding( $binding ) {
		if ( ! self::binding_complete( $binding ) ) {
			return '';
		}

		return hash( 'sha256', 'morawp-connection-v1:' . $binding['site_id'] . ':' . $binding['epoch'] );
	}

	private static function reenter_state_lock( $callback ) {
		if ( ! Morawp_Persistence::verify_lock( Morawp_Connection_State::STATE_LOCK, self::$state_lock_handle ) ) {
			return Morawp_Persistence::concurrent_write_error();
		}

		self::$state_lock_depth++;
		try {
			return $callback( self::$state_lock_handle );
		} finally {
			self::$state_lock_depth--;
		}
	}

	private static function store_epoch( $snapshot, $settings, $lock_handle ) {
		$site_id = self::connected_site_id( $settings );
		if ( '' === $site_id ) {
			return new WP_Error( 'morawp_runtime_reconnect_required', __( 'MoraWP runtime must be reconnected.', 'mora-ai' ) );
		}

		$epoch = self::new_epoch();
		if ( is_wp_error( $epoch ) ) {
			return $epoch;
		}
		$settings['connection_epoch'] = $epoch;
		$stored = Morawp_Persistence::update_option_owned( $snapshot, $settings, Morawp_Connection_State::STATE_LOCK, $lock_handle );
		if ( true !== $stored ) {
			return is_wp_error( $stored ) ? $stored : Morawp_Persistence::concurrent_write_error();
		}

		return self::stored_epoch_binding( $settings['connection_epoch'] );
	}

	private static function stored_epoch_binding( $epoch ) {
		$settings = self::read_settings();
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}

		$binding = self::binding_from_settings( $settings );
		if ( ! is_array( $binding ) || ! hash_equals( $epoch, $binding['epoch'] ) ) {
			return Morawp_Persistence::concurrent_write_error();
		}

		return $binding;
	}

	private static function read_settings() {
		$snapshot = self::settings_snapshot();
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}

		return self::settings_from_snapshot( $snapshot );
	}

	private static function settings_snapshot() {
		return Morawp_Persistence::read_option_snapshot( 'morawp_settings', array() );
	}

	private static function settings_from_snapshot( $snapshot ) {
		if ( ! is_array( $snapshot ) || ! array_key_exists( 'value', $snapshot ) ) {
			return self::unreadable_settings();
		}
		$secret_error = Morawp_Runtime_Secret_Storage::snapshot_error( $snapshot );
		if ( is_wp_error( $secret_error ) ) {
			return $secret_error;
		}

		$settings = $snapshot['value'];
		if ( ! is_array( $settings ) ) {
			return self::unreadable_settings();
		}

		return $settings;
	}

	private static function unreadable_settings() {
		return new WP_Error( 'morawp_connection_state_unreadable', __( 'MoraWP could not read the connection binding.', 'mora-ai' ) );
	}

	public static function binding_from_settings( $settings ) {
		if ( ! is_array( $settings ) ) {
			return null;
		}

		$binding = self::normalize_binding(
			array(
				'site_id' => isset( $settings['site_id'] ) ? $settings['site_id'] : '',
				'epoch' => isset( $settings['connection_epoch'] ) ? $settings['connection_epoch'] : '',
			)
		);

		return $binding;
	}

	private static function normalize_binding( $binding ) {
		$site_id = isset( $binding['site_id'] ) ? sanitize_text_field( (string) $binding['site_id'] ) : '';
		$epoch = isset( $binding['epoch'] ) ? strtolower( (string) $binding['epoch'] ) : '';
		if ( '' === $site_id || 1 !== preg_match( self::EPOCH_PATTERN, $epoch ) ) {
			return null;
		}

		return array(
			'site_id' => $site_id,
			'epoch' => $epoch,
		);
	}

	private static function binding_complete( $binding ) {
		if ( ! is_array( $binding ) ) {
			return false;
		}

		$normalized = self::normalize_binding( $binding );
		return is_array( $normalized )
			&& hash_equals( $normalized['site_id'], (string) $binding['site_id'] )
			&& hash_equals( $normalized['epoch'], strtolower( (string) $binding['epoch'] ) );
	}

	private static function connected_site_id( $settings ) {
		if ( ! self::settings_accept_public_binding( $settings ) || ! isset( $settings['site_id'] ) ) {
			return '';
		}

		return sanitize_text_field( (string) $settings['site_id'] );
	}

	private static function settings_accept_public_binding( $settings ) {
		if ( ! is_array( $settings ) || ! array_key_exists( 'connected', $settings ) || true !== $settings['connected'] ) {
			return false;
		}

		require_once __DIR__ . '/class-signing-connection.php';
		if ( Morawp_Signing_Connection::is_binding( $settings ) ) {
			require_once __DIR__ . '/class-connection-mode.php';
			if ( ! Morawp_Connection_Mode::current()->matches_binding( $settings )
				|| 'active' !== ( $settings['remote_credential_state'] ?? null ) ) {
				return false;
			}
		}

		return ! array_key_exists( 'remote_status', $settings ) || 'revoked' !== $settings['remote_status'];
	}
}
