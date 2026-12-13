<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/ability-support.php';

final class Morawp_Directory_Registry {
    // Add the exact provider path to the file map and this list in the same change.
    const PROVIDERS = array(
        'cache-litespeed.php',
        'cache-w3-total-cache.php',
        'cache-wp-rocket.php',
        'core-block-navigation.php',
        'core-classic-navigation.php',
        'core-comments.php',
        'core-media.php',
        'core-media-upload.php',
        'core-posts.php',
        'core-site.php',
        'core-terms.php',
        'woo-orders.php',
        'woo-products.php',
        'woo-reports.php',
        'woo-terms.php',
        'forms-cf7.php',
        'forms-fluentforms.php',
        'forms-formidable.php',
        'forms-gravityforms.php',
        'forms-ninja-forms.php',
        'forms-wpforms.php',
        'builder-elementor.php',
        'builder-divi.php',
        'builder-bricks.php',
        'builder-beaver-builder.php',
        'builder-wpbakery.php',
        'builder-breakdance.php',
        'builder-avada.php',
        'seo-aioseo.php',
        'seo-rank-math.php',
        'seo-seopress.php',
        'seo-yoast.php',
        'translation-polylang.php',
        'translation-wpml.php',
    );

    public static function abilities() {
        static $contract;
        static $loaders = array();
        $contract = $contract ?? json_decode( file_get_contents( __DIR__ . '/catalog.json' ), true );
        $registered = array();
        foreach ( self::PROVIDERS as $provider ) {
            $loaders[ $provider ] = $loaders[ $provider ] ?? require __DIR__ . '/providers/' . $provider;
            $handlers = $loaders[ $provider ]();
            foreach ( $handlers as $id => $handler ) {
                if ( isset( $registered[ $id ] ) || ! is_callable( $handler ) || ( $contract[ $id ]['provider'] ?? null ) !== $provider ) {
                    throw new LogicException( 'Invalid Mora AI provider registration: ' . esc_html( $id ) );
                }
                $ability = $contract[ $id ] + array( 'handler' => $handler );
                if ( 'morawp/wordpress-core-upload-image' === $id ) {
                    $formats = Morawp_Directory_Core_Image_Upload::supported_formats();
                    $ability['input_schema']['properties']['mime_type']['enum'] = $formats;
                    $ability['purpose'] .= ' Supported formats: ' . implode( ', ', $formats ) . '.';
                }
                $registered[ $id ] = $ability;
            }
        }
        ksort( $registered );
        return $registered;
    }

    public static function describe( $ability ) {
        $schema = $ability['input_schema'];
        $dry_runnable = isset( $schema['properties']['dry_run'] );
        if ( empty( $schema['properties'] ) ) {
            $schema['properties'] = (object) array();
        }
        $output_schema = array( 'type' => 'object' );
        if ( in_array( 'truncated', $ability['output_fields'], true ) ) {
            $output_schema['properties'] = array(
                'truncated' => array( 'type' => 'boolean', 'description' => 'True when the scan cap prevents confirming the end of the results.' ),
            );
        }
        return array(
            'id' => $ability['id'],
            'toolkit' => $ability['toolkit'],
            'integration' => $ability['integration'],
            'risk' => 'read' === $ability['kind'] ? 'read' : 'write',
            'title' => $ability['purpose'],
            'description' => $ability['purpose'],
            'inputSchema' => $schema,
            'outputSchema' => (object) $output_schema,
            'requiredCapability' => $ability['required_capability'],
            'dependency' => $ability['dependency'],
            'idempotent' => 'read' === $ability['kind'],
            'dryRunnable' => $dry_runnable,
            'minPluginVersion' => MORAWP_VERSION,
            'errorCodes' => array( 'morawp_invalid_parameters', 'morawp_ability_forbidden', 'morawp_object_not_found' ),
            'audit' => (object) array(),
        );
    }

    public static function profile( $abilities = null ) {
        $abilities = $abilities ?? self::abilities();
        $descriptions = array_map( array( __CLASS__, 'describe' ), $abilities );
        return array(
            'edition' => 'wporg',
            'catalogProfile' => 'small-v1',
            'fingerprint' => hash( 'sha256', wp_json_encode( array( MORAWP_VERSION, array_values( $descriptions ) ) ) ),
        );
    }

    public static function execute( $id, $input ) {
        $abilities = self::abilities();
        if ( ! isset( $abilities[ $id ] ) ) {
            return self::unknown();
        }
        $ability = $abilities[ $id ];
        if ( ! current_user_can( $ability['required_capability'] ) ) {
            return Morawp_Directory_Ability::forbidden();
        }
        if ( ! Morawp_Directory_Ability::valid( $input, $ability['input_schema'] ) ) {
            return Morawp_Directory_Ability::invalid();
        }
        $arguments = Morawp_Directory_Ability::arguments( $input, $ability['input_schema'] );
        foreach ( $ability['input_schema']['properties'] as $name => $property ) {
            if ( ! array_key_exists( $name, $arguments ) && array_key_exists( 'default', $property ) ) {
                $arguments[ $name ] = $property['default'];
            }
        }
        return call_user_func( $ability['handler'], $arguments );
    }

    public static function unknown() {
        return Morawp_Directory_Ability::error( 'morawp_unknown_ability', __( 'Unknown MoraWP MCP ability.', 'mora-ai' ), 404 );
    }
}
