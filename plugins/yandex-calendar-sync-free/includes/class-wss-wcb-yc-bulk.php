<?php
defined('ABSPATH') || exit;

trait WSS_YC_Bulk
{
    private function batch_hooks(): void
    {
        add_filter('cron_schedules', static function ($schedules) {
            $schedules['wss_yc_interval'] = ['interval'=>120, 'display'=>__('Проверка очереди календаря', 'wss-wcb-yandex-calendar')];
            return $schedules;
        });
        add_action(self::TICK, [$this, 'recover']);
        add_action(self::TICK, [$this, 'watch_slots'], 20);
        add_action('admin_post_wss_yc_retry', [$this, 'manual_retry']);
        add_action('admin_post_wss_yc_continue', [$this, 'manual_continue']);
        add_action('woocommerce_order_refunded', [$this, 'queue_items'], 30);
        add_action('woocommerce_saved_order_items', [$this, 'queue_items'], 30);
        add_action('init', static function () {
            if (!wp_next_scheduled(self::TICK)) {
                wp_schedule_event(time() + 60, 'wss_yc_interval', self::TICK);
            }
        });
        register_deactivation_hook(WSS_WCB_YC_FILE, static function () {
            wp_clear_scheduled_hook(self::TICK);
            wp_clear_scheduled_hook('wss_yc_next_page');
        });
        add_action('wss_yc_next_page', [$this, 'sync_future_batch']);
    }

