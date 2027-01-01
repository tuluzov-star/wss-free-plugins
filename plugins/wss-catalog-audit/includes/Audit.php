<?php
namespace WSS\CatalogAudit;

defined( 'ABSPATH' ) || exit;

final class Audit {
    private static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'wss_catalog_audit';
    }

    public static function install( bool $network = false ): void {
        if ( $network ) {
            wp_die( 'Активируйте WSS Catalog Audit отдельно на каждом сайте сети.' );
        }
        global $wpdb;
        $table = self::table();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( "CREATE TABLE $table (
            pid bigint(20) unsigned NOT NULL,
            parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
            mask int unsigned NOT NULL DEFAULT 0,
            sku_key char(64) NOT NULL DEFAULT '',
            body_key char(64) NOT NULL DEFAULT '',
            sku_peer bigint(20) unsigned NOT NULL DEFAULT 0,
            body_peer bigint(20) unsigned NOT NULL DEFAULT 0,
            checkpoint text NULL,
            PRIMARY KEY  (pid),
            KEY sku_lookup (sku_key,pid),
            KEY body_lookup (body_key,pid)
        ) ENGINE=InnoDB " . $wpdb->get_charset_collate() . ';' );
        if ( $wpdb->last_error ) {
            wp_die( 'Не удалось создать таблицу отчёта WSS.' );
        }
    }

    public static function check(): void {
        global $wpdb;
        if ( $wpdb->last_error ) {
            throw new \RuntimeException( 'Ошибка базы данных. Проверьте таблицу отчёта и повторите шаг.' );
        }
    }

    public static function atomic( callable $write ): void {
        global $wpdb;
        $wpdb->query( 'START TRANSACTION' );
        self::check();
        try {
            $write();
            $wpdb->query( 'COMMIT' );
            self::check();
        } catch ( \Throwable $e ) {
            $wpdb->query( 'ROLLBACK' );
            throw $e;
        }
    }

    public static function state(): array {
        global $wpdb;
        $raw = $wpdb->get_var( 'SELECT checkpoint FROM ' . self::table() . ' WHERE pid=0' );
        self::check();
        return $raw ? json_decode( $raw, true, 16, JSON_THROW_ON_ERROR ) : [ 'phase' => 'idle', 'token' => '' ];
    }

    /** Serialize all writers. A closed connection automatically releases the MySQL lock. */
    public static function locked( callable $work, int $wait = 0 ): mixed {
        global $wpdb;
        $lock = 'wssca_' . md5( DB_NAME . self::table() );
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,%d)', $lock, $wait ) ) ) {
            throw new \RuntimeException( 'Отчёт занят или база не поддерживает блокировку. Повторите позже.' );
        }
        try {
            return $work();
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }

    private static function save( array $state ): void {
        global $wpdb;
        $wpdb->replace( self::table(), [ 'pid' => 0, 'checkpoint' => wp_json_encode( $state ) ] );
        self::check();
    }

    /** Published products and enabled variations of published products. */
    private static function scope(): string {
        global $wpdb;
        return "FROM {$wpdb->posts} p WHERE p.post_status='publish'
            AND (p.post_type='product' OR (p.post_type='product_variation' AND EXISTS
            (SELECT 1 FROM {$wpdb->posts} parent WHERE parent.ID=p.post_parent
             AND parent.post_type='product' AND parent.post_status='publish')))";
    }

    public static function worker( string $expected, string $job, int $owner, string $error = '', ?array $observed = null ): array {
        return self::locked( static function () use ( $expected, $job, $owner, $error, $observed ) {
            $s = self::state();
            // The watchdog may be looking at a previous step of the same job.
            if ( null !== $observed && ( $s !== $observed || time() - ( $s['updated'] ?? $s['started'] ) <= 900 ) ) {
                return $s;
            }
            $current = $s['job'] ?? '';
            if ( ! $expected || in_array( $s['phase'], [ 'idle','done' ], true ) ||
                ( $job ? ( $current || $s['token'] !== $expected || ! empty( $s['seo']['live'] ) ) : $current !== $expected ) ) {
                throw new \RuntimeException( 'Проверка уже изменилась.' );
            }
            $s['job'] = $job;
            $s['owner'] = $owner;
            $s['token'] = wp_generate_uuid4();
            $s['error'] = $error;
            self::save( $s );
            return $s;
        }, 3 );
    }

    public static function run( string $action, string $token, bool $live = false, bool $incremental = false, string $worker = '', int $owner = 0 ): array {
        $result = self::locked( static function () use ( $action, $token, $live, $incremental, $worker, $owner ) {
            global $wpdb;
            $s = self::state();
            if ( $s['token'] !== $token ) {
                throw new \RuntimeException( 'Другая вкладка обновила проверку. Перезагрузите страницу.' );
            }
            if ( ! empty( $s['job'] ) && ( 'step' !== $action || $worker !== $s['job'] ) ) {
                throw new \RuntimeException( 'Сначала приостановите фоновую проверку.' );
            }
            if ( 'start' === $action && $worker && ! in_array( $s['phase'], [ 'idle','done' ], true ) ) {
                throw new \RuntimeException( 'Проверка уже начата.' );
            }
            if ( 'start' === $action || 'clear' === $action ) {
                $next = [ 'phase' => 'idle', 'token' => wp_generate_uuid4() ];
                if ( 'start' === $action ) {
                    $stats = $wpdb->get_row( 'SELECT COUNT(*) AS n, MAX(p.ID) AS hi ' . self::scope() );
                    self::check();
                    $next['phase'] = 'scan';
                    $next['checked'] = 0;
                    $next['job'] = $worker;
                    $next['owner'] = $owner;
                    $next['incremental'] = $incremental;
                    $next['reused'] = 0;
                    $next['timing'] = [];
                    $next['seo'] = [ 'provider' => SeoPage::provider(), 'live' => $live ];
                    $next += [
                        'total' => (int) $stats->n, 'hi' => (int) $stats->hi,
                        'seen' => 0, 'matched' => 0, 'cursor' => 0, 'variations' => 0,
                        'flagged' => 0, 'counts' => array_fill_keys( array_keys( Rules::labels() ), 0 ),
                        'rating_method' => 2, 'started' => time(), 'error' => '',
                    ];
                }
                if ( 'start' === $action || isset( $s['checked'] ) ) {
                    Images::prepare();
                    $next['media'] = true;
                }
                $with_seo = isset( $next['seo'] ) || isset( $s['seo'] );
                if ( $with_seo ) {
                    Seo::prepare();
                }
                History::prepare();
                Batch::prepare();
                Profiles::prepare();
                ContentReport::prepare();
                $rules = null;
                if ( 'start' === $action ) {
                    $rules = get_option( Profiles::OPTION, [] );
                    $next['rules_hash'] = hash( 'sha256', serialize( $rules ) );
                    $next['content'] = [ 'checked'=>0, 'flagged'=>0, 'counts'=>array_fill_keys( array_keys( Content::LABELS ), 0 ) ];
                    $next['attrs'] = [ 'checked'=>0, 'flagged'=>0, 'counts'=>array_fill_keys( array_keys( Characteristics::LABELS ), 0 ) ];
                }
                self::atomic( static function () use ( $wpdb, $next, $with_seo, $rules, $s ) {
                    if ( 'history' === $s['phase'] ) {
                        History::remove( $s['history']['id'] );
                    }
                    if ( empty( $next['incremental'] ) ) {
                        $wpdb->query( "DELETE FROM {$wpdb->prefix}wss_ca_cache" );
                        self::check();
                    }
                    Profiles::reset( $rules );
                    ContentReport::reset();
                    if ( $with_seo ) {
                        $wpdb->query( 'DELETE FROM ' . Seo::table() );
                        self::check();
                    }
                    if ( ! empty( $next['media'] ) ) {
                        $wpdb->query( 'DELETE FROM ' . Images::table() );
                        self::check();
                    }
                    $wpdb->query( 'DELETE FROM ' . self::table() );
                    self::check();
                    self::save( $next );
                } );
                return $next;
            }
            if ( 'step' !== $action || ! in_array( $s['phase'], [ 'scan', 'images', 'match', 'seo', 'seo_match', 'attributes', 'content', 'history' ], true ) ) {
                throw new \RuntimeException( 'Нет активной проверки.' );
            }
            $started_at = microtime( true );
            $queries = $wpdb->num_queries;
            $old = $s;
            try {
                // Run third-party product getters outside the transaction.
                $phase = $s['phase'];
                $batch = match ( $phase ) {
                    'scan' => self::scan( $s ),
                    'images' => Images::batch( $s ),
                    'seo' => Seo::scan( $s ),
                    default => null,
                };
                if ( 'images' === $phase && 'match' === $s['phase'] ) {
                    $s['storage'] = Images::storage();
                }
                self::atomic( static function () use ( $wpdb, $batch, &$s, $phase, $started_at, $queries ) {
                    if ( 'seo' === $phase ) {
                        Seo::store( $batch );
                    } elseif ( 'seo_match' === $phase ) {
                        Seo::match_batch( $s );
                        if ( isset( $s['attrs'] ) && 'done' === $s['phase'] ) {
                            $s['phase'] = 'attributes';
                            $s['cursor'] = 0;
                            unset( $s['finished'] );
                        }
                    } elseif ( 'attributes' === $phase ) {
                        Profiles::evaluate( $s );
                        if ( isset( $s['content'] ) && 'done' === $s['phase'] ) {
                            $s['phase'] = 'content';
                            $s['cursor'] = 0;
                            unset( $s['finished'] );
                        }
                    } elseif ( 'content' === $phase ) {
                        ContentReport::evaluate( $s );
                        if ( 'done' === $s['phase'] && isset( $s['rules_hash'] ) ) {
                            History::begin( $s );
                        }
                    } elseif ( 'history' === $phase ) {
                        History::step( $s );
                    } elseif ( 'images' === $phase ) {
                        Images::store( $batch );
                    } elseif ( null === $batch ) {
                        self::match_batch( $s );
                    } else {
                        if ( isset( $s['attrs'] ) ) {
                            Profiles::store( $batch );
                        }
                        if ( isset( $s['content'] ) ) {
                            ContentReport::store( $batch );
                        }
                        if ( isset( $s['incremental'] ) ) {
                            Batch::cache( $batch );
                            if ( $s['incremental'] && ! $batch && 'scan' !== $s['phase'] ) {
                                $wpdb->query( "DELETE c FROM {$wpdb->prefix}wss_ca_cache c
                                    LEFT JOIN {$wpdb->prefix}wss_catalog_audit a ON a.pid=c.pid WHERE a.pid IS NULL" );
                                self::check();
                            }
                        }
                        $records = [];
                        foreach ( $batch as $record ) {
                            unset( $record['facts'], $record['content'], $record['fingerprint'] );
                            $images = $record['images'];
                            unset( $record['images'] );
                            if ( $images ) {
                                Images::enqueue( $record, $images );
                            }
                            $records[] = $record;
                        }
                        Batch::put( self::table(), $records );
                    }
                    Batch::measure( $s, $phase, $started_at, $queries );
                    $s['updated'] = time();
                    if ( 'done' === $s['phase'] ) {
                        unset( $s['job'], $s['owner'] );
                    }
                    $s['token'] = wp_generate_uuid4();
                    $s['error'] = '';
                    self::save( $s );
                } );
            } catch ( \Throwable $e ) {
                $old['error'] = 'Пакет прерван. Можно продолжить с сохранённой позиции.';
                self::save( $old );
                throw new \RuntimeException( $old['error'] );
            }
            return $s;
        } );
        if ( 'step' === $action && 'done' === $result['phase'] && isset( $result['history'] ) ) {
            try {
                HistoryControl::notify( $result['history']['id'] );
            } catch ( \Throwable $e ) {
                error_log( 'WSS Catalog Audit: history notification failed.' );
            }
        }
        return $result;
    }

    private static function scan( array &$s ): array {
        global $wpdb;
        $batch = [];
        $started = microtime( true );
        $sql = "SELECT p.ID,p.post_type,p.post_parent,
            EXISTS(SELECT 1 FROM {$wpdb->posts} v WHERE v.post_parent=p.ID
            AND v.post_type='product_variation' AND v.post_status='publish') AS children "
            . self::scope() . ' AND p.ID>%d AND p.ID<=%d ORDER BY p.ID LIMIT %d';
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $s['cursor'], $s['hi'], Batch::size( $s, 25 ) ) );
        self::check();
        if ( ! $rows ) {
            $s['phase'] = 'match';
            if ( isset( $s['checked'] ) ) {
                $s['attachments'] = (int) $wpdb->get_var( 'SELECT COUNT(DISTINCT aid) FROM ' . Images::table() );
                self::check();
                $s['phase'] = 'images';
            }
            $s['cursor'] = 0;
            return [];
        }
        $ids = array_map( 'intval', array_column( $rows, 'ID' ) );
        _prime_post_caches( $ids, true, true );
        $cache = ! empty( $s['incremental'] ) ? Batch::cached( $ids ) : [];
        foreach ( $rows as $row ) {
            $id = (int) $row->ID;
            $variation = 'product_variation' === $row->post_type;
            $hash = ! $variation && ! $row->children && isset( $s['incremental'] ) ? Batch::fingerprint( $id ) : '';
            if ( $hash && ( $cache[ $id ]->fingerprint ?? null ) === $hash ) {
                $cached = Batch::decode( $cache[ $id ]->payload );
                if ( is_array( $cached ) && ( $cached['pid'] ?? 0 ) === $id ) {
                    $batch[] = $cached;
                    $s['cursor'] = $id;
                    ++$s['seen'];
                    ++$s['reused'];
                    if ( Batch::low() || microtime( true ) - $started > 1.5 ) {
                        break;
                    }
                    continue;
                }
            }
            $images = [];
            $product = null;
            try {
                $product = wc_get_product( $id );
                $values = $product ? Rules::inspect( $product, (bool) $row->children ) : [ Rules::FAILED, '', '' ];
                if ( $product && isset( $s['checked'] ) ) {
                    $images = Images::collect( $product, $values[0] );
                }
            } catch ( \Throwable $e ) {
                $values = [ Rules::FAILED, '', '' ];
            }
            $facts = $content = $content_values = [];
            if ( isset( $s['attrs'] ) ) {
                try {
                    $facts = Characteristics::capture( $product, $content_values );
                } catch ( \Throwable $e ) {
                    $facts = [ 'issues'=>[ 512=>[ 'Не удалось прочитать характеристики' ] ], 'fields'=>[], 'cats'=>[], 'choice'=>[], 'axes'=>[] ];
                }
            }
            if ( ! $variation && isset( $s['content'] ) && ! isset( $facts['issues'][512] ) ) {
                try {
                    $content = Content::capture( $product, $content_values );
                } catch ( \Throwable $e ) {
                    $content = [];
                }
            }
            // Replaying an interrupted batch overwrites the same keys. Count only on pass two.
            $batch[] = [
                'pid' => $id, 'parent_id' => $variation ? (int) $row->post_parent : 0,
                'fingerprint' => $hash && $content && $product instanceof \WC_Product_Simple && ! ( $values[0] & Rules::FAILED ) ? $hash : '',
                'content' => $content, 'facts' => $facts, 'images' => $images, 'mask' => $values[0], 'sku_key' => $values[1], 'body_key' => $values[2],
            ];
            $s['cursor'] = $id;
            $s['seen']++;
            $s['variations'] += (int) $variation;
            if ( Batch::low() || microtime( true ) - $started > 1.5 ) {
                break;
            }
        }
        return $batch;
    }

    private static function match_batch( array &$s ): void {
        global $wpdb;
        $table = self::table();
        $sql = "SELECT a.pid,a.mask,
          IF(a.sku_key='',0,(SELECT b.pid FROM $table b WHERE b.sku_key=a.sku_key
            AND b.pid<>a.pid ORDER BY b.pid LIMIT 1)) AS sk,
          IF(a.body_key='',0,(SELECT b.pid FROM $table b WHERE b.body_key=a.body_key
            AND b.pid<>a.pid ORDER BY b.pid LIMIT 1)) AS descr
          FROM $table a WHERE a.pid>%d ORDER BY a.pid LIMIT %d";
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $s['cursor'], Batch::size( $s, 150 ) ) );
        self::check();
        $images = ! empty( $s['attachments'] ) ? Images::rows( array_column( $rows, 'pid' ) ) : [];
        foreach ( $rows as $row ) {
            $mask = (int) $row->mask;
            foreach ( $images[ $row->pid ] ?? [] as $image ) {
                $mask |= $image['flags'];
            }
            if ( $mask !== (int) $row->mask || $row->sk || $row->descr ) {
                $mask |= $row->sk ? Rules::DUP_SKU : 0;
                $mask |= $row->descr ? Rules::DUP_TEXT : 0;
                $wpdb->update( $table, [
                    'mask' => $mask, 'sku_peer' => (int) $row->sk, 'body_peer' => (int) $row->descr,
                ], [ 'pid' => $row->pid ] );
                self::check();
            }
            foreach ( $s['counts'] as $bit => $n ) {
                if ( $mask & $bit ) {
                    $s['counts'][ $bit ]++;
                }
            }
            $s['flagged'] += (int) (bool) $mask;
            $s['matched']++;
            $s['cursor'] = (int) $row->pid;
        }
        if ( count( $rows ) < Batch::size( $s, 150 ) ) {
            if ( isset( $s['seo'] ) ) {
                Seo::start( $s );
                return;
            }
            $s['phase'] = 'done';
            $s['finished'] = time();
        }
    }

    // Direct product categories at viewing time. A variation uses its audited parent.
    public static function report_scope( int $category, string $table = "" ): string {
        global $wpdb;
        $from = ( 'wss_ca_facts' === $table ? $wpdb->prefix . $table : self::table() ) . ' a';
        if ( $category ) {
            $from .= $wpdb->prepare(
                " JOIN {$wpdb->term_relationships} r ON r.object_id=IF(a.parent_id=0,a.pid,a.parent_id)
                  JOIN {$wpdb->term_taxonomy} t ON t.term_taxonomy_id=r.term_taxonomy_id
                    AND t.taxonomy='product_cat' AND t.term_id=%d", $category
            );
        }
        return $from;
    }

    public static function groups( int $category ): array {
        global $wpdb;
        $from = self::report_scope( $category );
        $rows = $wpdb->get_results( "SELECT a.mask,(a.parent_id>0) variant,COUNT(*) n FROM $from WHERE a.pid>0 GROUP BY a.mask,variant", ARRAY_A );
        self::check();
        return $rows;
    }

    public static function categories( int $offset ): array {
        global $wpdb;
        $table = self::table();
        $sql = "SELECT t.term_id,c.name,COUNT(*) n,SUM(a.mask<>0) flagged
            FROM $table a
            JOIN {$wpdb->term_relationships} r ON r.object_id=IF(a.parent_id=0,a.pid,a.parent_id)
            JOIN {$wpdb->term_taxonomy} t ON t.term_taxonomy_id=r.term_taxonomy_id AND t.taxonomy='product_cat'
            JOIN {$wpdb->terms} c ON c.term_id=t.term_id
            WHERE a.pid>0 GROUP BY t.term_id,c.name ORDER BY flagged DESC,n DESC,t.term_id LIMIT 7 OFFSET %d";
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $offset ), ARRAY_A );
        self::check();
        return $rows;
    }

    public static function page( int $after, int $bit, int $limit = 51, int $category = 0 ): array {
        global $wpdb;
        $sql = 'SELECT a.pid,a.parent_id,a.mask,a.sku_peer,a.body_peer FROM ' . self::report_scope( $category )
            . ' WHERE a.pid>%d AND (a.mask & %d)<>0 ORDER BY a.pid LIMIT %d';
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $after, $bit ?: 8388607, $limit ), ARRAY_A );
        self::check();
        return $rows;
    }
}
