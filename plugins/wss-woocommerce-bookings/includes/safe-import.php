<?php
defined('ABSPATH') || exit;

trait WSS_Booking_Import {
    private $import_group = [];
    private $shared_limits = [];
    private $windows = [];

    // Keep the product transaction intact while bounding PHP memory by date range.
    private function window_plan(int $pid, int $months): array {
        $rules = get_post_meta($pid, '_wc_booking_availability', true);
        if (!is_array($rules) || count($rules) !== 1) {
            return [];
        }
        $rule = reset($rules);
        if (!is_array($rule) || ($rule['type'] ?? '') !== 'custom:daterange' || !$this->wc_booking_rule_is_bookable($rule)) {
            return [];
        }
        $dates = $this->get_dates_from_wc_booking_rule($rule, $months);
        $ranges = $this->get_time_ranges_from_wc_booking_rule($rule, $this->get_wc_booking_duration_minutes($pid));
        if (!$dates || !$ranges || count($dates)*count($ranges)<15000) {
            return [];
        }
        $today = current_time('Y-m-d');
        $future = array_values(array_filter($dates, static fn($d)=>$d >= $today));
        return ['dates'=>$future,'times'=>$ranges,'expired'=>(count($dates)-count($future))*count($ranges)];
    }

    private function write_windows(int $pid, int $capacity): int {
        global $wpdb;
        $table = self::table_name();
        $plan = $this->windows[$pid];
        $dates = $plan['dates'];
        $ranges = $plan['times'];
        $today = current_time('Y-m-d');
        $now = current_time('mysql');
        $first = $dates[0] ?? $today;
        $last = $dates ? end($dates) : '0001-01-01';
        $cursor = 0;
        do {
            $outside = $wpdb->get_results($wpdb->prepare(
                "SELECT id,product_id,booked,status FROM {$table} WHERE product_id=%d AND id>%d AND slot_date>=%s AND (slot_date<%s OR slot_date>%s) ORDER BY id LIMIT 500 FOR UPDATE",
                $pid,$cursor,$today,$first,$last));
            if ($wpdb->last_error) {
                throw new RuntimeException('lock');
            }
            foreach ($outside as $row) {
                $cursor = (int)$row->id;
                $this->close_unused_row($row);
            }
        } while (count($outside)===500);

        foreach (array_chunk($dates,max(1,intdiv(500,count($ranges)))) as $days) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$table} WHERE product_id=%d AND slot_date BETWEEN %s AND %s FOR UPDATE",
                $pid,$days[0],end($days)));
            if ($wpdb->last_error) {
                throw new RuntimeException('lock');
            }
            foreach ($rows as $row) {
                $key = $pid.'|'.$row->slot_date.'|'.$row->start_time;
                if (isset($this->import_rows[$key])) {
                    throw new RuntimeException('duplicate');
                }
                $this->import_rows[$key] = $row;
            }
            $values = [];
            foreach ($days as $day) {
                foreach ($ranges as $time) {
                    if (!$this->match_slot($pid,$day,$time['start'],$time['end'],$capacity)) {
                        $values[] = $wpdb->prepare("(%d,%s,%s,%s,%d,0,'open',%s,%s,%s)",
                            $pid,$day,$time['start'],$time['end'],$capacity,'Импортировано из WooCommerce Bookings',$now,$now);
                    }
                }
            }
            if ($values && count($values)!==$wpdb->query("INSERT INTO {$table} (product_id,slot_date,start_time,end_time,capacity,booked,status,note,created_at,updated_at) VALUES ".implode(',',$values))) {
                throw new RuntimeException('insert');
            }
            foreach ($rows as $row) {
                $key = $pid.'|'.$row->slot_date.'|'.$row->start_time;
                if (!isset($this->import_seen[$key])) {
                    $this->close_unused_row($row);
                }
            }
            foreach ($days as $day) {
                foreach ($ranges as $time) {
                    unset($this->import_seen[$pid.'|'.$day.'|'.$time['start']]);
                }
            }
            foreach ($rows as $row) {
                unset($this->import_rows[$pid.'|'.$row->slot_date.'|'.$row->start_time]);
            }
        }
        return count($dates)*count($ranges);
    }

    private function close_unused_row($row): void {
        global $wpdb;
        if ($row->booked) {
            throw new RuntimeException('occupied');
        }
        if ($row->status==='open') {
            $this->reopen[$row->product_id][$row->id] = true;
        }
        if ($row->status!=='closed' && $wpdb->update(self::table_name(),['status'=>'closed'],['id'=>$row->id])===false) {
            throw new RuntimeException('close');
        }
    }

    private function counter_rows(int $pid): Generator {
        global $wpdb;
        $table = self::table_name();
        $cursor = 0;
        do {
            $page = $wpdb->get_results($wpdb->prepare("SELECT id,booked,capacity FROM {$table} WHERE product_id=%d AND id>%d ORDER BY id LIMIT 1000 FOR UPDATE",$pid,$cursor));
            if ($wpdb->last_error) {
                throw new RuntimeException('read');
            }
            foreach ($page as $row) {
                $cursor = (int)$row->id;
                yield $row;
            }
        } while (count($page)===1000);
    }

    // A shared resource is partitioned only when every owner is in one transaction.
    private function resource_share($product, array $owners, int $qty): int {
        $owners = array_values(array_unique(array_map('intval',$owners)));
        sort($owners,SORT_NUMERIC);
        $pid = $product->get_id();
        $rank = array_search($pid,$owners,true);
        if ($rank===false || !$owners || $qty<count($owners)) {
            throw new RuntimeException('resources');
        }
        if (count($owners)===1) {
            return $qty;
        }
        if (count($product->get_resource_ids())!==1 || array_diff($owners,$this->import_group)
            || $product->get_buffer_period() || !in_array($product->get_duration_unit(),['minute','hour'],true)) {
            throw new RuntimeException('shared_group');
        }
        foreach ($owners as $owner) {
            $peer = wc_get_product($owner);
            if (!$peer instanceof WC_Product_Booking || !$peer->get_has_resources()
                || $peer->get_resource_ids()!=$product->get_resource_ids()
                || $peer->get_resources_assignment()!=='automatic') {
                throw new RuntimeException('shared_group');
            }
        }
        $this->shared_limits[$pid] = intdiv($qty,count($owners)) + (int)($rank < $qty%count($owners));
        return $this->shared_limits[$pid];
    }

    private function validate_shares(): void {
        global $wpdb;
        $table = self::table_name();
        foreach ($this->shared_limits as $pid=>$limit) {
            $conflict = $wpdb->get_var($wpdb->prepare(
                "SELECT 1 FROM {$table} a LEFT JOIN {$table} b ON b.product_id=a.product_id AND b.slot_date=a.slot_date
                AND b.id<>a.id AND (b.status='open' OR b.booked>0) AND b.start_time<a.end_time AND b.end_time>a.start_time
                WHERE a.product_id=%d AND a.slot_date>=%s AND (a.status='open' OR a.booked>0)
                AND (a.capacity>%d OR b.id IS NOT NULL) LIMIT 1",$pid,current_time('Y-m-d'),$limit));
            if ($conflict || $wpdb->last_error) {
                throw new RuntimeException('shared_overlap');
            }
            if ((int)get_post_meta($pid,'_wss_pool_quota',true)!==$limit && !update_post_meta($pid,'_wss_pool_quota',$limit)) {
                throw new RuntimeException('metadata');
            }
        }
    }

    private function check_pool_limit($row, int $delta): void {
        global $wpdb;
        $pid = (int)$row->product_id;
        $limit = (int)$wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='_wss_pool_quota' FOR UPDATE",$pid));
        if ($wpdb->last_error) {
            throw new RuntimeException('pool');
        }
        if (!$limit) {
            return;
        }
        $table = self::table_name();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT booked FROM {$table} WHERE product_id=%d AND slot_date=%s AND start_time<%s AND end_time>%s FOR UPDATE",
            $pid,$row->slot_date,$row->end_time,$row->start_time));
        if ($wpdb->last_error || count($rows)<1 || array_sum(array_column($rows,'booked')) + $delta > $limit) {
            throw new RuntimeException('pool');
        }
        return;
    }


    private $importing = false;
    private $import_seen = [];
    private $import_rows = [];
    private $import_counts = [];
    private $reopen = [];

    private function import_links(): array {
        global $wpdb;
        $t = self::table_name();
        $q = "FROM {$wpdb->prefix}woocommerce_order_itemmeta m
            JOIN {$wpdb->prefix}woocommerce_order_items i ON i.order_item_id=m.order_item_id
            LEFT JOIN {$t} s ON s.id=CAST(m.meta_value AS UNSIGNED)
            LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta p ON p.order_item_id=i.order_item_id AND p.meta_key='_product_id'
            WHERE m.meta_key='_wss_booking_slot_id' AND (s.id IS NULL OR p.meta_value IS NULL OR s.product_id<>CAST(p.meta_value AS UNSIGNED))";
        $bad = [];
        $cursor = 0;
        do {
            $ids = $wpdb->get_col("SELECT DISTINCT i.order_id {$q} AND i.order_id>{$cursor} ORDER BY i.order_id LIMIT 100");
            if ($wpdb->last_error) {
                throw new RuntimeException('links');
            }
            foreach ($ids as $id) {
                $cursor = (int)$id;
                $order = wc_get_order($id);
                if ($order && !$order instanceof WC_Order_Refund && !$order->has_status(['cancelled','failed','refunded','trash'])) {
                    $bad[] = (int) $id;
                }
            }
        } while (count($ids) === 100 && count($bad) < 20);
        return array_slice($bad, 0, 20);
    }

    private function import_wc_bookings_schedule(int $months, int $only = 0): array {
        global $wpdb;
        $table = self::table_name();
        $name = 'wss-import-' . md5(DB_NAME . ':' . $table);
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $name)) !== '1') {
            throw new RuntimeException('busy');
        }
        $active = false;
        $products = [];
        $request = ['months'=>$months,'started'=>time(),'state'=>'running'];
        $this->import_seen = $this->import_rows = $this->import_counts = $this->reopen = [];
        try {
            if ((string) $wpdb->get_var('SELECT @@session.in_transaction') !== '0') {
                throw new RuntimeException('transaction');
            }
            foreach ([$table,$wpdb->postmeta,$wpdb->options] as $target) {
                $engine = $wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $target));
                if (strtoupper((string)$engine) !== 'INNODB') {
                    throw new RuntimeException('storage');
                }
            }
            update_option('wss_booking_import_state', $request, false);
            $products = $only ? [$only] : $this->get_wc_booking_product_ids_for_import();
            if ($only && (!$this->is_active_product($only) || get_post_type($only)!=='product'
                || (!has_term('booking','product_type',$only) && !metadata_exists('post',$only,'_wc_booking_availability')
                    && !metadata_exists('post',$only,'_wc_booking_duration') && !metadata_exists('post',$only,'_wc_booking_qty')
                    && !metadata_exists('post',$only,'_wc_booking_has_persons')))) {
                throw new RuntimeException('source');
            }
            if ($wpdb->last_error || $this->import_links()) {
                throw new RuntimeException('links');
            }
            if ($wpdb->query('START TRANSACTION') === false) {
                throw new RuntimeException('transaction');
            }
            $active = $this->importing = true;
            $this->import_group = $products;
            foreach ($products as $pid) {
                wp_cache_delete($pid,'post_meta');
                $this->reopen[$pid] = (array)(get_post_meta($pid, '_wss_import_closed', true) ?: []);
                $plan = $this->window_plan($pid,$months);
                if ($plan) {
                    $this->windows[$pid] = $plan;
                    continue;
                }
                $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE product_id=%d ORDER BY id FOR UPDATE",$pid));
                if ($wpdb->last_error) {
                    throw new RuntimeException('lock');
                }
                foreach ($rows as $row) {
                    $key = $pid.'|'.$row->slot_date.'|'.$row->start_time;
                    if (isset($this->import_rows[$key])) {
                        throw new RuntimeException('duplicate');
                    }
                    $this->import_rows[$key] = $row;
                }
            }
            if ($this->import_links()) {
                throw new RuntimeException('links');
            }
            $result = $this->apply_schedule($months,$products);
            $this->finish_import($products);
            $this->validate_shares();
            foreach ($products as $pid) {
                if (!isset($this->shared_limits[$pid]) && metadata_exists('post',$pid,'_wss_pool_quota')
                    && !delete_post_meta($pid,'_wss_pool_quota')) {
                    throw new RuntimeException('metadata');
                }
            }
            if ((string)$wpdb->get_var('SELECT @@session.in_transaction') !== '1' || false === $wpdb->query('COMMIT')) {
                throw new RuntimeException('commit');
            }
            $active = false;
            $request['state'] = 'done';
            update_option('wss_booking_import_state',$request,false);
            set_transient(self::IMPORT_REPORT_TRANSIENT,$result['report'],HOUR_IN_SECONDS);
            return $result;
        } catch (Throwable $e) {
            if ($active) {
                $wpdb->query('ROLLBACK');
            }
            $request['state'] = 'failed';
            update_option('wss_booking_import_state',$request,false);
            throw $e;
        } finally {
            $this->importing = false;
            $this->windows = $this->import_group = $this->shared_limits = [];
            $this->import_seen = $this->import_rows = $this->import_counts = $this->reopen = [];
            foreach ($products as $pid) {
                wp_cache_delete($pid,'post_meta');
            }
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name));
        }
    }

    private function match_slot($pid,$date,$start,$end,$capacity): bool {
        global $wpdb;
        $key = $pid.'|'.$date.'|'.$start;
        if (isset($this->import_seen[$key])) {
            if ($this->import_seen[$key] !== $end) {
                throw new RuntimeException('duplicate');
            }
            return true;
        }
        $this->import_seen[$key] = $end;
        $old = $this->import_rows[$key] ?? null;
        if (!$old) {
            return false;
        }
        if ($capacity < $old->booked || ($old->end_time !== $end && $old->booked)) {
            throw new RuntimeException('occupied');
        }
        $values = ['capacity'=>$capacity,'end_time'=>$end];
        if (isset($this->reopen[$pid][$old->id])) {
            $values['status'] = 'open';
            unset($this->reopen[$pid][$old->id]);
        }
        if (!isset($values['status']) && (int)$old->capacity === $capacity && $old->end_time === $end) {
            return true;
        }
        if ($wpdb->update(self::table_name(),$values,['id'=>$old->id]) === false) {
            throw new RuntimeException('update');
        }
        return true;
    }

    private function finish_import(array $products): void {
        global $wpdb;
        $t = self::table_name();
        foreach ($this->import_rows as $key=>$row) {
            if (!isset($this->import_seen[$key]) && $row->slot_date >= current_time('Y-m-d')) {
                $this->close_unused_row($row);
            }
        }
        foreach ($products as $pid) {
            $rows = $this->counter_rows($pid);
            $closed = $this->reopen[$pid];
            if ($closed !== (get_post_meta($pid,'_wss_import_closed',true) ?: []) && !update_post_meta($pid,'_wss_import_closed',$closed)) {
                throw new RuntimeException('closed');
            }
            $previous = get_post_meta($pid,'_wss_import_quantities',true);
            $next = [];
            foreach ($rows as $row) {
                $id = (int)$row->id;
                $qty = (int)($this->import_counts[$id] ?? 0);
                if ($qty) {
                    $next[$id] = $qty;
                }
                $old = (int)($previous[$id] ?? 0);
                // Never guess the split of pre-RC4 mixed reservations.
                if (!is_array($previous) && $row->booked && $qty) {
                    if ((int)$row->booked !== $qty || $this->has_order_link($id)) {
                        throw new RuntimeException('baseline');
                    }
                    $old = $qty;
                }
                $total = (int)$row->booked - $old + $qty;
                if ($total < $qty || $total > $row->capacity) {
                    throw new RuntimeException('capacity');
                }
                if ($total !== (int)$row->booked && $wpdb->update($t,['booked'=>$total],['id'=>$id]) !== 1) {
                    throw new RuntimeException('counter');
                }
            }
            if ($next !== $previous && !update_post_meta($pid,'_wss_import_quantities',$next)) {
                throw new RuntimeException('metadata');
            }
        }
    }

    private function has_order_link(int $id): bool {
        global $wpdb;
        $found = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE meta_key='_wss_booking_slot_id' AND meta_value=%s LIMIT 1",(string)$id));
        return $found || $wpdb->last_error;
    }

    private function remove_unused(string $condition): int {
        global $wpdb;
        $table = self::table_name();
        return (int)$wpdb->query("DELETE FROM {$table} WHERE booked=0 AND ({$condition}) AND NOT EXISTS
            (SELECT 1 FROM {$wpdb->prefix}woocommerce_order_itemmeta m WHERE m.meta_key='_wss_booking_slot_id' AND m.meta_value=CAST({$table}.id AS CHAR))");
    }
}

