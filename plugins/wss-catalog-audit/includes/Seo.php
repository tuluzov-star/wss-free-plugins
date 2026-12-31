<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;

final class Seo {
    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'wss_ca_seo';
    }

    private static function check(): void {
        global $wpdb;
        if ( $wpdb->last_error ) {
            throw new \RuntimeException( 'Ошибка таблицы SEO.' );
        }
    }

    public static function prepare(): void {
        global $wpdb;
        $t = self::table();
        $wpdb->query( "CREATE TABLE IF NOT EXISTS $t (
          rid bigint unsigned NOT NULL, oid bigint unsigned NOT NULL, kind tinyint unsigned NOT NULL,
          flags int unsigned NOT NULL DEFAULT 0, links int unsigned NOT NULL DEFAULT 0,
          source varchar(120) NOT NULL, name text, url text, title text, descr text, canonical text,
          name_key varchar(64) NOT NULL DEFAULT '', title_key varchar(64) NOT NULL DEFAULT '', descr_key varchar(64) NOT NULL DEFAULT '',
          name_peer bigint unsigned NOT NULL DEFAULT 0, title_peer bigint unsigned NOT NULL DEFAULT 0,
          descr_peer bigint unsigned NOT NULL DEFAULT 0,
          PRIMARY KEY (rid), KEY objects (kind,oid), KEY names_key (name_key,rid),
          KEY titles_key (title_key,rid), KEY descriptions_key (descr_key,rid)
        ) ENGINE=InnoDB " . $wpdb->get_charset_collate() );
        self::check();
    }

    public static function start( array &$s ): void {
        global $wpdb;
        $info = $wpdb->get_row( "SELECT COUNT(*) n,MAX(term_id) hi FROM {$wpdb->term_taxonomy} WHERE taxonomy='product_cat'" );
        self::check();
        $s['phase'] = 'seo';
        $s['cursor'] = 0;
        $s['seo'] += [
            'total' => $s['seen'] - $s['variations'] + (int) $info->n,
            'hi' => (int) $info->hi, 'seen' => 0, 'matched' => 0, 'term' => false,
        ];
    }

    public static function scan( array &$s ): array {
        global $wpdb;
        $term = $s['seo']['term'];
        $sql = $term ? "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy='product_cat'
            AND term_id>%d AND term_id<=%d ORDER BY term_id LIMIT %d"
            : "SELECT pid FROM {$wpdb->prefix}wss_catalog_audit WHERE parent_id=0 AND pid>%d AND pid<=%d ORDER BY pid LIMIT %d";
        $ids = $wpdb->get_col( $wpdb->prepare( $sql, $s['cursor'], $term ? $s['seo']['hi'] : $s['hi'], $s['seo']['live'] ? 1 : Batch::size( $s, 25 ) ) );
        self::check();
        if ( ! $ids ) {
            if ( $term ) {
                $s['phase'] = 'seo_match';
            }
            $s['seo']['term'] = true;
            $s['cursor'] = 0;
            return [];
        }
        $rows = [];
        $start = microtime( true );
        if ( $term ) {
            update_termmeta_cache( $ids );
        } else {
            _prime_post_caches( $ids, true, true );
        }
        foreach ( $ids as $id ) {
            $id = (int) $id;
            try {
                $rows[] = SeoPage::inspect( $id, $term, $s['seo'] );
            } catch ( \Throwable $e ) {
                $rows[] = [ 'rid' => 2 * $id + (int) $term, 'oid' => $id, 'kind' => (int) $term,
                    'flags' => 1048576, 'source' => 'Ошибка чтения данных' ];
            }
            $s['seo']['seen']++;
            $s['cursor'] = $id;
            if ( microtime( true ) - $start > 1.25 ) {
                break;
            }
        }
        return $rows;
    }

    public static function store( array $rows ): void {
        global $wpdb;
        foreach ( $rows as &$record ) {
            foreach ( [ 'name', 'url', 'title', 'descr', 'canonical' ] as $field ) {
                if ( isset( $record[ $field ] ) && strlen( $record[ $field ] ) > 16000 ) {
                    $record[ $field ] = wp_check_invalid_utf8( substr( $record[ $field ], 0, 16000 ), true );
                }
            }
        }
        unset( $record );
        Batch::put( self::table(), $rows );
    }

    public static function match_batch( array &$s ): void {
        global $wpdb;
        $t = self::table();
        $fields = [ 'name' => 256, 'title' => 64, 'descr' => 128 ];
        $select = [];
        foreach ( $fields as $key => $flag ) {
            $column = $key . '_key';
            $select[] = "IF(a.$column='',0,(SELECT b.rid FROM $t b WHERE b.$column=a.$column
                AND b.rid<>a.rid ORDER BY b.rid LIMIT 1)) AS {$key}_peer";
        }
        $sql = 'SELECT a.rid,a.flags,' . implode( ',', $select ) . " FROM $t a WHERE a.rid>%d ORDER BY a.rid LIMIT %d";
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $s['cursor'], Batch::size( $s, 150 ) ), ARRAY_A );
        self::check();
        foreach ( $rows as $row ) {
            $rid = (int) $row['rid'];
            $update = [];
            $mask = (int) $row['flags'];
            foreach ( $fields as $key => $flag ) {
                if ( $row[ $key . '_peer' ] ) {
                    $mask |= $flag;
                    $update[ $key . '_peer' ] = (int) $row[ $key . '_peer' ];
                }
            }
            if ( $update ) {
                $wpdb->update( $t, $update + [ 'flags' => $mask ], [ 'rid' => $rid ] );
                self::check();
            }
            $s['seo']['matched']++;
            $s['cursor'] = $rid;
        }
        if ( count( $rows ) < Batch::size( $s, 150 ) ) {
            $s['phase'] = 'done';
            $s['finished'] = time();
        }
    }

    private static function scope( int $category, int $kind ): string {
        global $wpdb;
        $scope = self::table() . ' a WHERE 1=1';
        if ( $category ) {
            $scope .= $wpdb->prepare( " AND ((a.kind=1 AND a.oid=%d) OR (a.kind=0 AND EXISTS(
              SELECT 1 FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} t ON t.term_taxonomy_id=r.term_taxonomy_id
              WHERE r.object_id=a.oid AND t.term_id=%d AND t.taxonomy='product_cat')))", $category, $category );
        }
        if ( in_array( $kind, [ 0, 1 ], true ) ) {
            $scope .= $wpdb->prepare( ' AND a.kind=%d', $kind );
        }
        return $scope;
    }

    public static function summary( int $category = 0, int $kind = -1 ): array {
        global $wpdb;
        $rows = $wpdb->get_results( 'SELECT a.flags,COUNT(*) n FROM ' . self::scope( $category, $kind ) . ' GROUP BY a.flags' );
        self::check();
        $counts = array_fill_keys( array_keys( SeoPage::RULES ), 0 );
        $total = $clean = $unknown = 0;
        foreach ( $rows as $row ) {
            $mask = (int) $row->flags;
            $total += $row->n;
            $clean += $mask ? 0 : $row->n;
            $unknown += ( $mask & 1048576 ) ? $row->n : 0;
            foreach ( $counts as $bit => $n ) {
                if ( $mask & $bit ) {
                    $counts[ $bit ] += $row->n;
                }
            }
        }
        arsort( $counts );
        return compact( 'total', 'clean', 'unknown', 'counts' );
    }

    public static function page( int $category, int $kind, int $issue, int $after, int $limit = 51 ): array {
        global $wpdb;
        $scope = self::scope( $category, $kind );
        if ( $issue ) {
            $scope .= $wpdb->prepare( ' AND (a.flags & %d)<>0', $issue );
        }
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT a.* FROM $scope AND a.rid>%d ORDER BY a.rid LIMIT %d", $after, $limit ), ARRAY_A );
        self::check();
        return $rows;
    }

    public static function messages( array $row ): array {
        $items = [];
        foreach ( SeoPage::RULES as $flag => [ $label ] ) {
            if ( ! ( $row['flags'] & $flag ) ) {
                continue;
            }
            $peer = (int) match ( $flag ) {
                256 => $row['name_peer'], 64 => $row['title_peer'], 128 => $row['descr_peer'], default => 0,
            };
            $items[] = $label . ( $peer ? ( $peer % 2 ? ' · категория #' : ' · товар #' ) . intdiv( $peer, 2 ) : '' );
        }
        return $items;
    }
}
