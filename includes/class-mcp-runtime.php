<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/directory/registry.php';
require_once __DIR__ . '/mcp-runtime/class-request-armor.php';

final class Morawp_MCP_Runtime {
    public static function handle_json_rpc( WP_REST_Request $request ) {
        $payload = json_decode( $request->get_body(), false, 64 );
        $id = $payload->id ?? null;
        if ( ! is_int( $id ) && ! is_string( $id ) ) {
            $id = null;
        }
        if ( 'tools/call' !== ( $payload->method ?? null ) ) {
            return self::error( $id, -32601, __( 'Method not found.', 'mora-ai' ) );
        }
        $arguments = $payload->params->arguments ?? (object) array();
        if ( ! $arguments instanceof stdClass ) {
            return self::error( $id, -32602, __( 'Invalid Mora AI tool arguments.', 'mora-ai' ) );
        }
        $tools = Morawp_Directory_Registry::abilities();
        $profile = Morawp_Directory_Registry::profile( $tools );
        $version = array( 'pluginVersion' => MORAWP_VERSION ) + $profile;
        switch ( $payload->params->name ?? '' ) {
            case 'morawp-discover-abilities':
                $metadata = $version + array( 'distribution' => $profile, 'requestArmor' => 1 );
                if ( is_string( $arguments->if_none_match ?? null ) && hash_equals( $profile['fingerprint'], $arguments->if_none_match ) ) {
                    return self::result( $id, $metadata + array( 'notModified' => true ) );
                }
                $value = $metadata + array(
                    'contractVersion' => MORAWP_ABILITY_MANIFEST_CONTRACT_VERSION,
                    'integrations' => self::integrations( $tools ),
                    'abilities' => array_values( array_map( array( 'Morawp_Directory_Registry', 'describe' ), $tools ) ),
                );
                break;
            case 'morawp-discover-integrations':
                $value = $version + array( 'integrations' => self::integrations( $tools ) );
                break;
            case 'morawp-list-abilities':
                $value = $version + self::listing( $tools, $arguments );
                break;
            case 'morawp-get-ability-info':
            case 'morawp-execute-ability':
                $name = $arguments->ability_name ?? null;
                $value = is_string( $name ) && isset( $tools[ $name ] ) ? self::ability( $name, $tools, $arguments, $payload->params->name ) : Morawp_Directory_Registry::unknown();
                break;
            default:
                return self::error( $id, -32602, __( 'Unknown MoraWP MCP tool.', 'mora-ai' ) );
        }
        if ( is_wp_error( $value ) ) {
            return self::wp_error( $id, $value );
        }
        return self::result( $id, $value );
    }

    private static function ability( $name, $tools, $arguments, $method ) {
        if ( 'morawp-get-ability-info' === $method ) {
            return Morawp_Directory_Registry::describe( $tools[ $name ] );
        }
        $input = $arguments->parameters ?? (object) array();
        if ( ! $input instanceof stdClass ) {
            return Morawp_Directory_Ability::invalid();
        }
        $input = Morawp_Request_Armor::decode( $tools[ $name ]['armor'], $input );
        return is_wp_error( $input ) ? $input : Morawp_Directory_Registry::execute( $name, $input );
    }

    private static function integrations( $tools ) {
        $integrations = array();
        foreach ( $tools as $ability ) {
            $slug = $ability['integration'];
            if ( ! isset( $integrations[ $slug ] ) ) {
                $integrations[ $slug ] = array(
                    'slug' => $slug, 'label' => $ability['integration_label'], 'toolkit' => $ability['toolkit'],
                    'type' => $ability['integration_type'], 'detected' => true, 'detectedVersion' => $ability['detected_version'],
                    'dependency' => $ability['dependency'], 'abilityCount' => 0,
                );
            }
            ++$integrations[ $slug ]['abilityCount'];
        }
        return array_values( $integrations );
    }

    private static function listing( $tools, $args ) {
        $limit = is_int( $args->limit ?? null ) ? max( 1, min( 200, $args->limit ) ) : 50;
        $offset = is_int( $args->offset ?? null ) ? max( 0, $args->offset ) : 0;
        $matching = array_filter( $tools, static function ( $ability ) use ( $args ) {
            return ( empty( $args->integration ) || $args->integration === $ability['integration'] )
                && ( empty( $args->toolkit ) || $args->toolkit === $ability['toolkit'] );
        } );
        $page = array_slice( array_values( $matching ), $offset, $limit );
        $rows = array();
        foreach ( $page as $ability ) {
            $row = Morawp_Directory_Registry::describe( $ability );
            unset( $row['inputSchema'], $row['outputSchema'] );
            if ( false !== ( $args->compact ?? true ) ) {
                $row = array_intersect_key( $row, array_flip( array( 'id', 'title', 'toolkit', 'integration', 'risk' ) ) );
                $row['summary'] = $ability['purpose'];
            }
            $rows[] = $row;
        }
        $total = count( $matching );
        $returned = count( $rows );
        return array(
            'abilities' => $rows, 'total' => $total, 'returned' => $returned, 'offset' => $offset, 'limit' => $limit,
            'nextOffset' => $offset + $returned < $total ? $offset + $returned : null,
        );
    }

    private static function result( $id, $value ) {
        $json = wp_json_encode( $value );
        if ( ! is_string( $json ) || strlen( $json ) > 2000000 ) {
            return self::wp_error( $id, new WP_Error( 'morawp_result_too_large', __( 'The Ability result exceeds the response limit.', 'mora-ai' ) ) );
        }
        return rest_ensure_response( array(
            'jsonrpc' => '2.0', 'id' => $id,
            'result' => $value,
        ) );
    }

    private static function wp_error( $id, $error ) {
        $data = (array) $error->get_error_data();
        $details = array_intersect_key( $data, array_flip( array( 'status', 'may_have_executed', 'outcome_known', 'retry_safe' ) ) );
        return self::error( $id, -32000, sanitize_text_field( $error->get_error_message() ), array( 'code' => $error->get_error_code() ) + $details );
    }

    private static function error( $id, $code, $message, $data = null ) {
        $error = array( 'code' => $code, 'message' => $message );
        if ( null !== $data ) {
            $error['data'] = $data;
        }
        return rest_ensure_response( array( 'jsonrpc' => '2.0', 'id' => $id, 'error' => $error ) );
    }
}
