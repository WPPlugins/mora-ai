<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/editorial.php';

final class Morawp_Directory_Builder_Structure {
    const MAX_RAW = 524288;
    const MAX_NODES = 200;
    const MAX_OUTPUT = 65536;

    private $result;
    private $bytes;
    private $remaining;
    private $depth;

    public function __construct( $args ) {
        $this->result = array( 'post_id' => $args['post_id'], 'builder_active' => true, 'nodes' => array(), 'truncated' => false );
        $this->bytes = strlen( wp_json_encode( $this->result ) );
        $this->remaining = $args['max_nodes'];
        $this->depth = $args['max_depth'];
    }

    public static function handlers( $setup_id, $structure_id, $constant, $min_version, $read ) {
        $version = defined( $constant ) ? constant( $constant ) : null;
        if ( ! is_string( $version ) || ! preg_match( '/\A[0-9][0-9a-zA-Z.+-]{0,63}\z/D', $version )
            || version_compare( $version, $min_version, '<' ) ) {
            return array();
        }
        return array(
            $setup_id => static fn() => array( 'active' => true, 'version' => $version ),
            $structure_id => static function ( $args ) use ( $read ) {
                $post = Morawp_Directory_Editorial::post( $args['post_id'] );
                if ( ! $post || ( '' !== $post->post_password && ! current_user_can( 'edit_post', $post->ID ) ) ) {
                    return Morawp_Directory_Ability::missing();
                }
                return $read( $post, new self( $args ) );
            },
        );
    }

    public function result() {
        return $this->result;
    }

    public function inactive() {
        $this->result['builder_active'] = false;
        return $this->result();
    }

    public function truncated() {
        $this->result['truncated'] = true;
        return $this->result();
    }

    // get_post_meta() unserializes values before returning them. Fetch just the
    // fixed key and cap bytes in SQL before decoding the document ourselves.
    public static function raw_meta( $post_id, $key ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read one bounded, still-serialized builder record.
        $raw = $wpdb->get_var( $wpdb->prepare(
            "SELECT LEFT(CAST(meta_value AS BINARY), %d) FROM %i WHERE post_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 1",
            self::MAX_RAW + 1,
            $wpdb->postmeta,
            $post_id,
            $key
        ) );
        return $wpdb->last_error ? Morawp_Directory_Ability::missing() : $raw;
    }

    public static function json( $raw ) {
        return is_string( $raw ) && strlen( $raw ) <= self::MAX_RAW ? json_decode( $raw, true, 64 ) : null;
    }

