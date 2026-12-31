<?php
namespace WSS\CatalogAudit;

defined( 'ABSPATH' ) || exit;

final class Admin {
    private const SLUG = 'wss-catalog-audit';

    private static function allowed(): bool {
        return current_user_can( 'manage_woocommerce' ) && current_user_can( 'edit_others_products' )
            && function_exists( 'wc_get_product' ) && defined( 'WC_VERSION' )
            && version_compare( WC_VERSION, '9.0', '>=' );
    }

    public static function links( array $links ): array {
        if ( self::allowed() ) {
            $url = add_query_arg( 'ca_setup', 'check', self::link() );
            array_unshift( $links, '<a href="' . esc_url( $url ) . '">Быстрый старт</a>' );
        }
        return $links;
    }

    public static function menu(): void {
        if ( ! self::allowed() ) {
            return;
        }
        $screen = add_submenu_page( 'woocommerce', 'WSS Catalog Audit', 'Аудит каталога',
            'manage_woocommerce', self::SLUG, [ self::class, 'screen' ] );
        add_action( 'admin_enqueue_scripts', static function ( $hook ) use ( $screen ) {
            if ( $hook !== $screen ) {
                return;
            }
            wp_enqueue_style( self::SLUG, plugins_url( 'assets/admin.css', FILE ), [], VERSION );
            wp_enqueue_script( self::SLUG, plugins_url( 'assets/admin.js', FILE ), [], VERSION, true );
        } );
    }

    public static function ajax(): void {
        if ( ! self::allowed() || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
            wp_send_json_error( 'Недостаточно прав.', 403 );
        }
        check_ajax_referer( self::SLUG, 'nonce' );
        $op = $_POST['op'] ?? null;
        $token = $_POST['token'] ?? null;
        if ( ! in_array( $op, [ 'start', 'clear', 'step' ], true ) || ! is_string( $token )
            || ( '' !== $token && ! wp_is_uuid( $token, 4 ) ) ) {
            wp_send_json_error( 'Некорректная команда.', 400 );
        }
        try {
            if ( 'commerce' === ( $_POST['mode'] ?? '' ) ) {
                if ( ! Commerce::allowed() ) {
                    wp_send_json_error( 'Нет доступа к отчётам магазина.', 403 );
                }
                $days = is_string( $_POST['days'] ?? null ) ? (int) filter_var( $_POST['days'], FILTER_VALIDATE_INT ) : 90;
                $s = Commerce::run( $op, $token, $days );
            } elseif ( 'library' === ( $_POST['mode'] ?? '' ) ) {
                if ( ! current_user_can( 'manage_options' ) ) {
                    wp_send_json_error( 'Нужны права администратора.', 403 );
                }
                $s = Library::run( $op, $token, $_POST );
            } else {
                $live = '1' === ( $_POST['live'] ?? '' );
                if ( $live && ! current_user_can( 'manage_options' ) ) {
                    wp_send_json_error( 'Нужны права администратора.', 403 );
                }
                $s = Audit::run( $op, $token, $live );
            }
            wp_send_json_success( $s );
        } catch ( \Throwable $e ) {
            wp_send_json_error( get_class( $e ) === \RuntimeException::class ? $e->getMessage() : 'Ошибка проверки.', 409 );
        }
    }

    private static function link( int $bit = 0, int $after = 0, int $category = 0, int $offset = 0 ): string {
        return add_query_arg( [ 'page' => self::SLUG, 'issue' => $bit, 'after' => $after, 'ca_cat' => $category, 'ca_offset' => $offset ], admin_url( 'admin.php' ) );
    }

    private static function messages( array $row ): array {
        $items = [];
        foreach ( Rules::labels() as $bit => $label ) {
            if ( ! ( $row['mask'] & $bit ) ) {
                continue;
            }
            $peer = match ( $bit ) {
                Rules::DUP_SKU => $row['sku_peer'],
                Rules::DUP_TEXT => $row['body_peer'],
                default => 0,
            };
            $items[] = $label . ( $peer ? ' (#' . (int) $peer . ')' : '' );
        }
        return $items;
    }

