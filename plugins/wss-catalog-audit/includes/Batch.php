<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;

final class Batch {
    public static function size( array $s, int $default ): int {
        return $s['timing'][ $s['phase'] ]['next'] ?? $default;
    }

    public static function measure( array &$s, string $phase, float $start, int $queries ): void {
        global $wpdb;
        $ms = max( 1, (int) round( ( microtime( true ) - $start ) * 1000 ) );
        $defaults = [ 'scan'=>25, 'seo'=>25, 'match'=>150, 'seo_match'=>150, 'history'=>1500, 'images'=>20, 'attributes'=>25, 'content'=>20, 'history'=>1500 ];
        $s['timing'][ $phase ] ??= [ 'steps'=>0, 'ms'=>0, 'max'=>0, 'sql'=>0, 'next'=>$defaults[ $phase ] ];
        $t = &$s['timing'][ $phase ];
        ++$t['steps'];
        $t['ms'] += $ms;
        $t['sql'] += $wpdb->num_queries - $queries;
        $t['max'] = max( $ms, $t['max'] );
        $limit = match ( $phase ) {
            'history'=>1500, 'images'=>20, 'attributes','content'=>100, 'match','seo_match'=>250, 'seo'=>$s['seo']['live'] ? 1 : 75, default=>60,
        };
        $t['next'] = min( $limit, max( 1, (int) round( $t['next'] * ( $ms > 850 || self::low() ? 0.5 : ( $ms < 300 ? 1.6 : 1 ) ) ) ) );
        $s['peak'] = max( $s['peak'] ?? 0, memory_get_peak_usage( true ) );
    }

    public static function low(): bool {
        $limit = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
        return $limit > 0 && memory_get_usage( true ) > 0.75 * $limit;
    }

    /** All column sets originate in the audit engine, never in request parameters. */
    public static function put( string $table, array $rows, bool $binary_cache = false ): void {
        global $wpdb;
        $grouped = [];
        foreach ( $rows as $row ) {
            $columns = implode( ',', array_keys( $row ) );
            if ( ! preg_match( '/^[a-z0-9_,]+$/D', $columns ) ) {
                throw new \RuntimeException( 'Некорректное поле отчёта.' );
            }
            $grouped[ $columns ][] = $row;
        }
        foreach ( $grouped as $columns => $group ) {
            $header = "REPLACE INTO `$table` ($columns) VALUES ";
            $values = [];
            $bytes = 0;
            $format = $binary_cache ? '(%s,%s,UNHEX(%s))'
                : '(' . implode( ',', array_fill( 0, count( $group[0] ), '%s' ) ) . ')';
            foreach ( $group as $row ) {
                $values[] = $wpdb->prepare( $format, array_values( $row ) );
                $bytes += strlen( end( $values ) );
                if ( $bytes >= 262144 ) {
                    $wpdb->query( $header . implode( ',', $values ) );
                    Audit::check();
                    $values = [];
                    $bytes = 0;
                }
            }
            if ( $values ) {
                $wpdb->query( $header . implode( ',', $values ) );
                Audit::check();
            }
        }
    }

    public static function findings( string $table, array $items ): void {
        global $wpdb;
        if ( ! $items ) {
            return;
        }
        $mask = $details = '';
        foreach ( $items as $pid => [ $flags, $text ] ) {
            $mask .= $wpdb->prepare( ' WHEN %d THEN %d', $pid, $flags );
            $details .= $wpdb->prepare( ' WHEN %d THEN %s', $pid, $text );
        }
        $ids = implode( ',', array_map( 'intval', array_keys( $items ) ) );
        $wpdb->query( "UPDATE $table SET mask=CASE pid $mask END,details=CASE pid $details END WHERE pid IN ($ids)" );
        Audit::check();
    }

