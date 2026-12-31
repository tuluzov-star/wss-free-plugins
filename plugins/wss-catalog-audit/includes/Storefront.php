<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;

final class Storefront {
    public static function read( string $url, bool $term ): array {
        $parts = wp_parse_url( $url );
        $home = wp_parse_url( home_url( '/' ) );
        foreach ( [ 'scheme', 'host', 'port' ] as $key ) {
            if ( ( $parts[ $key ] ?? '' ) !== ( $home[ $key ] ?? '' ) ) {
                return [ 'error' => 'Другой домен или порт' ];
            }
        }
        if ( isset( $parts['user'] ) || ! class_exists( '\DOMDocument' ) ) {
            return [ 'error' => 'Адрес недоступен или нет DOM' ];
        }
        $response = wp_safe_remote_get( $url, [
            'timeout' => 6, 'redirection' => 0, 'limit_response_size' => 2097153,
            'headers' => [ 'Accept' => 'text/html' ], 'cookies' => [],
        ] );
        if ( is_wp_error( $response ) ) {
            return [ 'error' => 'Ошибка запроса' ];
        }
        $code = wp_remote_retrieve_response_code( $response );
        $body = wp_remote_retrieve_body( $response );
        if ( 200 !== $code || ! $body || strlen( $body ) > 2097152 ||
            stripos( wp_remote_retrieve_header( $response, 'content-type' ), 'text/html' ) === false ) {
            return [ 'error' => 200 === $code ? 'Нет HTML или больше 2 МиБ' : 'HTTP ' . $code ];
        }
        $robots = implode( ',', (array) wp_remote_retrieve_header( $response, 'x-robots-tag' ) );
        return self::parse( $body, $term, $robots );
    }

    private static function product( array $node, int &$status ): void {
        foreach ( (array) ( $node['@type'] ?? [] ) as $type ) {
            if ( is_string( $type ) && preg_match( '~(^|/)(Product|ProductGroup)$~i', $type ) ) {
                $good = ! empty( $node['name'] ) && ( ! empty( $node['offers'] ) || ! empty( $node['review'] )
                    || ! empty( $node['aggregateRating'] ) || ! empty( $node['hasVariant'] ) );
                $status = max( $status, $good ? 2 : 1 );
            }
        }
        foreach ( $node as $value ) {
            if ( is_array( $value ) ) {
                self::product( $value, $status );
            }
        }
    }

    public static function parse( string $html, bool $term, string $robots = '' ): array {
        $dom = new \DOMDocument();
        if ( ! $dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT ) ) {
            return [ 'error' => 'Не удалось прочитать HTML' ];
        }
        $xpath = new \DOMXPath( $dom );
        $titles = $xpath->query( '//head/title' );
        $desc = $canon = [];
        foreach ( $xpath->query( '//head/meta' ) as $tag ) {
            $name = strtolower( trim( $tag->getAttribute( 'name' ) ) );
            if ( 'description' === $name ) {
                $desc[] = $tag->getAttribute( 'content' );
            }
            if ( in_array( $name, [ 'robots', 'googlebot', 'yandex' ], true ) ) {
                $robots .= ',' . $tag->getAttribute( 'content' );
            }
        }
        foreach ( $xpath->query( '//head/link' ) as $tag ) {
            if ( preg_match( '/(?:^|\s)canonical(?:\s|$)/i', $tag->getAttribute( 'rel' ) ) ) {
                $canon[] = $tag->getAttribute( 'href' );
            }
        }
        $flags = max( $titles->length, count( $desc ), count( $canon ) ) > 1 ? 524288 : 0;
        $status = 0;
        foreach ( $xpath->query( '//script[@type]' ) as $script ) {
            if ( 'application/ld+json' !== strtolower( trim( explode( ';', $script->getAttribute( 'type' ) )[0] ) ) ) {
                continue;
            }
            $data = json_decode( trim( $script->textContent ), true, 64 );
            if ( ! is_array( $data ) ) {
                $flags |= 262144;
            } elseif ( ! $term ) {
                self::product( $data, $status );
            }
        }
        if ( ! $term ) {
            $flags |= 0 === $status ? 65536 : ( 1 === $status ? 131072 : 0 );
        }
        return [ $titles->item( 0 )->textContent ?? '', $desc[0] ?? '', $canon[0] ?? '',
            (bool) preg_match( '/\b(noindex|none)\b/i', $robots ), $flags ];
    }
}
