<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;

/** Part zero publishes a snapshot. All writes share the audit lock and transaction. */
final class History {
    public const OPTION = 'wss_ca_history_options';
    public const LIMIT = 12;
    private const SIZE = 1500;

    public static function settings(): array {
        return get_option( self::OPTION, [] ) + [ 'days'=>90, 'alerts'=>false, 'drop'=>5 ];
    }

    public static function prepare(): void {
        global $wpdb;
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}wss_ca_history (
            run_id bigint unsigned NOT NULL, part int unsigned NOT NULL, payload longblob NOT NULL, label varchar(96) NOT NULL DEFAULT '',
            PRIMARY KEY(run_id,part), KEY headers(part,run_id)
        ) ENGINE=InnoDB " . $wpdb->get_charset_collate() );
        Audit::check();
    }

    public static function reports(): array {
        global $wpdb;
        $rows = $wpdb->get_results( "SELECT run_id,payload,label FROM {$wpdb->prefix}wss_ca_history
            WHERE part=0 ORDER BY run_id DESC" );
        Audit::check();
        $reports = [];
        foreach ( $rows as $row ) {
            $reports[ (int) $row->run_id ] = [ 'label'=>$row->label ] + json_decode( $row->payload, true, 16, JSON_THROW_ON_ERROR );
        }
        return $reports;
    }

    public static function remove( int $id ): void {
        global $wpdb;
        $wpdb->delete( $wpdb->prefix . 'wss_ca_history', [ 'run_id'=>$id ], [ '%d' ] );
        Audit::check();
    }

    public static function prune( int $days ): void {
        $cutoff = time() - DAY_IN_SECONDS * $days;
        $n = 0;
        foreach ( self::reports() as $id => $report ) {
            if ( ++$n > self::LIMIT || $report['finished'] < $cutoff ) {
                self::remove( $id );
            }
        }
    }

    public static function begin( array &$s ): void {
        global $wpdb;
        $last = $wpdb->get_var( "SELECT MAX(run_id) FROM {$wpdb->prefix}wss_ca_history" );
        Audit::check();
        $s['history'] = [ 'id'=>max( time(), 1 + (int) $last ), 'parts'=>0, 'saved'=>0, 'terms'=>false,
            'total'=>$s['variations'] + $s['seo']['seen'] ];
        $s['phase'] = 'history';
        $s['cursor'] = 0;
        unset( $s['finished'] );
    }

    private static function put( int $id, int $part, string $payload ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->prefix}wss_ca_history
            (run_id,part,payload) VALUES (%d,%d,UNHEX(%s))", $id, $part, bin2hex( $payload ) ) );
        Audit::check();
    }

    public static function step( array &$s ): void {
        global $wpdb;
        $h = &$s['history'];
        $p = $wpdb->prefix;
        $sql = $h['terms']
            ? "SELECT oid,1 AS type_id,0 AS item_mask,flags,0 AS attributes_mask,0 AS content_mask FROM {$p}wss_ca_seo WHERE kind=1 AND oid>%d ORDER BY oid LIMIT %d"
            : "SELECT a.pid,0 AS type_id,a.mask,COALESCE(e.flags,0) AS seo,f.mask AS attributes_mask,COALESCE(c.mask,0) AS content_mask
                FROM {$p}wss_catalog_audit a JOIN {$p}wss_ca_facts f ON f.pid=a.pid
                LEFT JOIN {$p}wss_ca_content c ON c.pid=a.pid
                LEFT JOIN {$p}wss_ca_seo e ON e.rid=2*a.pid
                WHERE a.pid>%d ORDER BY a.pid LIMIT %d";
        $limit = Batch::size( $s, self::SIZE );
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $s['cursor'], $limit ), ARRAY_N );
        Audit::check();
        if ( $rows ) {
            $raw = '';
            foreach ( $rows as [ $id, $kind, $mask, $seo, $attrs, $content ] ) {
                $raw .= pack( 'JCNNnn', $id, $kind, $mask, $seo, $attrs, $content );
                $s['cursor'] = (int) $id;
            }
            $z = function_exists( 'gzcompress' ) && function_exists( 'gzuncompress' ) ? gzcompress( $raw, 1 ) : false;
            self::put( $h['id'], ++$h['parts'], hash( 'crc32b', $raw, true ) . ( $z ? 'Z' . $z : 'R' . $raw ) );
            $h['saved'] += count( $rows );
        }
        if ( count( $rows ) === $limit ) {
            return;
        }
        if ( ! $h['terms'] ) {
            $s['cursor'] = 0;
            $h['terms'] = true;
            return;
        }
        if ( $h['saved'] !== $h['total'] ) {
            throw new \RuntimeException( 'Расхождение количества записей истории.' );
        }
        $groups = Audit::groups( 0 );
        $s['finished'] = time();
        $s['phase'] = 'done';
        $report = [
            'rating_method'=>2, 'version'=>VERSION, 'started'=>$s['started'], 'finished'=>$s['finished'], 'parts'=>$h['parts'],
            'seen'=>$s['seen'], 'total'=>$h['total'], 'flagged'=>$s['flagged'],
            'incremental'=>$s['incremental'], 'live'=>$s['seo']['live'], 'provider'=>$s['seo']['provider'],
            'rules'=>$s['rules_hash'] ?? '',
            'scores'=>Dashboard::scores( $groups, Seo::summary(), isset( $s['storage'] ) ),
            'critical'=>Dashboard::summarize( $groups )['levels'][0],
        ];
        self::put( $h['id'], 0, json_encode( $report, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) );
        self::prune( self::settings()['days'] );
    }

    public static function records( int $id, array $report ): \Generator {
        global $wpdb;
        $seen = 0;
        for ( $i = 1; $i <= $report['parts']; ++$i ) {
            $data = $wpdb->get_var( $wpdb->prepare( "SELECT payload FROM {$wpdb->prefix}wss_ca_history
                WHERE run_id=%d AND part=%d", $id, $i ) );
            Audit::check();
            $raw = null;
            if ( strlen( (string) $data ) > 5 && 'R' === $data[4] ) {
                $raw = substr( $data, 5 );
            } elseif ( strlen( (string) $data ) > 5 && 'Z' === $data[4] && function_exists( 'gzuncompress' ) ) {
                $raw = @gzuncompress( substr( $data, 5 ), self::SIZE * 21 );
            }
            if ( ! $raw || strlen( $raw ) % 21 || substr( $data, 0, 4 ) !== hash( 'crc32b', $raw, true ) ) {
                throw new \RuntimeException( 'Снимок недоступен. Проверьте целостность истории и наличие zlib.' );
            }
            for ( $offset=0; $offset<strlen( $raw ); $offset+=21 ) {
                ++$seen;
                yield array_values( unpack( 'Jid/Ckind/Nmask/Nseo/nattrs/ncontent', $raw, $offset ) );
            }
        }
        if ( $seen !== $report['total'] ) {
            throw new \RuntimeException( 'Неполный снимок.' );
        }
    }
}
