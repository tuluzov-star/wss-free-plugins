<?php
namespace WSS\CatalogAudit;

defined( 'ABSPATH' ) || exit;

final class Images {
    public const MISSING = 2048;
    public const ALT = 4096;
    public const SMALL = 8192;
    public const LARGE = 16384;
    public const FORMAT = 32768;
    public const GALLERY = 65536;
    public const COLOR = 131072;
    public const SHARED = 262144;
    public const UNKNOWN = 524288;
    public const BROKEN = 1048576;
    public const HASH_SKIP = 2097152;
    public const COPY = 4194304;
    public const TARGET = 512000;

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'wss_catalog_images';
    }

    private static function check(): void {
        global $wpdb;
        if ( $wpdb->last_error ) {
            throw new \RuntimeException( 'Ошибка таблицы изображений.' );
        }
    }

    public static function prepare(): void {
        global $wpdb;
        $table = self::table();
        $wpdb->query( "CREATE TABLE IF NOT EXISTS $table (
            aid bigint unsigned NOT NULL,
            pid bigint unsigned NOT NULL,
            root_id bigint unsigned NOT NULL,
            main_pic tinyint unsigned NOT NULL,
            flags int unsigned NOT NULL DEFAULT 0,
            bytes bigint unsigned NOT NULL DEFAULT 0,
            w int unsigned NOT NULL DEFAULT 0,
            h int unsigned NOT NULL DEFAULT 0,
            fmt varchar(20) NOT NULL DEFAULT '',
            file_key char(64) NOT NULL DEFAULT '',
            digest char(64) NOT NULL DEFAULT '',
            PRIMARY KEY (aid,pid),
            KEY product (pid,aid),
            KEY family (digest,root_id),
            KEY physical (digest,file_key)
        ) ENGINE=InnoDB " . $wpdb->get_charset_collate() );
        self::check();
    }

    public static function collect( \WC_Product $product, int &$mask ): array {
        $main = (int) $product->get_image_id( 'edit' );
        $ids = $main ? [ $main => 1 ] : [];
        if ( $product->is_type( 'variation' ) ) {
            if ( ! $main && ! $product->get_image_id() ) {
                $mask |= 32;
            } elseif ( ! $main ) {
                foreach ( $product->get_attributes( 'edit' ) as $key => $value ) {
                    $name = preg_replace( '/^pa_/', '', rawurldecode( (string) $key ) );
                    if ( '' !== trim( (string) $value ) &&
                        preg_match( '/^(color|colour|colors|colours|cvet|tsvet|цвет|расцветка)$/iu', $name ) ) {
                        $mask |= self::COLOR;
                        break;
                    }
                }
            }
        } else {
            foreach ( $product->get_gallery_image_ids( 'edit' ) as $id ) {
                if ( $id > 0 ) {
                    $ids[ (int) $id ] ??= 0;
                }
            }
            if ( count( $ids ) === (int) (bool) $main ) {
                $mask |= self::GALLERY;
            }
        }
        return $ids;
    }

    public static function enqueue( array $record, array $ids ): void {
        global $wpdb;
        foreach ( array_chunk( $ids, 100, true ) as $chunk ) {
            $values = [];
            foreach ( $chunk as $id => $main ) {
                $values[] = $wpdb->prepare( '(%d,%d,%d,%d)', $id, $record['pid'],
                    $record['parent_id'] ?: $record['pid'], $main );
            }
            $wpdb->query( 'INSERT INTO ' . self::table() . ' (aid,pid,root_id,main_pic) VALUES ' . implode( ',', $values ) );
            self::check();
        }
    }

    private static function inspect( int $id ): array {
        $post = get_post( $id );
        if ( ! $post || 'attachment' !== $post->post_type || 'trash' === $post->post_status ) {
            return [ 'flags' => self::MISSING ];
        }
        $flags = '' === trim( wp_strip_all_tags( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ) )
            ? self::ALT : 0;
        $raw = get_post_meta( $id, '_wp_attached_file', true );
        $base = wp_get_upload_dir()['basedir'] ?? '';
        if ( ! is_string( $raw ) || ! $raw || ! $base || str_contains( $raw, "\0" ) ||
            wp_is_stream( $raw ) || wp_is_stream( $base ) || preg_match( '~(^|/)\.\.(/|$)|^//~', str_replace( '\\', '/', $raw ) ) ) {
            return [ 'flags' => $flags | self::UNKNOWN ];
        }
        $base = realpath( $base );
        if ( ! $base ) {
            return [ 'flags' => $flags | self::UNKNOWN ];
        }
        $path = path_is_absolute( $raw ) ? $raw : $base . DIRECTORY_SEPARATOR . $raw;
        $file = realpath( $path );
        if ( ! $file || ! str_starts_with( $file, $base . DIRECTORY_SEPARATOR ) || ! is_file( $file ) || ! is_readable( $file ) ) {
            return [ 'flags' => $flags | self::UNKNOWN ];
        }
        $stat = @stat( $file );
        $info = @getimagesize( $file );
        if ( ! $stat || ! $info || empty( $info[0] ) || empty( $info[1] ) ) {
            $reason = in_array( $post->post_mime_type, [ 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ], true )
                ? self::BROKEN : self::UNKNOWN;
            return [ 'flags' => $flags | $reason ];
        }
        $bytes = (int) $stat['size'];
        $fmt = substr( (string) ( $info['mime'] ?? '' ), 6, 20 );
        $flags |= min( $info[0], $info[1] ) < 800 ? self::SMALL : 0;
        $flags |= $bytes > self::TARGET ? self::LARGE : 0;
        $flags |= in_array( $fmt, [ 'bmp', 'tiff' ], true ) ||
            ( $bytes > self::TARGET && in_array( $fmt, [ 'jpeg', 'png' ], true ) ) ? self::FORMAT : 0;
        $digest = $bytes <= 32 * MB_IN_BYTES ? @hash_file( 'sha256', $file ) : '';
        $flags |= $digest ? 0 : self::HASH_SKIP;
        $identity = $stat['ino'] && DIRECTORY_SEPARATOR === '/' ? $stat['dev'] . ':' . $stat['ino'] : $file;
        return [
            'flags' => $flags, 'w' => $info[0], 'h' => $info[1], 'bytes' => $bytes,
            'fmt' => $fmt, 'file_key' => hash( 'sha256', $identity ), 'digest' => $digest ?: '',
        ];
    }

    public static function batch( array &$s ): array {
        global $wpdb;
        $table = self::table();
        $ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT aid FROM $table WHERE aid>%d ORDER BY aid LIMIT %d", $s['cursor'], Batch::size( $s, 20 ) ) );
        self::check();
        $start = microtime( true );
        $records = [];
        foreach ( $ids as $id ) {
            $records[ $id ] = self::inspect( (int) $id );
            $s['cursor'] = (int) $id;
            $s['checked']++;
            if ( microtime( true ) - $start > 1.25 ) {
                break;
            }
        }
        if ( ! $ids ) {
            $s['phase'] = 'match';
            $s['cursor'] = 0;
        }
        return $records;
    }

    public static function store( array $batch ): void {
        global $wpdb;
        foreach ( $batch as $aid => $record ) {
            $wpdb->update( self::table(), $record, [ 'aid' => $aid ] );
            self::check();
        }
    }

    /** Fetch peer examples using the first and last indexed keys, including both sides. */
    public static function rows( array $pids ): array {
        global $wpdb;
        if ( ! $pids ) {
            return [];
        }
        $table = self::table();
        $list = implode( ',', array_map( 'intval', $pids ) );
        $sql = "SELECT m.*,
            IF(m.digest='',0,COALESCE(
                (SELECT b.root_id FROM $table b WHERE b.digest=m.digest AND b.root_id<m.root_id ORDER BY b.root_id LIMIT 1),
                (SELECT b.root_id FROM $table b WHERE b.digest=m.digest AND b.root_id>m.root_id ORDER BY b.root_id DESC LIMIT 1),0)) peer,
            IF(m.digest='',0,COALESCE(
                (SELECT b.aid FROM $table b WHERE b.digest=m.digest AND b.file_key<m.file_key ORDER BY b.file_key LIMIT 1),
                (SELECT b.aid FROM $table b WHERE b.digest=m.digest AND b.file_key>m.file_key ORDER BY b.file_key DESC LIMIT 1),0)) twin
            FROM $table m WHERE m.pid IN ($list) ORDER BY m.pid,m.main_pic DESC,m.aid";
        $items = $wpdb->get_results( $sql, ARRAY_A );
        self::check();
        $by_id = [];
        foreach ( $items as $item ) {
            $item['flags'] = (int) $item['flags'] | ( $item['peer'] ? self::SHARED : 0 ) | ( $item['twin'] ? self::COPY : 0 );
            $by_id[ $item['pid'] ][] = $item;
        }
        return $by_id;
    }

    /** One row per local file, then one per unique content group. */
    public static function storage(): array {
        global $wpdb;
        $table = self::table();
        $target = self::TARGET;
        $sql = "SELECT SUM(n) files,SUM(n*size_bytes) volume,SUM((n-1)*size_bytes) copies,
            SUM(excess) saving,SUM(n-1) duplicates
            FROM (SELECT content_key,COUNT(*) n,MAX(bytes) size_bytes,MAX(delta) excess
            FROM (SELECT file_key, MAX(IF(digest='',CONCAT('x',file_key),digest)) content_key,
                MAX(bytes) bytes,MAX(IF(fmt IN ('jpeg','png','webp','avif') AND bytes>$target,CAST(bytes AS SIGNED)-$target,0)) delta
                FROM $table WHERE file_key<>'' GROUP BY file_key) fileset GROUP BY content_key) contentset";
        $row = $wpdb->get_row( $sql, ARRAY_A );
        self::check();
        $row['unknown'] = $wpdb->get_var( "SELECT COUNT(DISTINCT aid) FROM $table WHERE file_key=''" );
        self::check();
        return array_map( 'intval', $row );
    }
}
