<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;

final class ContentReport {
    private static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'wss_ca_content';
    }

    public static function prepare(): void {
        global $wpdb;
        $table = self::table();
        $wpdb->query( "CREATE TABLE IF NOT EXISTS $table (
            pid bigint unsigned PRIMARY KEY, name text NOT NULL, sku text NOT NULL,
            family varchar(64) NOT NULL, heading varchar(64) NOT NULL, body varchar(64) NOT NULL,
            band0 bigint unsigned NULL, band1 bigint unsigned NULL, band2 bigint unsigned NULL, band3 bigint unsigned NULL,
            payload longtext NOT NULL, mask smallint unsigned DEFAULT 0, details longtext NULL,
            KEY by_family(family,pid), KEY by_heading(heading,pid), KEY by_body(body,pid),
            KEY b0(band0,pid), KEY b1(band1,pid), KEY b2(band2,pid), KEY b3(band3,pid)
        ) ENGINE=InnoDB " . $wpdb->get_charset_collate() );
        Audit::check();
    }

    public static function reset(): void {
        global $wpdb;
        $wpdb->query( 'DELETE FROM ' . self::table() );
        Audit::check();
    }

    public static function store( array $batch ): void {
        $rows = [];
        foreach ( $batch as $record ) {
            if ( ! $record['parent_id'] ) {
                $row = [ 'pid'=>$record['pid'] ] + ( $record['content'] ?: [
                    'name'=>'', 'sku'=>'', 'family'=>'', 'heading'=>'', 'body'=>'', 'payload'=>'{}',
                ] );
                // Seed intrinsic findings before the row goes on disk. Only peer
                // matches or a legacy checkpoint should need an UPDATE later.
                $issues = json_decode( $row['payload'], true, 16, JSON_THROW_ON_ERROR )['issues'] ?? [];
                $rows[] = $row + self::columns( self::details( $issues, [] ) );
            }
        }
        Batch::put( self::table(), $rows );
    }

    private static function details( array $issues, array $hits ): array {
        $details = [];
        foreach ( $issues as $bit => $lines ) {
            $details[ $bit ] = [ 'id'=>0, 'message'=>implode( ', ', $lines ) ];
        }
        $details += $hits;
        ksort( $details );
        return $details;
    }

    private static function columns( array $details ): array {
        return [
            'mask'=>array_sum( array_keys( $details ) ),
            'details'=>$details ? json_encode( $details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) : '',
        ];
    }

    private const KEYS = [ 'family','heading','body','band0','band1','band2','band3' ];

    /** Read small groups together. If a column overflows, redo only it with
     * independent index ranges. 14 = self + 12 examples + overflow marker. */
    private static function groups( array $rows ): array {
        global $wpdb;
        $table = self::table();
        $parts = $values = $groups = $counts = [];
        foreach ( self::KEYS as $key ) {
            foreach ( $rows as $row ) {
                if ( null !== $row->$key && '' !== $row->$key ) {
                    $values[ $key ][ $row->$key ] = $row->$key;
                }
            }
            if ( empty( $values[ $key ] ) ) {
                continue;
            }
            if ( 1 === count( $values[ $key ] ) ) {
                $parts[] = $wpdb->prepare( "(SELECT pid,'$key' bucket,$key AS val FROM $table
                    WHERE $key=%s ORDER BY pid LIMIT 14)", reset( $values[ $key ] ) );
                continue;
            }
            $slots = implode( ',', array_fill( 0, count( $values[ $key ] ), '%s' ) );
            $parts[] = $wpdb->prepare( "(SELECT pid,'$key' bucket,$key AS val FROM $table
                WHERE $key IN ($slots) LIMIT 512)", array_values( $values[ $key ] ) );
        }
        if ( ! $parts ) {
            return [];
        }
        $items = $wpdb->get_results( implode( ' UNION ALL ', $parts ) );
        Audit::check();
        foreach ( $items as $item ) {
            $counts[ $item->bucket ] = 1 + ( $counts[ $item->bucket ] ?? 0 );
            $groups[ $item->bucket ][ $item->val ][] = (int) $item->pid;
        }
        foreach ( $counts as $key => $count ) {
            if ( $count < 512 ) {
                continue;
            }
            $groups[ $key ] = [];
            foreach ( array_chunk( $values[ $key ], 50 ) as $chunk ) {
                $parts = [];
                foreach ( $chunk as $value ) {
                    $parts[] = $wpdb->prepare( "(SELECT pid,$key AS val FROM $table WHERE $key=%s ORDER BY pid LIMIT 14)", $value );
                }
                $items = $wpdb->get_results( implode( ' UNION ALL ', $parts ) );
                Audit::check();
                foreach ( $items as $item ) {
                    $groups[ $key ][ $item->val ][] = (int) $item->pid;
                }
            }
        }
        foreach ( $groups as $key => $buckets ) {
            foreach ( $buckets as $value => $ids ) {
                sort( $ids, SORT_NUMERIC );
                $groups[ $key ][ $value ] = array_slice( $ids, 0, 14 );
            }
        }
        return $groups;
    }

    private static function comparisons( array $rows ): \Generator {
        global $wpdb;
        $table = self::table();
        $groups = self::groups( $rows );
        $local = array_column( $rows, null, 'pid' );
        $pool = [];
        foreach ( array_chunk( $rows, Batch::low() ? 1 : 4 ) as $chunk ) {
            $needed = $plans = [];
            foreach ( $chunk as $row ) {
                $ids = [];
                $limited = false;
                foreach ( self::KEYS as $key ) {
                    $n = 0;
                    foreach ( $groups[ $key ][ $row->$key ] ?? [] as $id ) {
                        if ( $id === (int) $row->pid ) {
                            continue;
                        }
                        if ( ++$n > 12 ) {
                            $limited = true;
                            break;
                        }
                        $ids[ $id ] = $id;
                    }
                }
                ksort( $ids, SORT_NUMERIC );
                $plans[] = [ $row, $ids, $limited ];
                $needed += $ids;
            }
            $pool = array_intersect_key( $pool + $local, $needed );
            $missing = array_diff_key( $needed, $pool );
            if ( $missing ) {
                $pool += $wpdb->get_results( "SELECT pid,heading,body,family,payload FROM $table WHERE pid IN (" .
                    implode( ',', $missing ) . ')', OBJECT_K );
                Audit::check();
            }
            foreach ( $plans as [ $row, $ids, $limited ] ) {
                $peers = [];
                foreach ( $ids as $id ) {
                    $peers[] = $pool[ $id ];
                }
                yield [ $row, '{}' === $row->payload ? [ [ 256=>[ 'Не удалось прочитать товар' ] ], [] ]
                    : Content::compare( $row, $peers, $limited ) ];
            }
        }
    }

    public static function evaluate( array &$s ): void {
        global $wpdb;
        $table = self::table();
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE pid>%d ORDER BY pid LIMIT %d", $s['cursor'], Batch::size( $s, 20 ) ) );
        Audit::check();
        $updates = [];
        $start = microtime( true );
        foreach ( self::comparisons( $rows ) as [ $row, [ $issues, $hits ] ] ) {
            $details = self::details( $issues, $hits );
            foreach ( $details as $bit => $finding ) {
                ++$s['content']['counts'][ $bit ];
            }
            if ( $details ) {
                ++$s['content']['flagged'];
                $result = self::columns( $details );
                if ( $result['details'] !== $row->details || $result['mask'] !== (int) $row->mask ) {
                    $updates[ $row->pid ] = [ $result['mask'], $result['details'] ];
                }
            }
            $s['cursor'] = (int) $row->pid;
            ++$s['content']['checked'];
            if ( microtime( true ) - $start > 1.5 ) {
                Batch::findings( $table, $updates );
                return;
            }
        }
        Batch::findings( $table, $updates );
        if ( count( $rows ) < Batch::size( $s, 20 ) ) {
            $s['phase'] = 'done';
            $s['finished'] = time();
        }
    }

    public static function peers( array $rows ): array {
        global $wpdb;
        $ids = [];
        foreach ( $rows as $item ) {
            foreach ( $item->details as $finding ) {
                if ( $finding['id'] ) {
                    $ids[ $finding['id'] ] = (int) $finding['id'];
                }
            }
        }
        if ( ! $ids ) {
            return [];
        }
        $rows = $wpdb->get_results( 'SELECT pid,name,sku FROM ' . self::table() . ' WHERE pid IN (' . implode( ',', $ids ) . ')', OBJECT_K );
        Audit::check();
        return $rows;
    }

    public static function page( int $after, int $bit = 0, string $family = '', int $limit = 51 ): array {
        global $wpdb;
        $table = self::table();
        $filter = $family ? $wpdb->prepare( ' AND family=%s', $family ) : '';
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT pid,name,sku,details,family FROM $table WHERE pid>%d AND (mask & %d)<>0 $filter ORDER BY pid LIMIT %d", $after, $bit ?: 511, $limit ) );
        Audit::check();
        foreach ( $rows as $row ) {
            $row->details = json_decode( $row->details, true, 16, JSON_THROW_ON_ERROR );
        }
        return $rows;
    }
}
