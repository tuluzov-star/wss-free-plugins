<?php
defined('ABSPATH') || exit;

/** Administrative reconciliation. Imported seats are reported, never overwritten. */
final class WSS_Booking_Review {
    const JOB = 'wss_booking_review_batch';
    const HOLD = 'wss_booking_check_hold';
    const REPORT = 'wss_booking_last_review';
    const PROGRESS = 'wss_booking_review_progress';

    public static function boot(): void {
        add_action(self::JOB, [self::class, 'review']);
        add_action(self::HOLD, [self::class, 'expire']);
        add_action('admin_post_wss_booking_review', [self::class, 'request']);
        if (!wp_next_scheduled(self::JOB)) {
            wp_schedule_single_event(time() + 300, self::JOB);
        }
    }

    public static function stop(): void {
        wp_unschedule_hook(self::JOB);
        wp_unschedule_hook(self::HOLD);
        delete_option(self::PROGRESS);
    }

    private static function eligible($order): bool {
        return $order && $order->has_status('pending') && !$order->is_paid() && !$order->get_date_paid()
            && !$order->get_transaction_id() && in_array($order->get_created_via(), ['checkout','store-api'], true)
            && 'yes' === $order->get_meta('_wss_booking_reserved');
    }

    public static function watch($order): void {
        if (!self::eligible($order)) {
            return;
        }
        $minutes = (int) get_option('woocommerce_hold_stock_minutes');
        $since = (int) $order->get_meta('_wss_booking_held_at');
        if (!$since && $order->get_date_created()) {
            $since = $order->get_date_created()->getTimestamp();
        }
        $args = [$order->get_id()];
        if ($minutes > 0 && $since && !wp_next_scheduled(self::HOLD, $args)) {
            wp_schedule_single_event(max(time()+1, $since + $minutes * MINUTE_IN_SECONDS), self::HOLD, $args);
        }
    }

    public static function expire(int $id): void {
        $order = wc_get_order($id);
        $minutes = (int) get_option('woocommerce_hold_stock_minutes');
        if ($minutes <= 0 || !self::eligible($order)) {
            return;
        }
        $since = (int) $order->get_meta('_wss_booking_held_at');
        if (!$since && $order->get_date_created()) {
            $since = $order->get_date_created()->getTimestamp();
        }
        $modified = $order->get_date_modified();
        $due = max($since, $modified ? $modified->getTimestamp() : 0) + $minutes * MINUTE_IN_SECONDS;
        if (!$since || time() < $due) {
            if ($since && !wp_next_scheduled(self::HOLD, [$id])) {
                wp_schedule_single_event($due, self::HOLD, [$id]);
            }
            return;
        }
        if (apply_filters('woocommerce_cancel_unpaid_order', true, $order) && self::eligible($order)) {
            // WooCommerce's cancellation hook releases the reservation exactly once.
            $order->update_status('cancelled', __('Истёк срок неоплаченной брони.', 'wss-wc-bookings'));
        }
    }

