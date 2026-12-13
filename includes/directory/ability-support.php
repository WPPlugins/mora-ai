<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Morawp_Directory_Ability {
    const MAX_SCAN = 5000;

    public static function without_trashed_slug_reclamation( $save ) {
        // A distinct callback keeps an outer save or an existing site filter in place.
        $disable_reclamation = static fn() => __return_false();
        add_filter( 'add_trashed_suffix_to_trashed_posts', $disable_reclamation, PHP_INT_MAX );
        try {
            return $save();
        } finally {
            remove_filter( 'add_trashed_suffix_to_trashed_posts', $disable_reclamation, PHP_INT_MAX );
        }
    }

    public static function error( $code, $message, $status ) {
        return new WP_Error( $code, $message, array( 'status' => $status, 'may_have_executed' => false, 'outcome_known' => true, 'retry_safe' => false ) );
    }

    public static function invalid() {
        return self::error( 'morawp_invalid_parameters', __( 'The supplied fields or values are invalid.', 'mora-ai' ), 400 );
    }

    public static function forbidden() {
        return self::error( 'morawp_ability_forbidden', __( 'You do not have permission for this operation.', 'mora-ai' ), 403 );
    }

    public static function missing() {
        return self::error( 'morawp_object_not_found', __( 'The requested editorial record is unavailable.', 'mora-ai' ), 404 );
    }

    public static function conflict() {
        return self::error( 'morawp_ability_conflict', __( 'The record or its native state changed. Read it again before proceeding.', 'mora-ai' ), 409 );
    }

    public static function indeterminate() {
        return new WP_Error( 'morawp_write_indeterminate', __( 'WordPress did not confirm the complete change. Read the record before retrying.', 'mora-ai' ), array(
            'status' => 409, 'may_have_executed' => true, 'outcome_known' => false, 'retry_safe' => false,
        ) );
    }

    // Validate deserialized JSON before WordPress can coerce strings to numbers or
    // treat a JSON array as an object. Keep the same schema for wire discovery.
    public static function valid( $value, $schema ) {
        foreach ( array( 'oneOf', 'anyOf' ) as $choice ) {
            if ( isset( $schema[ $choice ] ) ) {
                $matches = 0;
                foreach ( $schema[ $choice ] as $branch ) {
                    $matches += (int) self::valid( $value, $branch );
                }
                if ( 0 === $matches || ( 'oneOf' === $choice && 1 !== $matches ) ) {
                    return false;
                }
            }
        }
        foreach ( $schema['allOf'] ?? array() as $branch ) {
            if ( ! self::valid( $value, $branch ) ) {
                return false;
            }
        }
        if ( isset( $schema['not'] ) && self::valid( $value, $schema['not'] ) ) {
            return false;
        }
        if ( isset( $schema['if'] ) ) {
            $branch = self::valid( $value, $schema['if'] ) ? 'then' : 'else';
            if ( isset( $schema[ $branch ] ) && ! self::valid( $value, $schema[ $branch ] ) ) {
                return false;
            }
        }
        if ( isset( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) {
            return false;
        }
        if ( ! empty( $schema['required'] ) && ( ! $value instanceof stdClass
            || array_diff( $schema['required'], array_keys( get_object_vars( $value ) ) ) ) ) {
            return false;
        }
        switch ( $schema['type'] ?? null ) {
            case null:
                return ! isset( $schema['properties'] ) || self::valid_object( $value, $schema );
            case 'object':
                return self::valid_object( $value, $schema );
            case 'array':
                if ( ! is_array( $value ) || count( $value ) < ( $schema['minItems'] ?? 0 ) || count( $value ) > ( $schema['maxItems'] ?? PHP_INT_MAX ) ) {
                    return false;
                }
                $seen = array();
                foreach ( $value as $item ) {
                    if ( ! self::valid( $item, $schema['items'] ) ) {
                        return false;
                    }
                    if ( ! empty( $schema['uniqueItems'] ) ) {
                        $key = wp_json_encode( $item );
                        if ( isset( $seen[ $key ] ) ) {
                            return false;
                        }
                        $seen[ $key ] = true;
                    }
                }
                return true;
            case 'integer':
                if ( ! is_int( $value ) && ! ( is_float( $value ) && is_finite( $value ) && (float) (int) $value === $value ) ) {
                    return false;
                }
                // Compare the integer after verifying that the float round-trips exactly.
                $value = (int) $value;
                // Fall through to the shared numeric bounds.
            case 'number':
                return ( is_int( $value ) || is_float( $value ) )
                    && $value >= ( $schema['minimum'] ?? -PHP_FLOAT_MAX ) && $value <= ( $schema['maximum'] ?? PHP_FLOAT_MAX );
            case 'boolean':
                return is_bool( $value );
            case 'null':
                return null === $value;
            case 'string':
                if ( ! is_string( $value ) ) {
                    return false;
                }
                $length = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : ( 1 === preg_match( '/\A[\x00-\x7f]*\z/D', $value ) ? strlen( $value ) : preg_match_all( '/./us', $value ) );
                if ( $length < ( $schema['minLength'] ?? 0 ) || $length > ( $schema['maxLength'] ?? PHP_INT_MAX ) ) {
                    return false;
                }
                // Avoid a recursive PCRE over a multi-megabyte base64 value.
                if ( isset( $schema['pattern'] ) && 0 === strpos( $schema['pattern'], '^(?:[A-Za-z0-9+/]{4})' ) ) {
                    $bytes = base64_decode( $value, true );
                    return false !== $bytes && base64_encode( $bytes ) === $value;
                }
                if ( isset( $schema['pattern'] ) && 1 !== preg_match( '~' . str_replace( '~', '\\~', $schema['pattern'] ) . '~uD', $value ) ) {
                    return false;
                }
                if ( in_array( $schema['format'] ?? '', array( 'date', 'date-time' ), true ) ) {
                    return checkdate( (int) substr( $value, 5, 2 ), (int) substr( $value, 8, 2 ), (int) substr( $value, 0, 4 ) ?: 400 );
                }
                return true;
            default:
                return false;
        }
    }

    private static function valid_object( $value, $schema ) {
        if ( ! $value instanceof stdClass ) {
            return false;
        }
        foreach ( get_object_vars( $value ) as $key => $field ) {
            $property = $schema['properties'][ $key ] ?? null;
            if ( $property ? ! self::valid( $field, $property ) : false === ( $schema['additionalProperties'] ?? true ) ) {
                return false;
            }
        }
        return true;
    }

    /** Normalize a validated JSON value to the provider's PHP argument types. */
    public static function arguments( $value, $schema ) {
        switch ( $schema['type'] ?? null ) {
            case null:
                foreach ( $schema['oneOf'] ?? $schema['anyOf'] ?? array() as $branch ) {
                    if ( self::valid( $value, $branch ) ) {
                        return self::arguments( $value, $branch );
                    }
                }
                return $value;
            case 'integer':
                return (int) $value;
            case 'object':
                $fields = array();
                foreach ( get_object_vars( $value ) as $name => $field ) {
                    $fields[ $name ] = self::arguments( $field, $schema['properties'][ $name ] );
                }
                return $fields;
            case 'array':
                return array_map( static fn( $item ) => self::arguments( $item, $schema['items'] ), $value );
            default:
                return $value;
        }
    }

    public static function plain( $text ) {
        return sanitize_text_field( wp_kses( (string) $text, array() ) );
    }

    public static function html( $text ) {
        return wp_kses_post( (string) $text );
    }

    public static function without_styles( $text ) {
        // Drop the raw CSS body as well as its tag, even if an opening tag is unclosed.
        $text = preg_replace( '~<style(?=[\x09-\x0d />])(?:[^>"\x27]|"[^"]*"|\x27[^\x27]*\x27)*+>.*?(?:</style[\x09-\x0d ]*>|\z)~is', '', $text );
        $tags = new WP_HTML_Tag_Processor( $text );
        while ( $tags->next_tag() ) {
            $tags->remove_attribute( 'style' );
        }
        return $tags->get_updated_html();
    }

    public static function remote_html( $text ) {
        return self::policy_html( $text, 'post', false );
    }

    public static function stored_html( $text ) {
        return self::policy_html( $text, 'post', true );
    }

    public static function inert_text( $text, $context = 'post' ) {
        $clean = self::policy_html( self::without_styles( $text ), $context, false );
        if ( ! self::literal_markup( $text ) || ! self::literal_markup( $clean ) ) {
            return self::invalid();
        }
        return $clean;
    }

    public static function stored_inert_text_allowed( $text ) {
        return self::literal_markup( $text ) && $text === self::stored_html( $text );
    }

    private static function policy_html( $text, $context, $allow_inline_style ) {
        global $allowedposttags, $allowedtags;
        $core = 'post' === $context ? $allowedposttags : $allowedtags;
        if ( 'pre_term_description' === $context && isset( $core['a'] ) ) {
            $core['a']['rel'] = true;
            $core['a']['target'] = true;
        }
        $allowed = array();
        $shared = 'class id title lang dir role align aria-label aria-labelledby aria-describedby aria-hidden';
        if ( $allow_inline_style ) {
            $shared .= ' style';
        }

        // Only these elements and attributes can enter remote content or pass a publish check.
        $groups = array(
            'abbr acronym address article aside b bdo big br caption cite code dd dfn div dl dt em figcaption figure footer h1 h2 h3 h4 h5 h6 header hgroup i kbd main mark nav p rp rt ruby s samp section small span strike strong sub summary sup tt u var wbr' => '',
            'a' => 'href rel rev name target download',
            'audio' => 'controls loop muted preload src',
            'blockquote q' => 'cite',
            'col colgroup' => 'span width valign',
            'data li' => 'value',
            'del time' => 'datetime',
            'details' => 'open',
            'font' => 'color face size',
            'hr' => 'noshade size width',
            'img' => 'alt border height hspace loading longdesc vspace src width',
            'ins' => 'datetime cite',
            'ol' => 'start type reversed',
            'pre' => 'width',
            'table' => 'bgcolor border cellpadding cellspacing rules summary width',
            'tbody tfoot thead' => 'valign',
            'td th' => 'abbr axis bgcolor colspan headers height nowrap rowspan scope valign width',
            'tr' => 'bgcolor valign',
            'track' => 'default kind label src srclang',
            'ul' => 'type',
            'video' => 'controls height loop muted playsinline poster preload src width',
        );
        if ( 'post' !== $context ) {
            $shared = 'title';
            $groups = array(
                'abbr acronym b cite code em i s strike strong' => '',
                'a' => 'pre_term_description' === $context ? 'href rel target' : 'href',
                'blockquote q' => 'cite',
                'del' => 'datetime',
            );
        }
        foreach ( $groups as $tags => $attributes ) {
            $keys = array_flip( explode( ' ', trim( $shared . ' ' . $attributes ) ) );
            foreach ( explode( ' ', $tags ) as $tag ) {
                if ( isset( $core[ $tag ] ) ) {
                    $allowed[ $tag ] = array_intersect_key( (array) $core[ $tag ], $keys );
                }
            }
        }

        $protocols = array_intersect( array( 'http', 'https', 'ftp', 'ftps', 'mailto', 'tel', 'sms' ), wp_allowed_protocols() );
        // An empty list would make KSES fall back to its filterable protocol defaults.
        $protocols = $protocols ?: array( '' );
        return self::sanitize_policy_html( $text, $allowed, $protocols, $allow_inline_style );
    }

    private static function sanitize_policy_html( $text, $allowed, $protocols, $allow_inline_style ) {
        return self::with_core_kses_rules( static function () use ( $text, $allowed, $protocols, $allow_inline_style ) {
            if ( $allow_inline_style ) {
                $text = self::without_unsafe_style_urls( $text, $protocols );
            }
            return wp_kses( $text, $allowed, $protocols );
        } );
    }

    public static function stored_css_allowed( $declarations ) {
        $protocols = array_intersect( array( 'http', 'https', 'ftp', 'ftps', 'mailto', 'tel', 'sms' ), wp_allowed_protocols() );
        return self::with_core_kses_rules( static function () use ( $declarations, $protocols ) {
            foreach ( $declarations as $property => $value ) {
                if ( ! is_scalar( $value ) || ! preg_match( '/\A[a-z][a-z0-9-]*\z/', $property )
                    || '' === trim( (string) $value ) || preg_match( '/[;{}<>[:cntrl:]]/', (string) $value )
                    || ! self::style_urls_allowed( (string) $value, $protocols ) ) {
                    return false;
                }
                $declaration = $property . ':' . trim( (string) $value );
                if ( $declaration !== safecss_filter_attr( $declaration ) ) {
                    return false;
                }
            }
            return true;
        } );
    }

    private static function with_core_kses_rules( $callback ) {
        global $wp_filter;
        // Use Core's parsing and CSS rules without site overrides of their safety checks.
        $hooks = array( 'wp_kses_allowed_html', 'wp_kses_uri_attributes', 'safe_style_css', 'safecss_filter_attr_allow_css' );
        $saved_hooks = array_intersect_key( $wp_filter, array_flip( $hooks ) );
        foreach ( $hooks as $hook ) {
            unset( $wp_filter[ $hook ] );
        }
        try {
            return $callback();
        } finally {
            $wp_filter = array_replace( $wp_filter, $saved_hooks );
        }
    }

    private static function without_unsafe_style_urls( $text, $protocols ) {
        $tags = new WP_HTML_Tag_Processor( $text );
        while ( $tags->next_tag() ) {
            $style = $tags->get_attribute( 'style' );
            if ( is_string( $style ) && ! self::style_urls_allowed( $style, $protocols ) ) {
                $tags->remove_attribute( 'style' );
            }
        }
        return $tags->get_updated_html();
    }

    private static function style_urls_allowed( $style, $protocols ) {
        // Core's CSS checker uses the site's cached protocol list. Apply the package's limit too.
        if ( false !== strpos( $style, chr( 92 ) ) || preg_match( '/(?:javascript|data)\s*:/i', $style ) ) {
            return false;
        }
        preg_match_all( '~\burl\(\s*([\x22\x27]?)(.*?)\1\s*\)~is', $style, $urls );
        foreach ( $urls[2] as $url ) {
            if ( 0 !== strcasecmp( $url, wp_kses_bad_protocol( $url, $protocols ) ) ) {
                return false;
            }
        }
        return true;
    }

    public static function literal_markup( $text ) {
        // Match WordPress's shortcode-name delimiters without consulting the installed registry.
        return ! preg_match( '/\[(?:\[)?\/?[^<>&\/\[\]\x00-\x20=]+(?=[\s\/\]])|<!--\s*\/?wp:/i', $text )
            && ! preg_match( '~^\s*https?://[^\s<>"]+\s*$|<p(?: [^>]*)?>\s*https?://[^\s<>"]+\s*</p>~im', $text );
    }

    public static function bounded_html( $text, $bytes = 12000 ) {
        return self::html( wp_check_invalid_utf8( substr( (string) $text, 0, $bytes ), true ) );
    }

    public static function url( $input ) {
        if ( preg_match( '/[\x00-\x20\x7f]/', $input ) ) {
            return null;
        }
        return self::http_url( esc_url_raw( self::plain( $input ), array( 'http', 'https' ) ) );
    }

    /** Validate a complete URL without changing its encoded path. */
    public static function http_url( $url ) {
        if ( preg_match( '/[\x00-\x20\x7f]/', $url ) || false !== strpos( $url, '\\' ) ) {
            return null;
        }
        $parts = wp_parse_url( $url );
        if ( empty( $parts['host'] ) || ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true )
            || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
            return null;
        }
        return $url;
    }

    public static function page( $args, $scope, $fetch, $project ) {
        $limit = $args['limit'] ?? 20;
        $offset = 0;
        $query = $args;
        unset( $query['cursor'], $query['limit'] );
        $scope = hash( 'sha256', wp_json_encode( array( $scope, $query, get_current_blog_id(), get_current_user_id() ) ) );
        if ( isset( $args['cursor'] ) ) {
            $parts = explode( '.', $args['cursor'] );
            if ( count( $parts ) !== 2 || ! ctype_digit( $parts[0] )
                || (int) $parts[0] >= self::MAX_SCAN || ! hash_equals( $scope, $parts[1] ) ) {
                return self::invalid();
            }
            $offset = (int) $parts[0];
        }
        $take = min( $limit * 3 + 1, self::MAX_SCAN - $offset );
        $rows = $fetch( $offset, $take );
        if ( is_wp_error( $rows ) ) {
            return $rows;
        }
        $items = array();
        $scanned = 0;
        foreach ( $rows as $row ) {
            if ( count( $items ) >= $limit ) {
                break;
            }
            ++$scanned;
            $item = $project( $row );
            if ( null !== $item ) {
                $items[] = $item;
            }
        }
        $next = $offset + $scanned;
        $more = count( $rows ) > $scanned || count( $rows ) === $take;
        $truncated = $more && $next >= self::MAX_SCAN;
        $page = array( 'items' => $items, 'next_cursor' => $more && ! $truncated ? $next . '.' . $scope : null );
        return $truncated ? $page + array( 'truncated' => true ) : $page;
    }
}
