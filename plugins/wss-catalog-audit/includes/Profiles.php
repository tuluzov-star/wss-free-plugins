<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;

final class Profiles {
    public const OPTION = 'wss_ca_rules';
    public const DEFAULTS = [ 'minimum'=>10, 'share'=>90, 'required'=>[], 'ignore'=>[] ];

    public static function prepare(): void {
        global $wpdb;
        $tail = ' ENGINE=InnoDB ' . $wpdb->get_charset_collate();
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}wss_ca_facts (
            pid bigint unsigned PRIMARY KEY, parent_id bigint unsigned NOT NULL,
            signature varchar(64) NOT NULL, facts longtext NOT NULL, mask int unsigned DEFAULT 0,
            details longtext NULL, KEY siblings(parent_id,signature,pid)) $tail" );
        Audit::check();
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}wss_ca_profiles (
            cid bigint unsigned PRIMARY KEY, profile longtext NOT NULL) $tail" );
        Audit::check();
    }

    private static function save( int $cid, array $data ): void {
        global $wpdb;
        $wpdb->replace( $wpdb->prefix . 'wss_ca_profiles', [ 'cid'=>$cid, 'profile'=>json_encode( $data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) ] );
        Audit::check();
    }

    public static function reset( ?array $rules ): void {
        global $wpdb;
        foreach ( [ 'wss_ca_profiles', 'wss_ca_facts' ] as $table ) {
            $wpdb->query( "DELETE FROM {$wpdb->prefix}$table" );
            Audit::check();
        }
        if ( null !== $rules ) {
            self::save( 0, $rules );
        }
    }

    public static function get( int $cid = 0, int $offset = 0 ): array {
        global $wpdb;
        $sql = "SELECT * FROM {$wpdb->prefix}wss_ca_profiles WHERE ";
        $sql .= $cid ? $wpdb->prepare( 'cid=%d', $cid ) : $wpdb->prepare( 'cid>0 ORDER BY cid LIMIT 7 OFFSET %d', $offset );
        $rows = $wpdb->get_results( $sql );
        Audit::check();
        $result = [];
        foreach ( $rows as $row ) {
            $result[ $row->cid ] = json_decode( $row->profile, true, 32, JSON_THROW_ON_ERROR );
        }
        return $result;
    }

    private static function message( array $issues ): string {
        $messages = [];
        foreach ( $issues as $bit => $lines ) {
            $messages[] = Characteristics::LABELS[ $bit ] . ' — ' . implode( ', ', array_unique( $lines ) );
        }
        return implode( ' | ', $messages );
    }

    public static function store( array $batch ): void {
        global $wpdb;
        $profiles = [];
        $facts = [];
        $rules = null;
        foreach ( $batch as $record ) {
            $data = $record['facts'];
            $facts[] = [
                'pid'=>$record['pid'], 'parent_id'=>$record['parent_id'],
                'signature'=>$record['parent_id'] ? hash( 'sha256', serialize( $data['choice'] ) ) : '',
                'mask'=>array_sum( array_keys( $data['issues'] ) ), 'details'=>self::message( $data['issues'] ),
                'facts'=>json_encode( $data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ),
            ];
            foreach ( $data['cats'] as $cid ) {
                if ( ! isset( $profiles[ $cid ] ) ) {
                    $profiles += self::get( $cid );
                    if ( ! isset( $profiles[ $cid ] ) ) {
                        if ( null === $rules ) {
                            $raw = $wpdb->get_var( "SELECT profile FROM {$wpdb->prefix}wss_ca_profiles WHERE cid=0" );
                            Audit::check();
                            $rules = json_decode( $raw, true, 32, JSON_THROW_ON_ERROR );
                        }
                        $name = $wpdb->get_var( $wpdb->prepare( "SELECT name FROM {$wpdb->terms} WHERE term_id=%d", $cid ) );
                        Audit::check();
                        $profiles[ $cid ] = [ 'name'=>$name ?: "#$cid", 'n'=>0, 'fields'=>[], 'rule'=>$rules[ $cid ] ?? self::DEFAULTS ];
                    }
                }
                $p = &$profiles[ $cid ];
                ++$p['n'];
                foreach ( $data['fields'] as $key => $field ) {
                    $p['fields'][ $key ] ??= [ 'label'=>$field['label'], 'n'=>0, 'units'=>[] ];
                    ++$p['fields'][ $key ]['n'];
                    $p['fields'][ $key ]['units'] += $field['units'];
                }
                unset( $p );
            }
        }
        Batch::put( $wpdb->prefix . 'wss_ca_facts', $facts );
        foreach ( $profiles as $cid => $profile ) {
            self::save( $cid, $profile );
        }
    }

    public static function evaluate( array &$s ): void {
        global $wpdb;
        $table = $wpdb->prefix . 'wss_ca_facts';
        // The covering siblings index also finds peers outside this packet.
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT a.*, IF(a.parent_id=0,NULL,(SELECT b.pid FROM $table b
             WHERE b.parent_id=a.parent_id AND b.signature=a.signature AND b.pid<>a.pid
             ORDER BY b.pid LIMIT 1)) AS peer FROM $table a
             WHERE a.pid>%d ORDER BY a.pid LIMIT %d", $s['cursor'], Batch::size( $s, 25 ) ) );
        Audit::check();
        $updates = $profiles = $parents = $groups = $choices = [];
        foreach ( $rows as $row ) {
            $row->data = json_decode( $row->facts, true, 32, JSON_THROW_ON_ERROR );
            unset( $row->facts );
            if ( $row->parent_id ) {
                $parents[ (int) $row->parent_id ] = [];
            } elseif ( $row->data['axes'] ) {
                $groups[] = (int) $row->pid;
            }
        }
        if ( $parents ) {
            $ids = implode( ',', array_keys( $parents ) );
            $items = $wpdb->get_results( "SELECT pid,facts FROM $table WHERE pid IN ($ids)" );
            Audit::check();
            foreach ( $items as $item ) {
                $parents[ $item->pid ] = json_decode( $item->facts, true, 32, JSON_THROW_ON_ERROR )['axes'];
            }
            unset( $items );
        }
        if ( count( $groups ) > 1 ) {
            // The extra row detects truncation. Large groups retain the bounded per-parent path.
            $ids = implode( ',', $groups );
            $items = $wpdb->get_results( "SELECT parent_id,facts FROM $table WHERE parent_id IN ($ids) LIMIT 514" );
            Audit::check();
            if ( count( $items ) < 514 ) {
                $choices = array_fill_keys( $groups, [] );
                foreach ( $items as $item ) {
                    $choices[ $item->parent_id ][] = json_decode( $item->facts, true, 32, JSON_THROW_ON_ERROR )['choice'];
                }
            }
            unset( $items );
        }
        foreach ( $rows as $row ) {
            $data = $row->data;
            foreach ( $data['cats'] as $cid ) {
                if ( ! isset( $profiles[ $cid ] ) ) {
                    $profiles += self::get( $cid );
                    $p = $profiles[ $cid ];
                    // Skip long tails of rare fields during the per-product comparisons.
                    $profiles[ $cid ]['relevant'] = array_filter( $p['fields'], static fn( $field ) =>
                        Characteristics::typical( $p, $field['n'] ) || count( $field['units'] ) > 1 );
                }
            }
            $issues = Characteristics::compare( $data, $profiles );
            if ( $row->parent_id && ! isset( $issues[512] ) ) {
                $parent = (int) $row->parent_id;
                $axes = $parents[ $parent ];
                if ( ! $axes || array_diff_key( $axes, $data['choice'] ) || array_diff_key( $data['choice'], $axes ) ) {
                    $issues[128][] = 'Набор полей отличается от родителя';
                }
                foreach ( $data['choice'] as $key => $value ) {
                    if ( '' !== $value && ! in_array( $value, $axes[ $key ] ?? [], true ) ) {
                        $issues[8][] = "$key — $value вне вариантов родителя";
                    }
                }
                $peer = $row->peer;
                if ( $peer ) {
                    $issues[256][] = "Совпадает с #$peer";
                }
            } elseif ( $data['axes'] ) {
                $options = $choices[ $row->pid ] ?? null;
                if ( null === $options ) {
                    $children = $wpdb->get_col( $wpdb->prepare( "SELECT facts FROM $table WHERE parent_id=%d LIMIT 513", $row->pid ) );
                    Audit::check();
                    $options = array_map( static fn( $raw ) => json_decode( $raw, true, 32, JSON_THROW_ON_ERROR )['choice'], $children );
                }
                $issues += Characteristics::coverage( $data['axes'], $options );
            }
            foreach ( $issues as $bit => $lines ) {
                ++$s['attrs']['counts'][ $bit ];
            }
            if ( $issues ) {
                ++$s['attrs']['flagged'];
                $mask = array_sum( array_keys( $issues ) );
                $message = self::message( $issues );
                if ( $message !== $row->details || $mask !== (int) $row->mask ) {
                    $updates[ $row->pid ] = [ $mask, $message ];
                }
            }
            ++$s['attrs']['checked'];
            $s['cursor'] = (int) $row->pid;
        }
        Batch::findings( $table, $updates );
        if ( count( $rows ) < Batch::size( $s, 25 ) ) {
            $s['phase'] = 'done';
            $s['finished'] = time();
        }
    }

    public static function page( int $after, int $bit = 0, int $cid = 0, int $limit = 51 ): array {
        global $wpdb;
        $from = Audit::report_scope( $cid, 'wss_ca_facts' );
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT a.pid,a.parent_id,a.details FROM $from WHERE a.pid>%d AND (a.mask & %d)<>0 ORDER BY a.pid LIMIT %d", $after, $bit ?: 1023, $limit ) );
        Audit::check();
        return $rows;
    }
}