    public static function request(): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Недостаточно прав.', 'wss-wc-bookings'), '', ['response'=>403]);
        }
        check_admin_referer(self::JOB);
        self::review();
        wp_safe_redirect(admin_url('admin.php?page=' . WSS_WooCommerce_Bookings::ADMIN_PAGE_MAIN));
        exit;
    }

    public static function review(): void {
        global $wpdb;
        $name = 'wss_review_' . md5(DB_NAME . $wpdb->prefix);
        if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $name))) {
            return;
        }
        $delay = 60;
        try {
            // WP-Cron removes a single event before executing it. Arm a recovery
            // event before reading a batch, including for a hard PHP shutdown.
            if (!wp_next_scheduled(self::JOB)) {
                wp_schedule_single_event(time() + 900, self::JOB);
            }
            $state = get_option(self::PROGRESS, ['cursor'=>0,'checked'=>0,'issues'=>0,'examples'=>[]]);
            $table = WSS_WooCommerce_Bookings::table_name();
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT id,product_id,booked,capacity FROM {$table} WHERE id>%d ORDER BY id LIMIT 1000", $state['cursor']
            ), OBJECT_K);
            if ($wpdb->last_error) {
                throw new RuntimeException('slots');
            }
            if ($rows) {
                $first = (int) array_key_first($rows);
                $last = (int) array_key_last($rows);
                // Item metadata is shared by HPOS and classic storage. Read orders only via CRUD.
                $ids = $wpdb->get_col($wpdb->prepare(
                    "SELECT DISTINCT i.order_id FROM {$wpdb->prefix}woocommerce_order_itemmeta m
                     JOIN {$wpdb->prefix}woocommerce_order_items i ON i.order_item_id=m.order_item_id
                     WHERE m.meta_key='_wss_booking_slot_id' AND CAST(m.meta_value AS UNSIGNED) BETWEEN %d AND %d",
                    $first, $last
                ));
                if ($wpdb->last_error) {
                    throw new RuntimeException('items');
                }
                $counts = $bad = [];
                foreach ($ids as $id) {
                    $order = wc_get_order($id);
                    if (!$order || $order instanceof WC_Order_Refund) {
                        continue;
                    }
                    $held = 'yes' === $order->get_meta('_wss_booking_reserved');
                    $terminal = $order->has_status(['cancelled','refunded','failed']);
                    $expected = [];
                    if (!$terminal && ($held || $order->is_paid() || $order->has_status('on-hold'))) {
                        foreach ($order->get_items() as $item_id=>$item) {
                            $slot = absint($item->get_meta('_wss_booking_slot_id'));
                            if (!$slot || !isset($rows[$slot])) {
                                continue;
                            }
                            $n = max(0, $item->get_quantity() - absint($order->get_qty_refunded_for_item($item_id)));
                            $expected[$slot] = ($expected[$slot] ?? 0) + $n;
                            $counts[$slot] = ($counts[$slot] ?? 0) + $n;
                        }
                    }
                    $map = $held ? (array) $order->get_meta('_wss_booking_reserved_map') : [];
                    foreach (array_keys($expected + $map) as $slot) {
                        if (isset($rows[$slot]) && (int) ($expected[$slot] ?? 0) !== (int) ($map[$slot] ?? 0)) {
                            $bad[$slot] = true;
                        }
                    }
                    self::watch($order);
                }
                foreach ($rows as $slot=>$row) {
                    $actual = (int) $row->booked;
                    $imported = get_post_meta($row->product_id, '_wss_import_quantities', true);
                    $expected = (int) ($counts[$slot] ?? 0) + (int) ($imported[$slot] ?? 0);
                    ++$state['checked'];
                    if ($actual !== $expected || $actual > $row->capacity || isset($bad[$slot])) {
                        ++$state['issues'];
                        if (count($state['examples']) < 30) {
                            $state['examples'][] = [$slot,$actual,$expected,(int)$row->capacity,isset($bad[$slot]) ? 'map' : 'count'];
                        }
                    }
                }
                $state['cursor'] = $last;
            }
            if (count($rows) < 1000) {
                $state['finished'] = time();
                if (!update_option(self::REPORT, $state, false) && get_option(self::REPORT) !== $state) {
                    throw new RuntimeException('report');
                }
                delete_option(self::PROGRESS);
                $delay = DAY_IN_SECONDS;
            } else {
                if (!update_option(self::PROGRESS, $state, false) && get_option(self::PROGRESS) !== $state) {
                    throw new RuntimeException('checkpoint');
                }
            }
        } catch (Throwable $e) {
            wc_get_logger()->error('Booking review incomplete. Batch will be retried.', ['source'=>'wss-wc-bookings']);
            $delay = 900;
        } finally {
            wp_clear_scheduled_hook(self::JOB);
            wp_schedule_single_event(time()+$delay, self::JOB);
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    public static function panel(): void {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        $state = get_option(self::PROGRESS) ?: get_option(self::REPORT);
        echo '<details><summary>'.esc_html__('Сверка мест', 'wss-wc-bookings').'</summary>';
        if ($state) {
            echo '<p>'.esc_html(!empty($state['finished']) ? wp_date('Y-m-d H:i', $state['finished']) : '…').' · ';
            echo esc_html(sprintf(__('Слотов %1$d, расхождений %2$d', 'wss-wc-bookings'), $state['checked'], $state['issues'])).'</p>';
            if ($state['examples']) {
                echo '<p>'.esc_html__('До 30 строк. ID / занято / по заказам / вместимость / причина. Проверьте импорт и ручные брони.', 'wss-wc-bookings').'</p><pre>';
                foreach ($state['examples'] as $entry) {
                    echo esc_html(implode(' / ', $entry))."\n";
                }
                echo '</pre>';
            }
        }
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="wss_booking_review">';
        wp_nonce_field(self::JOB);
        submit_button(__('Сверить следующую группу', 'wss-wc-bookings'), 'secondary');
        echo '</form></details>';
    }
}