    public static function stored_array( $raw, $classes = false ) {
        if ( ! is_string( $raw ) || strlen( $raw ) > self::MAX_RAW || ! str_starts_with( $raw, 'a:' ) ) {
            return null;
        }
        // Published Beaver records use stdClass. No vendor or user class is loaded.
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Handle decoder diagnostics as a failed builder read and restore the previous handler.
        set_error_handler( static function () { throw new ErrorException(); }, E_NOTICE | E_WARNING );
        try {
            return unserialize( $raw, array( 'allowed_classes' => $classes, 'max_depth' => 64 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
        } catch ( ErrorException $error ) {
            return false;
        } finally {
            restore_error_handler();
        }
    }

    public function tree( $nodes, $project, $parent = null ) {
        if ( ! is_array( $nodes ) ) {
            return $this->truncated();
        }
        if ( $nodes && null !== $parent && count( $parent ) >= $this->depth ) {
            return $this->truncated();
        }

        $index = 0;
        foreach ( $nodes as $node ) {
            if ( $this->remaining <= 0 ) {
                return $this->truncated();
            }
            --$this->remaining;
            $path = array_merge( $parent ?? array(), array( $index++ ) );
            $item = $project( $node );
            if ( null === $item ) {
                continue;
            }
            $text = $this->literal( $item['text'] ?? null );
            $row = array( 'position_path' => $path, 'parent_path' => $parent, 'type' => $item['type'], 'text' => $text );
            $bytes = wp_json_encode( $row );
            if ( false === $bytes || $this->bytes + strlen( $bytes ) + 1 > self::MAX_OUTPUT ) {
                $this->remaining = 0;
                return $this->truncated();
            }
            $this->bytes += strlen( $bytes ) + 1;
            $this->result['nodes'][] = $row;
            if ( isset( $item['children'] ) ) {
                $this->tree( $item['children'], $project, $path );
            }
        }

        return $this->result();
    }

    private function literal( $text ) {
        if ( ! is_string( $text ) ) {
            return null;
        }
        $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $text = preg_replace( '~<!--.*?(?:-->|\z)|<(script|style)\b[^>]*>.*?(?:</\1\s*>|\z)~is', '', $text );
        if ( null === $text ) {
            return null;
        }
        $text = wp_strip_all_tags( $text, true );
        // Only project literal text. A heading can also contain a dynamic
        // expression, or expose an address even after its HTML is removed.
        if ( ! preg_match( '/\A[^\[\]{}<>]*\z/uD', $text )
            || str_contains( $text, '$variable(' ) || str_contains( $text, '@ET-DC@' )
            || preg_match( '~[a-z][a-z0-9+.-]*://|(?:\A|\s)(?:[a-z]:[\\\\/]|[\~]?/|\\\\\\\\)\S~i', $text ) ) {
            return null;
        }
        $text = Morawp_Directory_Ability::plain( $text );
        if ( ! preg_match( '/\A.{0,1000}/us', $text, $prefix ) ) {
            return null;
        }
        if ( $prefix[0] !== $text ) {
            $this->truncated();
        }
        return $prefix[0];
    }

    public function flat( $records, $project ) {
        if ( ! is_array( $records ) ) {
            return $this->truncated();
        }
        if ( count( $records ) > self::MAX_NODES ) {
            $this->truncated();
            $records = array_slice( $records, 0, self::MAX_NODES, true );
        }
        $parents = array();
        $children = array();
        foreach ( $records as $key => $record ) {
            $row = $project( $record, $key );
            if ( null === $row || isset( $parents[ $row['id'] ] ) ) {
                return $this->truncated();
            }
            $parents[ $row['id'] ] = $row['parent'];
            $children[ $row['parent'] ][] = $row;
        }
        foreach ( $children as &$siblings ) {
            usort( $siblings, static fn( $a, $b ) => $a['position'] <=> $b['position'] );
        }
        unset( $siblings );

        $reachable = array( '' => true );
        $queue = array( '' );
        for ( $index = 0; $index < count( $queue ); ++$index ) {
            foreach ( $children[ $queue[ $index ] ] ?? array() as $row ) {
                $reachable[ $row['id'] ] = true;
                $queue[] = $row['id'];
            }
        }
        if ( array_diff_key( $parents, $reachable ) ) {
            $this->truncated();
        }

        return $this->tree( $children[''] ?? array(), static function ( $node ) use ( $children ) {
            if ( null === $node['type'] ) {
                return null;
            }
            $node['children'] = $children[ $node['id'] ] ?? array();
            return $node;
        } );
    }

    public function shortcodes( $raw, $containers, $body_text, $heading = null ) {
        if ( strlen( $raw ) > self::MAX_RAW ) {
            return $this->truncated();
        }

        // Tokenize stored syntax only. Quoted attributes and HTML tags consume
        // their entire token, and inert script/style/comment bodies are skipped.
        $pattern = <<<'MORAWP_PATTERN'
~<!--.*?(?:-->|\z)|<(script|style)\b[^>]*>.*?(?:</\1\s*>|\z)|</?[a-z](?:[^<>"']++|"[^"]*+"|'[^']*+')*>|\[\[.*?\]\]|\[(/?)([a-z][a-z0-9_-]*)(?=[\s/\]])((?:[^\[\]"']++|"[^"]*+"|'[^']*+')*)\]~is
MORAWP_PATTERN;
        $tokens = array();
        $opens = array();
        $closing = array();
        $offset = 0;
        $seen = 0;
        while ( ( $matched = preg_match( $pattern, $raw, $match, PREG_OFFSET_CAPTURE, $offset ) ) === 1 ) {
            $offset = $match[0][1] + strlen( $match[0][0] );
            if ( ! isset( $match[3] ) ) {
                continue;
            }
            $tag = $match[3][0];
            if ( '/' === $match[2][0] ) {
                if ( ! empty( $opens[ $tag ] ) ) {
                    $closing[ array_pop( $opens[ $tag ] ) ] = $match[0][1];
                }
            } else {
                if ( ++$seen > self::MAX_NODES ) {
                    return $this->truncated();
                }
                $index = count( $tokens );
                $tokens[] = array( 'tag' => $tag, 'start' => $match[0][1], 'end' => $offset, 'attrs' => $match[4][0] );
                if ( ! str_ends_with( rtrim( $match[4][0] ), '/' ) ) {
                    $opens[ $tag ][] = $index;
                }
            }
        }
        if ( false === $matched ) {
            return $this->truncated();
        }

        $nodes = array();
        $stack = array();
        foreach ( $tokens as $index => $token ) {
            while ( $stack && $closing[ end( $stack ) ] < $token['start'] ) {
                array_pop( $stack );
            }
            $parent = $stack ? end( $stack ) : -1;
            if ( isset( $closing[ $index ] ) && isset( $closing[ $parent ] ) && $closing[ $index ] > $closing[ $parent ] ) {
                return $this->truncated();
            }
            $nodes[ $parent ][] = $index;
            if ( isset( $closing[ $index ] ) ) {
                $stack[] = $index;
            }
        }

        return $this->tree( $nodes[-1] ?? array(), static function ( $index ) use ( $tokens, $nodes, $raw, $closing, $containers, $body_text, $heading ) {
            $token = $tokens[ $index ];
            $tag = $token['tag'];
            if ( in_array( $tag, $containers, true ) ) {
                return array( 'type' => $tag, 'children' => $nodes[ $index ] ?? array() );
            }
            if ( in_array( $tag, $body_text, true ) ) {
                $text = isset( $closing[ $index ] ) && empty( $nodes[ $index ] ) ? substr( $raw, $token['end'], $closing[ $index ] - $token['end'] ) : null;
                return array( 'type' => $tag, 'text' => $text );
            }
            if ( $tag === $heading ) {
                $attrs = shortcode_parse_atts( $token['attrs'] );
                return array( 'type' => $tag, 'text' => $attrs['text'] ?? null );
            }
            return null;
        } );
    }
}
