<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;

final class Library {
    public const DEFAULTS = [ 'kib' => 100, 'pixels' => 800, 'quality' => 82, 'trial' => 1 ];
    public const FILTERS = [
        'all' => 'Все файлы', 'ok' => 'Пробы WebP', 'benefit' => 'Есть экономия', 'unused' => 'Без найденных связей',
        'obsolete' => 'Старые размеры', 'backup' => 'Оригиналы и резервные', 'similar' => 'Похожие',
        'low' => 'Малое разрешение', 'missing' => 'Недоступные', 'skip' => 'Без пробы',
    ];

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'wss_ca_library';
    }

    private static function check(): void {
        global $wpdb;
        if ( $wpdb->last_error ) {
            throw new \RuntimeException( 'Ошибка таблицы аудита медиатеки.' );
        }
    }

    private static function prepare(): void {
        global $wpdb;
        $t = self::table();
        $wpdb->query( "CREATE TABLE IF NOT EXISTS $t (
          aid bigint unsigned NOT NULL, fkey char(64) NOT NULL DEFAULT '',
          filename varchar(255) NOT NULL DEFAULT '', name_key char(64) NOT NULL DEFAULT '', kind tinyint unsigned NOT NULL DEFAULT 0,
          linked tinyint unsigned NOT NULL DEFAULT 0, bytes bigint unsigned NOT NULL DEFAULT 0,
          encoded bigint unsigned NOT NULL DEFAULT 0, reason varchar(16) NOT NULL DEFAULT '',
          low_res tinyint unsigned NOT NULL DEFAULT 0, fmt varchar(20) NOT NULL DEFAULT '',
          w int unsigned NOT NULL DEFAULT 0, h int unsigned NOT NULL DEFAULT 0,
          digest char(64) NOT NULL DEFAULT '', peer bigint unsigned NOT NULL DEFAULT 0,
          band0 int NOT NULL DEFAULT -1, band1 int NOT NULL DEFAULT -1,
          band2 int NOT NULL DEFAULT -1, band3 int NOT NULL DEFAULT -1,
          red int NOT NULL DEFAULT 0, green int NOT NULL DEFAULT 0, blue int NOT NULL DEFAULT 0,
          checkpoint text NULL, PRIMARY KEY (aid,fkey), KEY physical (fkey,kind),
          KEY names_lookup (name_key), KEY heavy (bytes,aid),
          KEY b0 (band0,aid), KEY b1 (band1,aid), KEY b2 (band2,aid), KEY b3 (band3,aid)
        ) ENGINE=InnoDB " . $wpdb->get_charset_collate() );
        self::check();
    }

    public static function state(): array {
        global $wpdb;
        $t = self::table();
        $idle = [ 'phase' => 'idle', 'token' => '' ];
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) !== $t ) {
            self::check();
            return $idle;
        }
        $json = $wpdb->get_var( "SELECT checkpoint FROM $t WHERE aid=0" );
        self::check();
        return $json ? json_decode( $json, true, 16, JSON_THROW_ON_ERROR ) : $idle;
    }

    private static function settings( array $input ): array {
        $out = [];
        foreach ( [ 'kib' => [ 1, 12288 ], 'pixels' => [ 100, 8000 ], 'quality' => [ 40, 95 ], 'trial' => [ 0, 1 ] ] as $key => [ $min, $max ] ) {
            $value = filter_var( $input[ $key ] ?? self::DEFAULTS[ $key ], FILTER_VALIDATE_INT );
            if ( false === $value || $value < $min || $value > $max ) {
                throw new \RuntimeException( 'Проверьте параметры пробы и диапазоны значений.' );
            }
            $out[ $key ] = $value;
        }
        return $out;
    }

    public static function run( string $op, string $token, array $input = [] ): array {
        return Audit::locked( static function () use ( $op, $token, $input ) {
            global $wpdb;
            $t = self::table();
            $s = self::state();
            if ( $s['token'] !== $token ) {
                throw new \RuntimeException( 'Медиатека уже проверяется в другой вкладке. Обновите страницу.' );
            }
            $batch = [];
            $phase = $s['phase'];
            if ( 'start' === $op || 'clear' === $op ) {
                self::prepare();
                $s = [ 'phase' => 'idle' ];
                if ( 'start' === $op ) {
                    $scope = self::scope();
                    $stats = $wpdb->get_row( "SELECT COUNT(*) n,MAX(ID) hi FROM {$wpdb->posts} WHERE $scope" );
                    self::check();
                    $s = [
                        'phase' => 'library', 'cursor' => 0, 'seen' => 0, 'total' => (int) $stats->n,
                        'hi' => (int) $stats->hi, 'settings' => self::settings( $input ),
                        'started' => time(), 'registered' => array_keys( wp_get_registered_image_subsizes() ),
                    ];
                }
            } elseif ( 'step' === $op && 'library' === $phase ) {
                $batch = self::inventory( $s );
            } elseif ( 'step' === $op && 'links' === $phase ) {
                $batch = self::references( $s );
            } else {
                throw new \RuntimeException( 'Нет активной проверки медиатеки.' );
            }
            $wpdb->query( 'START TRANSACTION' );
            self::check();
            try {
                if ( 'step' !== $op ) {
                    $wpdb->query( "DELETE FROM $t" );
                    self::check();
                } elseif ( 'library' === $phase ) {
                    foreach ( $batch as $row ) {
                        if ( ! empty( $row['digest'] ) ) {
                            $row['peer'] = self::peer( $row );
                        }
                        $wpdb->replace( $t, $row );
                        self::check();
                    }
                } else {
                    self::mark( $batch );
                }
                $s['token'] = wp_generate_uuid4();
                $wpdb->replace( $t, [ 'aid' => 0, 'checkpoint' => wp_json_encode( $s ) ] );
                self::check();
                $wpdb->query( 'COMMIT' );
                self::check();
            } catch ( \Throwable $e ) {
                $wpdb->query( 'ROLLBACK' );
                throw $e;
            }
            return $s;
        } );
    }

    private static function scope(): string {
        return "post_type='attachment' AND post_mime_type LIKE 'image/%' AND post_status NOT IN ('trash','auto-draft')";
    }

    private static function inventory( array &$s ): array {
        global $wpdb;
        $start = microtime( true );
        $range = $wpdb->prepare( ' AND ID>%d AND ID<=%d ORDER BY ID LIMIT 8', $s['cursor'], $s['hi'] );
        $items = $wpdb->get_results( "SELECT ID,post_parent FROM {$wpdb->posts} WHERE " . self::scope() . $range );
        self::check();
        $out = [];
        if ( $items ) {
            update_meta_cache( 'post', array_column( $items, 'ID' ) );
        }
        foreach ( $items as $item ) {
            $id = (int) $item->ID;
            foreach ( self::files( $id, $s ) as $file ) {
                $out[] = [ 'aid' => $id, 'linked' => (int) (bool) $item->post_parent ] + $file;
            }
            $s['seen']++;
            $s['cursor'] = $id;
            if ( microtime( true ) - $start > 1.2 ) {
                break;
            }
        }
        if ( ! $items ) {
            $s['phase'] = 'links';
            $s['cursor'] = 0;
            $s['max_id'] = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );
            self::check();
        }
        return $out;
    }

    /** File kind precedence: active, backup, registered size, obsolete size. */
    private static function files( int $id, array $s ): array {
        $raw = get_post_meta( $id, '_wp_attached_file', true );
        $base = wp_get_upload_dir()['basedir'] ?? '';
        $missing = [ [ 'fkey' => 'missing' . $id, 'reason' => 'missing' ] ];
        if ( ! is_string( $raw ) || ! $raw || ! $base || wp_is_stream( $base ) || wp_is_stream( $raw )
            || str_contains( $raw, "\0" ) || preg_match( '~(^|/)\.\.(/|$)|^//~', str_replace( '\\', '/', $raw ) ) ) {
            return $missing;
        }
        $base = realpath( $base );
        if ( ! $base ) {
            return $missing;
        }
        $path = path_is_absolute( $raw ) ? $raw : $base . DIRECTORY_SEPARATOR . $raw;
        $meta = get_post_meta( $id, '_wp_attachment_metadata', true );
        $backup = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
        $entries = [ [ basename( $path ), 0 ] ];
        if ( isset( $meta['original_image'] ) ) {
            $entries[] = [ $meta['original_image'], 1 ];
        }
        foreach ( (array) $backup as $file ) {
            $entries[] = [ $file['file'] ?? '', 1 ];
        }
        foreach ( (array) ( $meta['sizes'] ?? [] ) as $name => $file ) {
            $entries[] = [ $file['file'] ?? '', in_array( $name, $s['registered'], true ) ? 2 : 3 ];
        }
        $files = [];
        foreach ( $entries as [ $name, $kind ] ) {
            if ( ! is_string( $name ) || ! $name || strpbrk( $name, "/\\\0" ) !== false ) {
                continue;
            }
            $file = realpath( dirname( $path ) . DIRECTORY_SEPARATOR . $name );
            if ( ! $file || ! str_starts_with( $file, $base . DIRECTORY_SEPARATOR ) || ! is_file( $file ) || ! is_readable( $file ) ) {
                if ( ! $kind ) {
                    $files[] = $missing[0];
                }
                continue;
            }
            $stat = @stat( $file );
            if ( ! $stat ) {
                continue;
            }
            $identity = $stat['ino'] && DIRECTORY_SEPARATOR === '/' ? $stat['dev'] . ':' . $stat['ino'] : $file;
            $key = hash( 'sha256', $identity );
            if ( isset( $files[ $key ] ) && $files[ $key ]['kind'] <= $kind ) {
                continue;
            }
            $files[ $key ] = [
                'fkey' => $key, 'kind' => $kind, 'bytes' => $stat['size'],
                'filename' => sanitize_file_name( $name ), 'name_key' => hash( 'sha256', strtolower( $name ) ),
            ] + ( $kind ? [ 'reason' => 'child' ] : Trial::measure( $file, $s['settings'] ) );
        }
        return $files ?: $missing;
    }

    private static function peer( array $row ): int {
        global $wpdb;
        $t = self::table();
        $distance = [];
        $bands = [];
        for ( $i = 0; $i < 4; $i++ ) {
            $value = (int) $row[ 'band' . $i ];
            $distance[] = "BIT_COUNT(band$i ^ $value)";
            $bands[] = "band$i=$value";
        }
        $sql = "SELECT aid FROM $t WHERE (" . implode( ' OR ', $bands ) . ') AND ' . implode( '+', $distance ) .
            ' <= 3 AND digest<>%s AND ABS(red-%d)<=12 AND ABS(green-%d)<=12 AND ABS(blue-%d)<=12
            AND ABS(w/h-%f)<0.06 ORDER BY aid LIMIT 1';
        $peer = $wpdb->get_var( $wpdb->prepare( $sql, $row['digest'], $row['red'], $row['green'], $row['blue'], $row['w'] / $row['h'] ) );
        self::check();
        return (int) $peer;
    }

    private static function references( array &$s ): array {
        global $wpdb;
        $posts = $wpdb->get_results( $wpdb->prepare( "SELECT ID,LEFT(post_content,262144) AS post_content FROM {$wpdb->posts}
            WHERE ID>%d AND ID<=%d AND post_type NOT IN ('attachment','revision') AND post_status<>'trash'
            ORDER BY ID LIMIT 50", $s['cursor'], $s['max_id'] ) );
        self::check();
        $ids = $names = [];
        if ( ! $posts ) {
            $s['phase'] = 'done';
            $s['finished'] = time();
            $s['summary'] = self::summary();
            return [ [ (int) get_option( 'site_icon' ), (int) get_theme_mod( 'custom_logo' ) ], [], true ];
        }
        $post_ids = implode( ',', array_map( 'intval', array_column( $posts, 'ID' ) ) );
        $meta = $wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id IN ($post_ids)
            AND meta_key IN ('_thumbnail_id','_product_image_gallery','_variation_image_gallery','_product_video_gallery')" );
        self::check();
        foreach ( $meta as $value ) {
            foreach ( explode( ',', $value ) as $id ) {
                $ids[] = (int) $id;
            }
        }
        foreach ( $posts as $post ) {
            $s['cursor'] = (int) $post->ID;
            if ( strlen( $post->post_content ) >= 262144 ) {
                $s['long_posts'] = ( $s['long_posts'] ?? 0 ) + 1;
            }
            preg_match_all( '~(?:wp-image-|"id"\s*:\s*|attachment_)(\d+)~i', $post->post_content, $match );
            array_push( $ids, ...$match[1] );
            preg_match_all( '~\bids=["\x27]([0-9, ]+)~i', $post->post_content, $match );
            foreach ( $match[1] as $set ) {
                array_push( $ids, ...explode( ',', $set ) );
            }
            preg_match_all( '~[^/\\\\\s"\'<>?]+?\.(?:jpe?g|png|webp|gif|avif|bmp|tiff?)\b~i', $post->post_content, $match );
            foreach ( $match[0] as $name ) {
                $names[] = hash( 'sha256', strtolower( rawurldecode( $name ) ) );
            }
        }
        return [ $ids, $names, false ];
    }

    private static function mark( array $batch ): void {
        global $wpdb;
        $t = self::table();
        if ( ! empty( $batch[2] ) ) {
            $wpdb->query( "UPDATE $t a JOIN {$wpdb->termmeta} m ON m.meta_key='thumbnail_id'
                AND a.aid=CAST(m.meta_value AS UNSIGNED) SET a.linked=1 WHERE a.aid>0" );
            self::check();
        }
        foreach ( array_chunk( array_unique( array_filter( array_map( 'absint', $batch[0] ) ) ), 400 ) as $chunk ) {
            $wpdb->query( "UPDATE $t SET linked=1 WHERE aid IN (" . implode( ',', $chunk ) . ')' );
            self::check();
        }
        foreach ( array_chunk( array_unique( $batch[1] ), 200 ) as $chunk ) {
            $in = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
            $wpdb->query( $wpdb->prepare( "UPDATE $t a JOIN $t b ON a.aid=b.aid SET a.linked=1 WHERE b.name_key IN ($in)", ...$chunk ) );
            self::check();
        }
    }

    private static function summary(): array {
        global $wpdb;
        $t = self::table();
        $row = $wpdb->get_row( "SELECT COUNT(*) files,SUM(n) volume,SUM(IF(k=0,n,0)) active,
            SUM(IF(k=1,n,0)) backup,SUM(IF(k=2,n,0)) thumbs,SUM(IF(k=3,n,0)) obsolete,
            SUM(e>0) tested,SUM(e>0 AND e<n) smaller,SUM(IF(e>0,n,0)) source,SUM(e) output_bytes,
            SUM(IF(e>0 AND e<n,n-e,0)) saving FROM
            (SELECT MIN(kind) k,MAX(bytes) n,MAX(encoded) e FROM $t
            WHERE aid>0 AND reason<>'missing' GROUP BY fkey) unique_files", ARRAY_A );
        self::check();
        return array_map( 'intval', $row );
    }

    public static function page( string $filter, int $offset ): array {
        global $wpdb;
        $t = self::table();
        $where = match ( $filter ) {
            'unused' => "kind=0 AND linked=0 AND reason<>'missing' AND NOT EXISTS
                (SELECT 1 FROM $t b WHERE b.fkey=a.fkey AND b.linked=1)",
            'obsolete' => 'kind=3', 'backup' => 'kind=1', 'similar' => 'peer>0',
            'low' => 'low_res=1', 'missing' => "reason='missing'",
            'skip' => "kind=0 AND reason<>'ok'",
            'benefit' => 'encoded>0 AND encoded<bytes',
            'ok' => "reason='ok'", default => '1=1',
        };
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT aid,filename,kind,reason,bytes,w,h,encoded,peer,fmt,low_res
            FROM $t a WHERE aid>0 AND $where ORDER BY bytes DESC,aid,fkey LIMIT 51 OFFSET %d", $offset ), ARRAY_A );
        self::check();
        return $rows;
    }
}