    public static function prepare(): void {
        global $wpdb;
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}wss_ca_cache (
            pid bigint unsigned PRIMARY KEY, fingerprint varchar(64) NOT NULL, payload longblob NOT NULL
        ) ENGINE=InnoDB " . $wpdb->get_charset_collate() );
        Audit::check();
    }

    public static function fingerprint( int $id ): string {
        $terms = [];
        foreach ( get_object_taxonomies( 'product' ) as $tax ) {
            $list = get_object_term_cache( $id, $tax );
            if ( ! is_array( $list ) ) {
                return '';
            }
            foreach ( $list as $term ) {
                $terms[] = [ $tax, $term->term_id, $term->name, $term->slug ];
            }
        }
        return base64_encode( hash( 'sha256', serialize( [ VERSION, WC_VERSION, get_post( $id, ARRAY_A ), get_post_meta( $id ),
            $terms, wc_get_attribute_taxonomies(), get_locale() ] ), true ) );
    }

    public static function cached( array $ids ): array {
        global $wpdb;
        $list = implode( ',', array_map( 'intval', $ids ) );
        $rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}wss_ca_cache WHERE pid IN ($list)", OBJECT_K );
        Audit::check();
        return $rows;
    }

    /** V1. Keep the dictionary immutable. A bad or unsupported entry is a miss. */
    private const DICTIONARY = '{"pid":,"parent_id":0,"content":{"name":"","sku":"","family":"","heading":"","body":"","payload":"{\"colors\":[],\"title\":[],\"models\":[],\"grams\":[],\"axis\":[],\"fields\":[],\"cats\":[],\"issues\":{\"16\":[\"Слов в описании — , разных — \"]},\"photo\":0,\"n\":}"},"facts":{"cats":[],"fields":[],"axes":[],"choice":[],"issues":{"64":["вес","длина","ширина","высота"]}},"images":[],"mask":,"sku_key":"","body_key":""}';

    private static function encode( string $json ): string {
        if ( function_exists( 'deflate_init' ) && function_exists( 'inflate_init' ) ) {
            $ctx = deflate_init( ZLIB_ENCODING_RAW, [ 'level'=>1, 'dictionary'=>self::DICTIONARY ] );
            $data = $ctx ? deflate_add( $ctx, $json, ZLIB_FINISH ) : false;
            if ( $data && strlen( $data ) + 5 < strlen( $json ) ) {
                return 'Z' . hash( 'crc32b', $data, true ) . $data;
            }
        }
        return $json;
    }

    public static function decode( string $data ): ?array {
        if ( str_starts_with( $data, 'Z' ) ) {
            $compressed = substr( $data, 5 );
            if ( ! function_exists( 'inflate_init' ) || substr( $data, 1, 4 ) !== hash( 'crc32b', $compressed, true ) ) {
                return null;
            }
            $ctx = inflate_init( ZLIB_ENCODING_RAW, [ 'dictionary'=>self::DICTIONARY ] );
            $data = $ctx ? @inflate_add( $ctx, $compressed, ZLIB_FINISH ) : false;
            if ( ! $data || strlen( $data ) >= 65536 || ZLIB_STREAM_END !== inflate_get_status( $ctx ) ) {
                return null;
            }
        }
        $record = json_decode( $data, true );
        return is_array( $record ) ? $record : null;
    }

    public static function cache( array $batch ): void {
        global $wpdb;
        $rows = [];
        foreach ( $batch as $record ) {
            if ( empty( $record['fingerprint'] ) ) {
                continue;
            }
            $hash = $record['fingerprint'];
            unset( $record['fingerprint'] );
            $json = wp_json_encode( $record, JSON_UNESCAPED_UNICODE );
            if ( $json && strlen( $json ) < 65536 ) {
                $rows[] = [ 'pid'=>$record['pid'], 'fingerprint'=>$hash, 'payload'=>bin2hex( self::encode( $json ) ) ];
            }
        }
        self::put( $wpdb->prefix . 'wss_ca_cache', $rows, true );
    }
}
