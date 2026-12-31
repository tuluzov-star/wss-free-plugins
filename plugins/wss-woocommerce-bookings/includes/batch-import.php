<?php
defined('ABSPATH') || exit;

trait WSS_Booking_Batch {
    private const BATCH = 'wss_booking_batch_v5';

    private function batch_lock(bool $take): bool {
        global $wpdb;
        $fn = $take ? 'GET_LOCK(%s,0)' : 'RELEASE_LOCK(%s)';
        return '1' === (string)$wpdb->get_var($wpdb->prepare("SELECT $fn", 'wss-batch-'.md5(DB_NAME.self::table_name())));
    }

    private function save_batch(array $job): void {
        $job['updated'] = time();
        if (!update_option(self::BATCH, $job, false) && get_option(self::BATCH) !== $job) {
            throw new RuntimeException('checkpoint');
        }
    }

    private function queue_import(int $months, bool $resume): void {
        if (!current_user_can('manage_woocommerce') || !$this->batch_lock(true)) {
            throw new RuntimeException('busy');
        }
        try {
            $job = get_option(self::BATCH, []);
            if ($resume) {
                if (!in_array($job['state'] ?? '', ['running','failed'], true)) {
                    throw new RuntimeException('missing');
                }
            } else {
                if (($job['state'] ?? '') === 'running') {
                    throw new RuntimeException('busy');
                }
                $ids = array_values(array_unique($this->get_wc_booking_product_ids_for_import()));
                if (!$ids) {
                    throw new RuntimeException('empty');
                }
                $job = ['ids'=>$ids,'months'=>$months,'cursor'=>0,'slots'=>0,'skipped'=>0];
            }
            if (!wp_next_scheduled(self::BATCH) && !wp_schedule_event(time()+1,'wss_minute',self::BATCH)) {
                throw new RuntimeException('cron');
            }
            $job['owner'] = get_current_user_id();
            $job['state'] = 'running';
            $job['error'] = '';
            $job['attempt'] = 0;
            $this->save_batch($job);
        } finally {
            $this->batch_lock(false);
        }
    }

    public function batch_tick(): void {
        if (!$this->batch_lock(true)) {
            return;
        }
        try {
            $job = get_option(self::BATCH, []);
            if (($job['state'] ?? '') !== 'running') {
                wp_clear_scheduled_hook(self::BATCH);
                return;
            }
            $until = microtime(true)+10;
            try {
                if (!$this->is_pro_active() || !user_can($job['owner'],'manage_woocommerce')) {
                    throw new RuntimeException('permission');
                }
                for ($n=0; $n<5 && microtime(true)<$until; $n++) {
                    $pid = (int)$job['ids'][$job['cursor']];
                    if (++$job['attempt'] > 3) {
                        throw new RuntimeException('interrupted');
                    }
                    $this->save_batch($job);
                    $result = $this->import_wc_bookings_schedule($job['months'], $pid);
                    $job['slots'] += $result['slots'];
                    $job['skipped'] += $result['skipped_rules'] + $result['ignored_generic_rules'];
                    $job['attempt'] = 0;
                    if (++$job['cursor'] === count($job['ids'])) {
                        $job['state'] = 'done';
                    }
                    $this->save_batch($job);
                    if ($job['state'] === 'done') {
                        break;
                    }
                }
            } catch (Throwable $e) {
                $job = get_option(self::BATCH);
                $job['state'] = 'failed';
                $job['error'] = $e instanceof RuntimeException && preg_match('/^[a-z_]{1,24}$/D',$e->getMessage()) ? $e->getMessage() : 'import';
                $this->save_batch($job);
            }
            if ($job['state'] !== 'running') {
                wp_clear_scheduled_hook(self::BATCH);
            }
        } finally {
            $this->batch_lock(false);
        }
    }

    public static function batch_summary(): string {
        $job = get_option(self::BATCH, []);
        if (!$job) {
            return '';
        }
        $pid = $job['ids'][$job['cursor']] ?? 0;
        return sprintf('WP-Cron · %s · %d/%d · %d слотов · пропущено правил %d · %s %s',
            $job['state'], $job['cursor'], count($job['ids']), $job['slots'], $job['skipped'],
            $pid ? '#'.(int)$pid : '', $job['error']);
    }
}