    private static function description( array $image ): string {
        $parts = [ ( $image['main_pic'] ? 'Основное' : 'Галерея' ) . ' #' . (int) $image['aid'] ];
        if ( $image['w'] ) {
            $parts[] = strtoupper( $image['fmt'] ) . ' ' . (int) $image['w'] . ' × ' . (int) $image['h'];
            $parts[] = size_format( (int) $image['bytes'], 2 );
        }
        foreach ( Rules::labels() as $bit => $label ) {
            if ( $image['flags'] & $bit ) {
                $parts[] = $label;
            }
        }
        if ( $image['peer'] ) {
            $parts[] = 'Товар #' . (int) $image['peer'];
        }
        if ( $image['twin'] ) {
            $parts[] = 'Копия во вложении #' . (int) $image['twin'];
        }
        return implode( ' · ', $parts );
    }

    private static function details( array $row ): array {
        $pid = (int) $row['pid'];
        $parent = (int) $row['parent_id'];
        $edit = $parent ?: $pid;
        if ( 'product' !== get_post_type( $edit ) || ! current_user_can( 'edit_post', $edit )
            || ( $parent && ( 'product_variation' !== get_post_type( $pid ) || $parent !== wp_get_post_parent_id( $pid ) ) ) ) {
            return [ 'Удалено или недоступно', '', '' ];
        }
        return [ get_the_title( $edit ) ?: 'Без названия', (string) get_post_meta( $pid, '_sku', true ),
            get_edit_post_link( $edit, 'raw' ) ];
    }

