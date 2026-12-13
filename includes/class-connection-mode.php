<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-signing-connection.php';

final class Morawp_Connection_Mode {
    public static function current() {
        static $mode;
        if ( null === $mode ) {
            require_once __DIR__ . '/class-signing-connection-mode.php';
            $mode = new Morawp_Signing_Connection_Mode();
        }
        return $mode;
    }

    public static function for_binding( $settings ) {
        return self::current();
    }

    public static function mismatch() {
        return new WP_Error( 'morawp_credential_mode_mismatch', __( 'MoraWP Gateway did not approve the Mora AI signing connection. Start a new approval.', 'mora-ai' ), array( 'status' => 409 ) );
    }
}
