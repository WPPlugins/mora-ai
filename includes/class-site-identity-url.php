<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Match the Gateway's WHATWG HTTP(S) address serialization for site identity. */
final class Morawp_Site_Identity_Url {
    public static function normalize( $url ) {
        if ( ! is_string( $url ) ) {
            return null;
        }
        // Gateway calls String.trim(), then the URL parser strips C0 space and tabs/newlines.
        $space = '[\x09-\x0d\x20\x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}\x{feff}]';
        $url = preg_replace( '~\A' . $space . '+|' . $space . '+\z~u', '', $url );
        if ( null === $url ) {
            return null;
        }
        $url = str_replace( array( "\t", "\n", "\r" ), '', trim( $url, "\x00..\x20" ) );
        // Query strings and fragments are excluded from the Gateway's identity.
        $address = str_replace( '\\', '/', substr( $url, 0, strcspn( $url, '?#' ) ) );
        if ( ! preg_match( '~\A(https?)://(\[[^\]]+\]|[^/@:]+)(?::([0-9]*))?(/.*)?\z~is', $address, $parts ) ) {
            return null;
        }
        $scheme = strtolower( $parts[1] );
        $host = self::ascii_host( $parts[2] );
        $default_port = 'https' === $scheme ? 443 : 80;
        $port = '' === ( $parts[3] ?? '' ) ? $default_port : (int) $parts[3];
        if ( null === $host || $port > 65535 ) {
            return null;
        }
        $port_suffix = $default_port === $port ? '' : ':' . $port;
        return $scheme . '://' . $host . $port_suffix . self::serialize_path( $parts[4] ?? '' );
    }

    private static function ascii_host( $host ) {
        if ( '[' === $host[0] ) {
            $ip = substr( $host, 1, -1 );
            return ']' === substr( $host, -1 ) && filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 )
                ? '[' . inet_ntop( inet_pton( $ip ) ) . ']' : null;
        }
        $host = self::ascii_domain( rawurldecode( $host ) );
        if ( null === $host ) {
            return null;
        }
        // Gateway strips one trailing DNS root dot after WHATWG host parsing.
        $host = preg_replace( '~\.\z~', '', $host );
        return '' === $host ? null : $host;
    }

    /** Serialize a domain after percent decoding, before any site-specific rules. */
    public static function ascii_domain( $host ) {
        if ( ! self::valid_domain_bytes( $host ) || ! preg_match( '//u', $host ) ) {
            return null;
        }
        if ( preg_match( '~[^\x00-\x7f]|(?:^|\.)xn--~i', $host ) ) {
            $host = self::domain_to_ascii( $host );
        }
        if ( ! is_string( $host ) || ! self::valid_domain_bytes( $host ) ) {
            return null;
        }
        return strtolower( $host );
    }

    private static function valid_domain_bytes( $host ) {
        return '' !== $host && ! preg_match( '~[\x00-\x20\x7f]~', $host ) && false === strpbrk( $host, '#%/:<>?@[\\]^|' );
    }

    private static function domain_to_ascii( $host ) {
        if ( extension_loaded( 'intl' ) && function_exists( 'idn_to_ascii' ) ) {
            try {
                idn_to_ascii( $host, IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ, INTL_IDNA_VARIANT_UTS46, $info );
            } catch ( \Throwable $error ) {
                return null;
            }
            // WHATWG's non-strict ToASCII disables DNS length and hyphen checks.
            $ignored_errors = 0x01 | 0x02 | 0x04 | 0x08 | 0x10 | 0x20;
            return isset( $info['result'], $info['errors'] ) && 0 === ( $info['errors'] & ~$ignored_errors ) ? $info['result'] : null;
        }
        // Requests encodes Punycode without UTS #46 mapping. ASCII domains need no encoding.
        if ( ! preg_match( '~[^\x00-\x7f]~', $host ) ) {
            return $host;
        }
        try {
            // Before PHP 8.2, strtolower() can change non-ASCII bytes under some locales.
            $host = function_exists( 'mb_strtolower' )
                ? mb_strtolower( $host, 'UTF-8' )
                : strtr( $host, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );
            // Without mbstring only ASCII is lowercased; fail closed on other capitals.
            if ( preg_match( '/\p{Lu}/u', $host ) ) {
                return null;
            }
            if ( class_exists( 'Normalizer' ) ) {
                $host = Normalizer::normalize( $host, Normalizer::FORM_C );
            }
            return false === $host ? null : WpOrg\Requests\IdnaEncoder::encode( $host );
        } catch ( \Throwable $error ) {
            return null;
        }
    }

    private static function serialize_path( $path ) {
        $kept = array();
        foreach ( explode( '/', $path ) as $segment ) {
            $dot_form = str_ireplace( '%2e', '.', $segment );
            if ( '..' === $dot_form ) {
                // Keep the first empty segment that represents the root slash.
                if ( count( $kept ) > 1 ) {
                    array_pop( $kept );
                }
            } elseif ( '.' !== $dot_form ) {
                $kept[] = $segment;
            }
        }
        return self::encode_path( rtrim( implode( '/', $kept ), '/' ) );
    }

    /** Encode UTF-8 path bytes as Gateway does, preserving the case of existing escapes. */
    public static function encode_path( $path ) {
        // Gateway runs Node 22, whose URL pathname leaves ^ unescaped.
        return preg_replace_callback( '~[\x00-\x20"<>#?\x60{}\x7f-\xff]~', static function ( $match ) {
            return rawurlencode( $match[0] );
        }, $path );
    }
}
