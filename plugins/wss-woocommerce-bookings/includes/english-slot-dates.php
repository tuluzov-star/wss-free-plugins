<?php
/**
 * English-only presentation helper for WSS Bookings public date labels.
 *
 * The old Russian public/admin date format is retained in the main plugin.
 * English labels are always built using the WordPress site's timezone.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

function wss_wc_bookings_english_slot_date_label(string $date): string {
    // Do not accidentally normalize or reinterpret malformed slot keys.
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return $date;
    }

    $timezone = wp_timezone();
    $local_date = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $timezone);
    if (!$local_date || $local_date->format('Y-m-d') !== $date) {
        return $date;
    }

    return wp_date('D, j M Y', $local_date->getTimestamp(), $timezone);
}
