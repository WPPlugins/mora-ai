<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Morawp_Secure_Random {
    /**
     * @param int $bytes Number of secure random bytes to encode.
     * @return string|WP_Error
     */
    public static function hex( $bytes ) {
        try {
            return bin2hex( random_bytes( $bytes ) );
        } catch ( Throwable $error ) {
            return new WP_Error( 'morawp_randomness_unavailable', __( 'MoraWP could not obtain secure randomness.', 'mora-ai' ) );
        }
    }
}
