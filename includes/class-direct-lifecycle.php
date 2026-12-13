<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Morawp_Direct_Lifecycle {
    public static function prepare_lifecycle( $settings ) {
        $site_id = isset( $settings['site_id'] ) ? sanitize_text_field( $settings['site_id'] ) : '';
        $runtime_secret = $settings['runtime_secret'] ?? '';
        if ( empty( $site_id ) || ! is_string( $runtime_secret ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{64}$/D', $runtime_secret ) ) {
            return new WP_Error( 'morawp_runtime_reconnect_required', __( 'MoraWP must be reconnected before synchronizing this site.', 'mora-ai' ) );
        }
        $settings['site_id'] = $site_id;
        return $settings;
    }

    public static function lifecycle_headers( $url, $body, $settings ) {
        $site_id = $settings['site_id'];
        $runtime_secret = $settings['runtime_secret'];

        $route = wp_parse_url( $url, PHP_URL_PATH );
        if ( ! is_string( $route ) || '' === $route ) {
            return new WP_Error( 'morawp_gateway_url_invalid', __( 'MoraWP Gateway URL is invalid.', 'mora-ai' ) );
        }

        $timestamp = (string) time();
        $nonce = wp_generate_uuid4();
        $body_hash = hash( 'sha256', $body );
        $signature = hash_hmac(
            'sha256',
            implode(
                "\n",
                array(
                    'POST',
                    $route,
                    $body_hash,
                    $timestamp,
                    $nonce,
                    $site_id,
                )
            ),
            $runtime_secret
        );

        return array(
            'Content-Type' => 'application/json',
            'X-MoraWP-Site-Id' => $site_id,
            'X-MoraWP-Timestamp' => $timestamp,
            'X-MoraWP-Nonce' => $nonce,
            'X-MoraWP-Content-SHA256' => $body_hash,
            'X-MoraWP-Signature' => $signature,
        );
    }
}