    public static function rules(): void {
        if ( ! self::allowed() || ! current_user_can( 'manage_options' ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
            wp_die( 'Недостаточно прав.', '', [ 'response'=>403 ] );
        }
        check_admin_referer( 'wss_ca_rules' );
        $cid = filter_input( INPUT_POST, 'cid', FILTER_VALIDATE_INT );
        $minimum = filter_input( INPUT_POST, 'minimum', FILTER_VALIDATE_INT );
        $share = filter_input( INPUT_POST, 'share', FILTER_VALIDATE_INT );
        if ( $cid < 1 || ! ( get_term( $cid, 'product_cat' ) instanceof \WP_Term ) ||
            $minimum < 2 || $minimum > 100000 || $share < 50 || $share > 100 ) {
            wp_die( 'Проверьте категорию и пороги.' );
        }
        $all = get_option( Profiles::OPTION, [] );
        $rule = [ 'minimum'=>$minimum, 'share'=>$share ];
        foreach ( [ 'required', 'ignore' ] as $type ) {
            $input = $_POST[ $type ] ?? null;
            if ( ! is_string( $input ) || strlen( $input ) > 4000 ) {
                wp_die( 'Проверьте список полей.' );
            }
            $rule[ $type ] = [];
            foreach ( explode( ';', sanitize_text_field( wp_unslash( $input ) ) ) as $label ) {
                [ $key ] = Characteristics::field( $label );
                if ( '' !== $key ) {
                    $rule[ $type ][ $key ] = trim( $label );
                }
            }
        }
        if ( array_intersect_key( $rule['required'], $rule['ignore'] ) ) {
            wp_die( 'Поле одновременно обязательное и исключённое.' );
        }
        if ( $rule === Profiles::DEFAULTS ) {
            unset( $all[ $cid ] );
        } else {
            $all[ $cid ] = $rule;
        }
        if ( ! update_option( Profiles::OPTION, $all, false ) && get_option( Profiles::OPTION, [] ) !== $all ) {
            wp_die( 'Не удалось сохранить правила.' );
        }
        wp_safe_redirect( add_query_arg( [ 'ca_attrs'=>1, 'ca_cat'=>$cid, 'saved'=>1 ], self::link() ) );
        exit;
    }

    public static function screen(): void {
        if ( ! self::allowed() ) {
            wp_die( 'Недостаточно прав.' );
        }
        try {
            if ( in_array( $_GET['ca_setup'] ?? '', [ 'check','demo','mode' ], true ) ) {
                $step = $_GET['ca_setup'];
                require __DIR__ . '/setup-screen.php';
                return;
            }
            if ( '1' === ( $_GET['ca_repair'] ?? '' ) ) {
                wp_die( 'Недостаточно прав.', '', [ 'response'=>403 ] );
            }
            if ( '1' === ( $_GET['ca_history'] ?? '' ) ) {
                History::prepare();
                $reports = History::reports();
                require __DIR__ . '/history-screen.php';
                return;
            }
            if ( '1' === ( $_GET['ca_sales'] ?? '' ) ) {
                if ( ! Commerce::allowed() ) {
                    wp_die( 'Нет доступа к отчётам магазина.', '', [ 'response'=>403 ] );
                }
                $s = Commerce::state();
                $catalog = Audit::state();
                $tier = (int) filter_input( INPUT_GET, 'tier', FILTER_VALIDATE_INT );
                $tier = isset( Priority::LEVELS[ $tier ] ) ? $tier : 0;
                $offset = max( 0, (int) filter_input( INPUT_GET, 'ca_from', FILTER_VALIDATE_INT ) );
                $rows = 'done' === $s['phase'] ? Commerce::page( $tier, $offset ) : [];
                if ( Commerce::state()['token'] !== $s['token'] ) {
                    echo '<p>Обновите страницу для просмотра отчёта.</p>';
                    return;
                }
                require __DIR__ . '/commerce-screen.php';
                return;
            }
            if ( current_user_can( 'manage_options' ) && '1' === ( $_GET['ca_library'] ?? '' ) ) {
                $s = Library::state();
                $key = $_GET['ca_view'] ?? 'all';
                $view = is_string( $key ) && isset( Library::FILTERS[ $key ] ) ? $key : 'all';
                $offset = max( 0, (int) filter_input( INPUT_GET, 'ca_from', FILTER_VALIDATE_INT ) );
                $rows = 'done' === $s['phase'] ? Library::page( $view, $offset ) : [];
                if ( Library::state()['token'] !== $s['token'] ) {
                    echo '<p>Отчёт изменился. Обновите страницу.</p>';
                    return;
                }
                require __DIR__ . '/library-screen.php';
                return;
            }
            $s = Audit::state();
            $content_tab = '1' === ( $_GET['ca_content'] ?? '' );
            $attr_tab = ! $content_tab && '1' === ( $_GET['ca_attrs'] ?? '' );
            $seo_tab = ! $content_tab && ! $attr_tab && '1' === ( $_GET['ca_seo'] ?? '' );
            $issue = filter_input( INPUT_GET, 'issue', FILTER_VALIDATE_INT );
            $bit = isset( Rules::labels()[ $issue ] ) ? $issue : 0;
            $after = max( 0, (int) filter_input( INPUT_GET, 'after', FILTER_VALIDATE_INT ) );
            if ( 'done' === $s['phase'] ) {
                $category = max( 0, (int) filter_input( INPUT_GET, 'ca_cat', FILTER_VALIDATE_INT ) );
                $offset = max( 0, (int) filter_input( INPUT_GET, 'ca_offset', FILTER_VALIDATE_INT ) );
                $term = $category ? get_term( $category, 'product_cat' ) : null;
                if ( ! ( $term instanceof \WP_Term ) ) {
                    $category = 0;
                    $term = null;
                }
                $kind = (int) ( is_string( $_GET['ca_kind'] ?? null ) ? $_GET['ca_kind'] : -1 );
                $kind = in_array( $kind, [ 0, 1 ], true ) ? $kind : -1;
                $seo = ! $content_tab && ! $attr_tab && isset( $s['seo'] ) ? Seo::summary( $category, $seo_tab ? $kind : -1 ) : null;
                if ( $seo_tab && $seo ) {
                    $seo_bit = isset( SeoPage::RULES[ $issue ] ) ? $issue : 0;
                    $seo_rows = Seo::page( $category, $kind, $seo_bit, $after );
                }
                if ( $attr_tab && isset( $s['attrs'] ) ) {
                    $profiles = Profiles::get( $category, $offset );
                    $attr_bit = isset( Characteristics::LABELS[ $issue ] ) ? $issue : 0;
                    $attr_rows = Profiles::page( $after, $attr_bit, $category );
                }
                if ( $content_tab && isset( $s['content'] ) ) {
                    $content_bit = isset( Content::LABELS[ $issue ] ) ? $issue : 0;
                    $family = filter_input( INPUT_GET, 'family', FILTER_VALIDATE_REGEXP, [ 'options'=>[ 'regexp'=>'/^[a-f0-9]{64}$/D' ] ] ) ?: '';
                    $content_rows = ContentReport::page( $after, $content_bit, $family );
                    $content_peers = ContentReport::peers( $content_rows );
                }
                if ( ! $content_tab && ! $seo_tab && ! $attr_tab ) {
                    $categories = Audit::categories( $offset );
                    $groups = Audit::groups( $category );
                    $summary = Dashboard::summarize( $groups );
                    $segments = [];
                    foreach ( [ 0 => 'Товары', 1 => 'Вариации' ] as $kind_id => $title ) {
                        $segments[ $title ] = Dashboard::summarize( array_filter( $groups,
                            static fn( $g ) => (int) $g['variant'] === $kind_id ) );
                    }
                    $scores = Dashboard::scores( $groups, $seo, isset( $s['storage'] ) );
                    $rows = Audit::page( $after, $bit, 51, $category );
                    $images = empty( $s['attachments'] ) ? [] : Images::rows( array_column( $rows, 'pid' ) );
                    $labels = Rules::labels();
                    $filter = static fn( int $issue, int $cursor = 0 ) =>
                        self::link( $issue, $cursor, $category, $offset ) . '#ca-results';
                }
                if ( Audit::state()['token'] !== $s['token'] ) {
                    echo '<p>Отчёт изменился. Обновите страницу.</p>';
                    return;
                }
            }
            require __DIR__ . '/screen.php';
        } catch ( \Throwable $e ) {
            echo '<div class="notice notice-error"><p>Ошибка чтения отчёта. Проверьте таблицу плагина и повторите активацию.</p></div>';
        }
    }

    private static function csv_line( $stream, array $cells ): void {
        foreach ( $cells as &$cell ) {
            $cell = str_replace( [ "\r", "\n", "\t" ], ' ', (string) $cell );
            if ( preg_match( '/^[\s\p{Z}\x{FEFF}]*[=+@\-]/u', $cell ) ) {
                $cell = "'" . $cell;
            }
        }
        fputcsv( $stream, $cells, ';', '"', '' );
    }

    public static function export(): void {
        if ( ! self::allowed() || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
            wp_die( 'Недостаточно прав.', '', [ 'response' => 403 ] );
        }
        check_admin_referer( 'wss_catalog_csv' );
        if ( '1' === ( $_POST['sales'] ?? '' ) && ! Commerce::allowed() ) {
            wp_die( 'Нет доступа к отчётам магазина.', '', [ 'response'=>403 ] );
        }
        try {
            Audit::locked( static function () {
                $sales = '1' === ( $_POST['sales'] ?? '' );
                $s = $sales ? Commerce::state() : Audit::state();
                if ( 'done' !== $s['phase'] || $s['token'] !== ( $_POST['token'] ?? null ) ) {
                    throw new \RuntimeException();
                }
                nocache_headers();
                header( 'Content-Type: text/csv; charset=UTF-8' );
                header( 'Content-Disposition: attachment; filename="wss-catalog-audit.csv"' );
                $stream = fopen( 'php://output', 'wb' );
                fwrite( $stream, "\xEF\xBB\xBF" );
                if ( $sales ) {
                    self::csv_line( $stream, [ 'ID','Название','Артикул','Очередь','Баллы','Продано','Выручка','Валюта','Статус','Остаток','Минуты','Причина','Задачи','С','По' ] );
                    foreach ( Priority::LEVELS as $tier => $label ) {
                        $offset = 0;
                        do {
                            $rows = Commerce::page( $tier, $offset, 200 );
                            foreach ( $rows as $item ) {
                                self::csv_line( $stream, [ $item->pid, $item->name, $item->sku, $label, $item->score,
                                    (float) $item->units, number_format( $item->amount / ( 10 ** $s['digits'] ), $s['digits'], ',', '' ),
                                    $s['currency'], Priority::STOCK[ $item->stock ] ?? $item->stock, $item->quantity, $item->minutes,
                                    $item->reason, $item->actions, wp_date( 'c', $s['from'] ), wp_date( 'c', $s['to'] ) ] );
                            }
                            $offset += count( $rows );
                        } while ( count( $rows ) === 200 );
                    }
                    fclose( $stream );
                    return;
                }
                if ( isset( $s['content'] ) && '1' === ( $_POST['content'] ?? '' ) ) {
                    self::csv_line( $stream, [ 'ID', 'Название', 'Артикул', 'Проверка', 'Причина', 'Связанный ID', 'Группа вариантов' ] );
                    $cursor = 0;
                    do {
                        $batch = ContentReport::page( $cursor, 0, '', 100 );
                        foreach ( $batch as $item ) {
                            $cursor = (int) $item->pid;
                            foreach ( $item->details as $bit => $detail ) {
                                self::csv_line( $stream, [ $cursor, $item->name, $item->sku, Content::LABELS[ $bit ],
                                    $detail['message'], $detail['id'] ?: '', 128 === $bit ? $item->family : '' ] );
                            }
                        }
                    } while ( count( $batch ) === 100 );
                    fclose( $stream );
                    return;
                }
                if ( isset( $s['attrs'] ) && '1' === ( $_POST['attrs'] ?? '' ) ) {
                    self::csv_line( $stream, [ 'ID', 'Родитель', 'Название', 'Характеристики' ] );
                    $cursor = 0;
                    do {
                        $batch = Profiles::page( $cursor, 0, 0, 100 );
                        foreach ( $batch as $item ) {
                            $cursor = (int) $item->pid;
                            self::csv_line( $stream, [ $cursor, $item->parent_id, get_the_title( $cursor ), $item->details ] );
                        }
                    } while ( count( $batch ) === 100 );
                    fclose( $stream );
                    return;
                }
                if ( isset( $s['seo'] ) && '1' === ( $_POST['seo'] ?? '' ) ) {
                    self::csv_line( $stream, [ 'ID', 'Тип', 'Название', 'URL', 'Источник', 'Title', 'Description', 'Canonical', 'Ссылки', 'Замечания' ] );
                    $cursor = 0;
                    do {
                        $batch = Seo::page( 0, -1, 0, $cursor, 100 );
                        foreach ( $batch as $item ) {
                            self::csv_line( $stream, [ $item['oid'], $item['kind'] ? 'Категория' : 'Товар',
                                $item['name'], $item['url'], $item['source'], $item['title'], $item['descr'],
                                $item['canonical'], $item['links'], implode( ' | ', Seo::messages( $item ) ) ] );
                            $cursor = (int) $item['rid'];
                        }
                    } while ( count( $batch ) === 100 );
                    fclose( $stream );
                    return;
                }
                self::csv_line( $stream, [ 'ID', 'Родитель', 'Название', 'Артикул', 'Замечания', 'Фото' ] );
                $after = 0;
                do {
                    $rows = Audit::page( $after, 0, 250 );
                    $images = empty( $s['attachments'] ) ? [] : Images::rows( array_column( $rows, 'pid' ) );
                    foreach ( $rows as $row ) {
                        [ $name, $sku ] = self::details( $row );
                        self::csv_line( $stream, [ $row['pid'], $row['parent_id'] ?: '', $name, $sku,
                            implode( ' | ', self::messages( $row ) ),
                            implode( ' | ', array_map( [ self::class, 'description' ], $images[ $row['pid'] ] ?? [] ) ) ] );
                        $after = (int) $row['pid'];
                    }
                    if ( wp_cache_supports( 'flush_runtime' ) ) {
                        wp_cache_flush_runtime();
                    }
                } while ( count( $rows ) === 250 );
                fclose( $stream );
            } );
        } catch ( \Throwable $e ) {
            wp_die( 'Выгрузка не завершена. Обновите отчёт и повторите попытку.' );
        }
        exit;
    }
}
