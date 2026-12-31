<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;

final class Commerce {
    public static function allowed(): bool {
        return current_user_can( 'view_woocommerce_reports' ) && current_user_can( 'manage_woocommerce' )
            && current_user_can( 'edit_others_products' );
    }

    private static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'wss_ca_sales';
    }

    private static function prepare(): void {
        global $wpdb;
        $table = self::table();
        $wpdb->query( "CREATE TABLE IF NOT EXISTS $table (
            pid bigint unsigned PRIMARY KEY, amount bigint unsigned DEFAULT 0, units decimal(18,4) DEFAULT 0,
            name text NULL, sku text NULL, stock varchar(32) NULL, quantity varchar(40) NULL,
            tier tinyint unsigned DEFAULT 0, score tinyint unsigned DEFAULT 0, minutes int unsigned DEFAULT 0,
            actions text NULL, reason text NULL, checkpoint longtext NULL,
            KEY priority_order(tier,score,amount,pid)
        ) ENGINE=InnoDB " . $wpdb->get_charset_collate() );
        Audit::check();
    }

    public static function state(): array {
        global $wpdb;
        $table = self::table();
        $empty = [ 'phase'=>'idle', 'token'=>'', 'history'=>[] ];
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
            Audit::check();
            return $empty;
        }
        $json = $wpdb->get_var( "SELECT checkpoint FROM $table WHERE pid=0" );
        Audit::check();
        return $json ? json_decode( $json, true, 16, JSON_THROW_ON_ERROR ) : $empty;
    }

    public static function run( string $op, string $token, int $days = 90 ): array {
        if ( ! self::allowed() ) {
            throw new \RuntimeException( 'Нет доступа к отчётам WooCommerce.' );
        }
        return Audit::locked( static function () use ( $op, $token, $days ) {
            global $wpdb;
            $s = self::state();
            $catalog = Audit::state();
            if ( $s['token'] !== $token ) {
                throw new \RuntimeException( 'Отчёт изменился. Обновите страницу.' );
            }
            $batch = [];
            $table = self::table();
            if ( 'clear' === $op || 'start' === $op ) {
                self::prepare();
                $s = [ 'phase'=>'idle', 'history'=>'clear' === $op ? [] : $s['history'] ];
                if ( 'start' === $op ) {
                    if ( ! in_array( $days, [30,90,365], true ) || 'done' !== $catalog['phase'] || ! isset( $catalog['content'] ) ) {
                        throw new \RuntimeException( 'Проверьте период и завершите аудит каталога версии 0.60.0 или новее.' );
                    }
                    $end = time();
                    $s['phase'] = 'sales';
                    $s += [
                        'source'=>$catalog['token'], 'audit_date'=>$catalog['finished'], 'total'=>$catalog['content']['checked'],
                        'currency'=>get_woocommerce_currency(), 'digits'=>min( 6, max( 0, wc_get_price_decimals() ) ),
                        'days'=>$days, 'from'=>$end - $days * DAY_IN_SECONDS + 1, 'to'=>$end,
                        'seen'=>0, 'orders'=>0, 'foreign'=>0, 'unallocated'=>0, 'cursor'=>0, 'checked'=>0,
                        'money'=>0, 'units'=>0, 'minutes'=>0, 'urgent_money'=>0, 'counts'=>array_fill( 1, 5, 0 ),
                    ];
                }
            } elseif ( 'step' === $op && in_array( $s['phase'], [ 'sales','priorities' ], true ) ) {
                if ( $catalog['token'] !== $s['source'] ) {
                    throw new \RuntimeException( 'Исходный аудит изменился. Запустите коммерческий расчёт заново.' );
                }
                $batch = 'sales' === $s['phase'] ? self::orders( $s ) : self::products( $s );
            } else {
                throw new \RuntimeException( 'Нет активного расчёта.' );
            }
            Audit::atomic( static function () use ( &$s, $wpdb, $table, $op, $batch ) {
                if ( 'step' !== $op ) {
                    $wpdb->query( "DELETE FROM $table" );
                    Audit::check();
                } elseif ( 'sales' === $s['phase'] ) {
                    foreach ( $batch as $pid => [ $amount, $units ] ) {
                        $wpdb->query( $wpdb->prepare( "INSERT INTO $table (pid,amount,units) VALUES (%d,%d,%f)
                            ON DUPLICATE KEY UPDATE amount=amount+%d, units=units+%f", $pid, $amount, $units, $amount, $units ) );
                        Audit::check();
                    }
                    if ( $s['seen'] >= $s['order_total'] ) {
                        $max = $wpdb->get_row( "SELECT MAX(amount) money, MAX(units) units FROM $table t
                            JOIN {$wpdb->prefix}wss_ca_content c ON c.pid=t.pid" );
                        Audit::check();
                        $s['max_money'] = (int) $max->money;
                        $s['max_units'] = (float) $max->units;
                        $s['phase'] = 'priorities';
                    }
                } else {
                    foreach ( $batch as $entry ) {
                        $wpdb->replace( $table, $entry );
                        Audit::check();
                    }
                    if ( $s['checked'] >= $s['total'] ) {
                        $s['phase'] = 'done';
                        $s['finished'] = time();
                        array_unshift( $s['history'], array_intersect_key( $s, array_flip( [
                            'finished','audit_date','days','money','currency','digits','counts','checked','minutes',
                        ] ) ) );
                        $s['history'] = array_slice( $s['history'], 0, 12 );
                    }
                }
                $s['token'] = wp_generate_uuid4();
                $wpdb->replace( $table, [ 'pid'=>0, 'checkpoint'=>json_encode( $s, JSON_THROW_ON_ERROR ) ] );
                Audit::check();
            } );
            return $s;
        } );
    }

    private static function orders( array &$s ): array {
        $offset = max( 0, $s['seen'] - 1 );
        $page = wc_get_orders( [
            'type'=>'shop_order', 'date_created'=>$s['from'] . '...' . $s['to'],
            'status'=>array_keys( wc_get_order_statuses() ), 'orderby'=>'ID', 'order'=>'ASC',
            'return'=>'ids', 'paginate'=>true, 'offset'=>$offset, 'limit'=>21,
        ] );
        Audit::check();
        if ( ! is_object( $page ) || ! isset( $page->orders, $page->total ) ) {
            throw new \RuntimeException( 'Не удалось прочитать заказы.' );
        }
        $ids = $page->orders;
        $s['order_total'] ??= (int) $page->total;
        if ( $s['order_total'] !== (int) $page->total || ( $s['seen'] && $s['anchor'] !== hash( 'sha256', (string) array_shift( $ids ) ) )
            || ( ! $ids && $s['seen'] < $s['order_total'] ) ) {
            throw new \RuntimeException( 'Выборка заказов изменилась. Перезапустите расчёт.' );
        }
        $batch = [];
        $factor = 10 ** $s['digits'];
        foreach ( array_slice( $ids, 0, 20 ) as $id ) {
            $order = wc_get_order( $id );
            if ( ! $order instanceof \WC_Order ) {
                throw new \RuntimeException( 'Не удалось открыть заказ. Повторите расчёт.' );
            }
            ++$s['seen'];
            $s['anchor'] = hash( 'sha256', (string) $id );
            if ( ! $order->has_status( [ 'processing','completed' ] ) ) {
                continue;
            }
            if ( $order->get_currency() !== $s['currency'] ) {
                ++$s['foreign'];
                continue;
            }
            ++$s['orders'];
            $refunds = [];
            foreach ( $order->get_refunds() as $refund ) {
                $allocated = 0;
                foreach ( $refund->get_items( [ 'line_item','shipping','fee' ] ) as $item ) {
                    $line = (int) $item->get_meta( '_refunded_item_id' );
                    if ( ! $line ) {
                        continue;
                    }
                    $allocated += abs( (float) $item->get_total() + (float) $item->get_total_tax() );
                    if ( $item instanceof \WC_Order_Item_Product ) {
                        $refunds[ $line ] ??= [ 0, 0 ];
                        $refunds[ $line ][0] += abs( (float) $item->get_total() );
                        $refunds[ $line ][1] += abs( (float) $item->get_quantity() );
                    }
                }
                if ( round( ( $refund->get_amount() - $allocated ) * $factor ) > 0 ) {
                    ++$s['unallocated'];
                }
            }
            foreach ( $order->get_items() as $line => $item ) {
                $pid = (int) $item->get_product_id();
                if ( $pid < 1 ) {
                    continue;
                }
                [ $refund, $returned ] = $refunds[ $line ] ?? [ 0, 0 ];
                $batch[ $pid ] ??= [ 0, 0 ];
                $batch[ $pid ][0] += max( 0, (int) round( ( (float) $item->get_total() - $refund ) * $factor ) );
                $batch[ $pid ][1] += max( 0, $item->get_quantity() - $returned );
            }
            Audit::check();
        }
        return $batch;
    }

    private static function products( array &$s ): array {
        global $wpdb;
        $table = self::table();
        $p = $wpdb->prefix;
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT c.pid,c.name,c.sku,c.mask copy_mask,a.mask base,
            f.mask attrs, IFNULL(e.flags,0) seo, IFNULL(t.amount,0) amount, IFNULL(t.units,0) units
            FROM {$p}wss_ca_content c JOIN {$p}wss_catalog_audit a ON a.pid=c.pid
            JOIN {$p}wss_ca_facts f ON f.pid=c.pid LEFT JOIN {$p}wss_ca_seo e ON e.kind=0 AND e.oid=c.pid
            LEFT JOIN $table t ON t.pid=c.pid WHERE c.pid>%d ORDER BY c.pid LIMIT 25", $s['cursor'] ) );
        Audit::check();
        if ( ! $rows && $s['checked'] < $s['total'] ) {
            throw new \RuntimeException( 'Неполный снимок каталога. Повторите аудит.' );
        }
        $children = [];
        if ( $rows ) {
            $ids = implode( ',', array_map( 'intval', array_column( $rows, 'pid' ) ) );
            $children = $wpdb->get_results( "SELECT f.parent_id, BIT_OR(a.mask) issues, BIT_OR(f.mask) attrs,
                MIN(IF(a.mask<>0,f.pid,NULL)) example FROM {$p}wss_ca_facts f JOIN {$p}wss_catalog_audit a ON a.pid=f.pid
                WHERE f.parent_id IN ($ids) GROUP BY f.parent_id", OBJECT_K );
            Audit::check();
        }
        $batch = [];
        foreach ( $rows as $row ) {
            $id = (int) $row->pid;
            $product = wc_get_product( $id );
            $row->stock = $product ? $product->get_stock_status( 'edit' ) : 'unknown';
            $row->child_mask = (int) ( $children[ $id ]->issues ?? 0 );
            $row->example = $children[ $id ]->example ?? '';
            $row->attrs = (int) $row->attrs | (int) ( $children[ $id ]->attrs ?? 0 );
            $task = Priority::assess( $row, $s );
            $batch[] = $task + [
                'pid'=>$id, 'name'=>$row->name, 'sku'=>$row->sku, 'stock'=>$row->stock,
                'quantity'=>$product && $product->get_manage_stock() ? $product->get_stock_quantity() : null,
                'amount'=>$row->amount, 'units'=>$row->units,
            ];
            $s['cursor'] = $id;
            ++$s['checked'];
            ++$s['counts'][ $task['tier'] ];
            $s['money'] += (int) $row->amount;
            $s['units'] += (float) $row->units;
            if ( 1 === $task['tier'] ) {
                $s['urgent_money'] += (int) $row->amount;
            }
            if ( $task['tier'] < 4 ) {
                $s['minutes'] += $task['minutes'];
            }
        }
        return $batch;
    }

    public static function page( int $tier, int $offset, int $limit = 51 ): array {
        global $wpdb;
        $table = self::table();
        $where = $tier ? $wpdb->prepare( 'tier=%d', $tier ) : 'tier BETWEEN 1 AND 3';
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE $where ORDER BY tier,score DESC,amount DESC,pid LIMIT %d OFFSET %d", $limit, $offset ) );
        Audit::check();
        return $rows;
    }
}
