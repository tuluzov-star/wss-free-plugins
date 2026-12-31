<?php
if (!defined('ABSPATH')) {
    exit;
}

class WSS_WCB_YC_ICS_Builder
{
    public static function build(array $event): string
    {
        $now = gmdate('Ymd\THis\Z');
        $zone = trim((string) ($event['timezone'] ?? 'Europe/Moscow'));
        // Numeric offsets have no named timezone definition. Send the actual instant in UTC.
        $fixed = self::is_fixed_offset($zone);
        $tzid = $fixed ? 'UTC' : self::normalize_tzid($zone);

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//WSS//WooCommerce Bookings Yandex Calendar//RU',
            'CALSCALE:GREGORIAN',
            'X-WR-TIMEZONE:' . $tzid,
            'BEGIN:VEVENT',
            'UID:' . self::escape_text($event['uid']),
            'DTSTAMP:' . $now,
            'CREATED:' . ($event['created_utc'] ?? $now),
            'LAST-MODIFIED:' . $now,
            'DTSTART' . self::date_value((int) $event['start_ts'], $tzid, $fixed),
            'DTEND' . self::date_value((int) $event['end_ts'], $tzid, $fixed),
            'SUMMARY:' . self::escape_text($event['summary']),
            'DESCRIPTION:' . self::escape_text($event['description']),
            !empty($event['cancelled']) ? 'STATUS:CANCELLED' : 'STATUS:CONFIRMED',
            !empty($event['cancelled']) ? 'TRANSP:TRANSPARENT' : 'TRANSP:OPAQUE',
        ];

        if (!empty($event['cancelled'])) {
            $lines[] = 'CATEGORIES:' . self::escape_text(__( 'Отменено', 'wss-wcb-yandex-calendar' ));
        }

        $lines[] = 'END:VEVENT';
        $lines[] = 'END:VCALENDAR';

        $folded = array_map([self::class, 'fold_line'], $lines);
        return implode("\r\n", $folded) . "\r\n";
    }

    public static function is_fixed_offset(string $zone): bool
    {
        return preg_match('/^[+-](?:(?:0[0-9]|1[0-3]):[0-5][0-9]|14:00)$/D', $zone) === 1;
    }

    private static function date_value(int $timestamp, string $tzid, bool $fixed): string
    {
        if ($timestamp <= 0) {
            $timestamp = time();
        }

        if ($fixed) {
            return ':' . gmdate('Ymd\THis\Z', $timestamp);
        }

        try {
            $timezone = new DateTimeZone($tzid);
        } catch (Throwable $e) {
            $timezone = new DateTimeZone('Europe/Moscow');
        }

        $dt = new DateTimeImmutable('@' . $timestamp);
        return ';TZID=' . $tzid . ':' . $dt->setTimezone($timezone)->format('Ymd\THis');
    }

    private static function normalize_tzid(string $tzid): string
    {
        $tzid = trim($tzid);
        if ($tzid === '') {
            return 'Europe/Moscow';
        }

        try {
            new DateTimeZone($tzid);
            return preg_replace('/[^A-Za-z0-9_\/\-+]/', '', $tzid) ?: 'Europe/Moscow';
        } catch (Throwable $e) {
            return 'Europe/Moscow';
        }
    }

    private static function escape_text(string $value): string
    {
        $value = wp_strip_all_tags($value);
        $value = str_replace("\r\n", "\n", $value);
        $value = str_replace("\r", "\n", $value);
        $value = str_replace('\\', '\\\\', $value);
        $value = str_replace(';', '\;', $value);
        $value = str_replace(',', '\,', $value);
        $value = str_replace("\n", '\\n', $value);
        return $value;
    }

    private static function fold_line(string $line): string
    {
        $parts = [];
        $limit = 75;
        while (strlen($line) > $limit) {
            $cut = $limit;
            while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
                --$cut;
            }
            $cut = $cut ?: $limit;
            $parts[] = substr($line, 0, $cut);
            $line = substr($line, $cut);
            $limit = 74; // Continuation begins with a space.
        }
        $parts[] = $line;
        return implode("\r\n ", $parts);
    }
}