    private function batch_rows(string $kind, int $cursor, string $today, int $limit): array
    {
        global $wpdb;
        if ($kind === 'items') {
            if (!class_exists('WSS_WooCommerce_Bookings')) {
                return [];
            }
            $slots = WSS_WooCommerce_Bookings::table_name();
            $sql = $wpdb->prepare(
                "SELECT DISTINCT m.order_item_id AS ref FROM {$wpdb->prefix}woocommerce_order_itemmeta m
                 JOIN {$slots} s ON s.id=CAST(m.meta_value AS UNSIGNED)
                 WHERE m.meta_key='_wss_booking_slot_id' AND m.order_item_id>%d AND s.slot_date>=%s
                 ORDER BY ref LIMIT %d", $cursor, substr($today, 0, 8), $limit
            );
        } else {
            $sql = $wpdb->prepare(
                "SELECT p.ID AS ref FROM {$wpdb->posts} p
                 WHERE p.post_type='wc_booking' AND p.ID>%d AND p.post_status NOT IN ('trash','auto-draft','inherit')
                 AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id=p.ID AND m.meta_key='_booking_start'
                 AND CAST(m.meta_value AS UNSIGNED)>=%d) ORDER BY p.ID LIMIT %d", $cursor, $today, $limit
            );
        }
        $rows = $wpdb->get_col($sql);
        if ($wpdb->last_error) {
            throw new RuntimeException('Calendar selection failed');
        }
        return array_map('intval', $rows);
    }

    public function schedule_future_sync()
    {
        return $this->page(true);
    }

    public function sync_future_batch($offset = 0): void
    {
        $this->page(false);
    }

    private function page(bool $start)
    {
        global $wpdb;
        if (!$this->is_pro()) {
            return new WP_Error('wss_wcb_yc_pro_required', __('Первичная синхронизация требует Pro.', 'wss-wcb-yandex-calendar'));
        }
        if (!$this->is_enabled() || !$this->has_required_settings(self::options())) {
            return new WP_Error('yc_settings', __('Проверьте настройки календаря и включите синхронизацию.', 'wss-wcb-yandex-calendar'));
        }
        $name = $this->lock_name(0, 'batch');
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,3)', $name)) !== '1') {
            return new WP_Error('yc_busy', __('Пакет уже обрабатывается.', 'wss-wcb-yandex-calendar'));
        }
        try {
            wp_cache_delete(self::RUN, 'options');
            wp_cache_delete('notoptions', 'options');
            $run = get_option(self::RUN);
            if (!$run || $run['done']) {
                if (!$start) {
                    return 0;
                }
                $run = ['kind'=>'posts','cursor'=>0,'today'=>$this->today_start_booking_value(),
                    'count'=>0,'done'=>false,'started'=>time(),'owner'=>get_current_user_id()];
                update_option(self::RUN, $run, false);
            }
            if ($run['owner'] && !user_can($run['owner'], 'manage_woocommerce')) {
                if (!$start || !current_user_can('manage_options')) {
                    return new WP_Error('yc_owner', __('У автора запуска больше нет прав.', 'wss-wcb-yandex-calendar'));
                }
                $run['owner'] = get_current_user_id();
            }
            $size = self::options()['batch_size'];
            $deadline = microtime(true) + 3;
            $initial = $run['count'];
            do {
                $rows = $this->batch_rows($run['kind'], $run['cursor'], $run['today'], min($size, 100 - ($run['count'] - $initial)));
                foreach ($rows as $ref) {
                    $id = $run['kind'] === 'items' ? 'item-' . $ref : $ref;
                    if (!$this->enqueue($id, 0)) {
                        throw new RuntimeException('Queue unavailable');
                    }
                    $run['cursor'] = $ref;
                    ++$run['count'];
                    if (microtime(true) >= $deadline) {
                        break 2;
                    }
                }
                if ($run['count'] - $initial >= 100) {
                    break;
                }
                if (count($rows) < $size) {
                    if ($run['kind'] === 'items') {
                        $run['done'] = true;
                        break;
                    }
                    $run['kind'] = 'items';
                    $run['cursor'] = 0;
                }
            } while ($run['count'] - $initial < 100);
            $run['updated'] = time();
            unset($run['error']);
            update_option(self::RUN, $run, false);
            if (!$run['done'] && !wp_next_scheduled('wss_yc_next_page')) {
                wp_schedule_single_event(time() + 5, 'wss_yc_next_page');
            }
            return $run['count'];
        } catch (Throwable $e) {
            if (isset($run) && is_array($run)) {
                $run['error'] = true;
                update_option(self::RUN, $run, false);
            }
            return new WP_Error('yc_batch', __('Обработка прервана. Проверьте очередь и продолжите.', 'wss-wcb-yandex-calendar'));
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    private function records(string $prefix, int $limit, int $before = 0): array
    {
        global $wpdb;
        $condition = $before ? $wpdb->prepare(' AND CAST(option_value AS UNSIGNED) <= %d', $before) : '';
        return $wpdb->get_results($wpdb->prepare(
            "SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name LIKE %s {$condition}
             ORDER BY option_id DESC LIMIT %d", $wpdb->esc_like($prefix) . '%', $limit
        ), ARRAY_A);
    }

    public function recover(): void
    {
        global $wpdb;
        if (!$this->is_enabled()) {
            return;
        }
        $run = get_option(self::RUN);
        if ($run && !$run['done'] && !wp_next_scheduled('wss_yc_next_page')) {
            $this->page(false);
        }
        foreach ($this->records('wss_yc_flight_', 50, time() - 120) as $row) {
            $id = $this->normalize_booking_id(substr($row['option_name'], strlen('wss_yc_flight_')));
            if (!$id) {
                continue;
            }
            $lock = $this->lock_name($id, 'write');
            if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== '1') {
                continue;
            }
            try {
                wp_cache_delete($row['option_name'], 'options');
                if ((int) get_option($row['option_name']) === (int) $row['option_value'] && $this->enqueue($id, 0)) {
                    delete_option($row['option_name']);
                }
            } finally {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        }
    }

    private function issue($id, string $text): void
    {
        update_option('wss_yc_issue_' . $id, ['id'=>$id, 'time'=>time(), 'text'=>$text], false);
    }

    public function manual_continue(): void
    {
        if (!current_user_can('manage_woocommerce') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die(esc_html__('Недостаточно прав', 'wss-wcb-yandex-calendar'), '', ['response'=>403]);
        }
        check_admin_referer('wss_yc_continue');
        $this->recover();
        $this->redirect_notice('info', __('Проверка прерванных заданий выполнена.', 'wss-wcb-yandex-calendar'));
    }

    public function manual_retry(): void
    {
        if (!current_user_can('manage_woocommerce') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die(esc_html__('Недостаточно прав', 'wss-wcb-yandex-calendar'), '', ['response'=>403]);
        }
        $id = $this->normalize_booking_id(is_string($_POST['ref'] ?? null) ? wp_unslash($_POST['ref']) : '');
        check_admin_referer('wss_yc_retry_' . $id);
        if (!$id || !$this->is_enabled() || !get_option('wss_yc_issue_' . $id)) {
            wp_die(esc_html__('Повтор недоступен', 'wss-wcb-yandex-calendar'), '', ['response'=>400]);
        }
        delete_option('wss_yc_overlap_' . $id);
        $ok = $this->enqueue($id, 0);
        $this->redirect_notice($ok ? 'success' : 'error', $ok ? __('Повтор поставлен в очередь с сохранением интервала ожидания.', 'wss-wcb-yandex-calendar') : __('Очередь недоступна.', 'wss-wcb-yandex-calendar'));
    }

    private function diagnostics(): void
    {
        $run = get_option(self::RUN);
        $url = admin_url('admin-post.php');
        echo '<h2>' . esc_html__('Диагностика синхронизации', 'wss-wcb-yandex-calendar') . '</h2>';
        if ($run) {
            $label = !empty($run['error']) ? __('Прервано', 'wss-wcb-yandex-calendar') :
                ($run['done'] ? __('Выборка завершена', 'wss-wcb-yandex-calendar') : __('Отбор бронирований', 'wss-wcb-yandex-calendar'));
            echo '<p>' . esc_html($label . ' · ' . (int) $run['count']) . '</p>';
        }
        echo '<form method="post" action="' . esc_url($url) . '"><input type="hidden" name="action" value="wss_yc_continue">';
        wp_nonce_field('wss_yc_continue');
        submit_button(__('Восстановить прерванные задания', 'wss-wcb-yandex-calendar'), 'secondary', 'submit', false);
        echo '</form>';
        $issues = $this->records('wss_yc_issue_', 30);
        if ($issues) {
            echo '<h3>' . esc_html__('Ошибки синхронизации', 'wss-wcb-yandex-calendar') . '</h3>';
        }
        foreach ($issues as $row) {
            $issue = maybe_unserialize($row['option_value']);
            $id = $issue['id'];
            echo '<form method="post" action="' . esc_url($url) . '"><p>' .
                esc_html('#' . $id . ' · ' . wp_date('Y-m-d H:i', $issue['time']) . ' · ' . $issue['text']) . ' ';
            echo '<input type="hidden" name="action" value="wss_yc_retry"><input type="hidden" name="ref" value="' . esc_attr($id) . '">';
            wp_nonce_field('wss_yc_retry_' . $id);
            submit_button(__('Повторить', 'wss-wcb-yandex-calendar'), 'secondary', 'submit', false);
            echo '</p></form>';
        }
    }
}
