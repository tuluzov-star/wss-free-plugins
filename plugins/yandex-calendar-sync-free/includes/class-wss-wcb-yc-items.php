<?php
defined('ABSPATH') || exit;

trait WSS_YC_Items
{
    private function is_item($id): bool
    {
        return is_string($id) && preg_match('/^item-[1-9][0-9]{0,17}$/D', $id);
    }

    private function meta($id, $key, $single = true)
    {
        return $this->is_item($id) ? wc_get_order_item_meta((int) substr($id, 5), $key, true) : get_post_meta($id, $key, true);
    }

    private function save_meta($id, $key, $value)
    {
        if ($this->is_item($id) && $key === '_wss_yandex_calendar_etag') {
            // WooCommerce handles slashing internally for order items.
            $value = wp_unslash($value);
        }
        return $this->is_item($id) ? wc_update_order_item_meta((int) substr($id, 5), $key, $value) : update_post_meta($id, $key, $value);
    }

    private function remove_meta($id, $key)
    {
        return $this->is_item($id) ? wc_delete_order_item_meta((int) substr($id, 5), $key) : delete_post_meta($id, $key);
    }

    public function queue_items($order_id): void
    {
        if (!$this->is_enabled() || !class_exists('WSS_WooCommerce_Bookings')) {
            return;
        }
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            return;
        }
        foreach ($order->get_items() as $id => $item) {
            if ($item->get_meta('_wss_booking_slot_id', true)) {
                $this->queue_booking_sync('item-' . $id);
            }
        }
    }


    private function slot_stamp($slot): string
    {
        return implode('|', [$slot->id, $slot->product_id, $slot->slot_date, $slot->start_time, $slot->end_time]);
    }

    // Some slot imports bypass WooCommerce hooks. Revisit linked items in bounded pages.
    public function watch_slots(): void
    {
        global $wpdb;
        if (!$this->is_enabled() || !class_exists('WSS_WooCommerce_Bookings')) {
            return;
        }
        $table = WSS_WooCommerce_Bookings::table_name();
        $meta = $wpdb->prefix . 'woocommerce_order_itemmeta';
        $cursor = (int) get_option('wss_yc_slot_cursor', 0);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT a.order_item_id AS ref,s.id,s.product_id,s.slot_date,s.start_time,s.end_time
             FROM {$meta} a JOIN {$meta} u ON u.order_item_id=a.order_item_id AND u.meta_key='_wss_yandex_calendar_uid'
             JOIN {$table} s ON s.id=CAST(a.meta_value AS UNSIGNED)
             WHERE a.meta_key='_wss_booking_slot_id' AND a.order_item_id>%d AND s.slot_date>=%s
             ORDER BY a.order_item_id LIMIT 100", $cursor, wp_date('Y-m-d', null, $this->event_timezone())
        ));
        if ($wpdb->last_error || !is_array($rows)) {
            return;
        }
        foreach ($rows as $slot) {
            $cursor = (int) $slot->ref;
            $ref = 'item-' . $cursor;
            if ($this->meta($ref, '_wss_yc_slot_stamp') !== $this->slot_stamp($slot)
                && !get_option('wss_yc_issue_' . $ref) && !$this->meta($ref, '_wss_yc_retry')
                && !get_option('wss_yc_flight_' . $ref)) {
                $this->queue_booking_sync($ref);
            }
        }
        update_option('wss_yc_slot_cursor', count($rows) === 100 ? $cursor : 0, false);
    }

    private function send_item(string $ref)
    {
        global $wpdb;
        if (!class_exists('WSS_WooCommerce_Bookings')) {
            return new WP_Error('yc_engine', __('WSS WooCommerce Bookings отключён.', 'wss-wcb-yandex-calendar'));
        }
        $id = (int) substr($ref, 5);
        $item = WC_Order_Factory::get_order_item($id);
        $order = $item instanceof WC_Order_Item_Product ? $item->get_order() : false;
        if (!$order instanceof WC_Order) {
            return new WP_Error('yc_item', __('Позиция заказа недоступна.', 'wss-wcb-yandex-calendar'));
        }
        $table = WSS_WooCommerce_Bookings::table_name();
        $slot = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id=%d", (int) $item->get_meta('_wss_booking_slot_id', true)));
        if (!$slot || (int) $slot->product_id !== (int) $item->get_product_id()) {
            return new WP_Error('yc_slot', __('Проверьте товар и слот.', 'wss-wcb-yandex-calendar'));
        }
        $times = [];
        foreach ([$slot->start_time, $slot->end_time] as $clock) {
            $value = $slot->slot_date . ' ' . $clock;
            $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $this->event_timezone());
            if (!$date || $date->format('Y-m-d H:i:s') !== $value) {
                return new WP_Error('yc_time', __('Проверьте время слота.', 'wss-wcb-yandex-calendar'));
            }
            $times[] = $date;
        }
        if ($times[1] <= $times[0]) {
            $times[1] = $times[1]->modify('+1 day');
        }
        if (!$this->is_current_or_future($times[0]->getTimestamp())) {
            return new WP_Error('wss_wcb_yc_past_booking', __('Прошедшее бронирование.', 'wss-wcb-yandex-calendar'));
        }
        $qty = max(0, (int) $item->get_quantity() - absint($order->get_qty_refunded_for_item($id)));
        $cancelled = !$qty || !in_array($order->get_status(), self::options()['active_statuses'], true);
        if ($cancelled && !$this->meta($ref, '_wss_yandex_calendar_uid')) {
            return new WP_Error('wss_wcb_yc_not_active', __('Неактивный заказ.', 'wss-wcb-yandex-calendar'));
        }
        if ($cancelled && !$this->is_pro()) {
            return new WP_Error('wss_wcb_yc_cancel_pro_required', __('Для отмены требуется Pro.', 'wss-wcb-yandex-calendar'));
        }
        $data = ['start'=>$times[0]->getTimestamp(), 'end'=>$times[1]->getTimestamp(), 'name'=>$item->get_name(), 'qty'=>$qty];
        $sent = $this->deliver($ref, $this->build_event_data($data, $ref, $order, $cancelled));
        if ($sent === true) {
            $this->save_meta($ref, '_wss_yc_slot_stamp', $this->slot_stamp($slot));
        }
        return $sent;
    }
}
