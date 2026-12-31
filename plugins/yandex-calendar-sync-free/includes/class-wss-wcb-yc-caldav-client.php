<?php
defined('ABSPATH') || exit;

class WSS_WCB_YC_CalDAV_Client
{
    private string $calendar_url;
    private string $email;
    private string $password;
    private int $timeout;

    public function __construct(string $calendar_url, string $email, string $password, int $timeout = 25)
    {
        $this->calendar_url = trailingslashit(trim($calendar_url));
        $this->email = trim($email);
        $this->password = $password;
        $this->timeout = $timeout;
    }

    public static function valid_url(string $url): bool
    {
        $parts = wp_parse_url($url);
        $hosts = apply_filters('wss_wcb_yc_caldav_hosts', ['caldav.yandex.ru', 'caldav.yandex.com']);
        return is_array($parts) && is_array($hosts) && filter_var($url, FILTER_VALIDATE_URL)
            && strtolower($parts['scheme'] ?? '') === 'https'
            && in_array(strtolower($parts['host'] ?? ''), $hosts, true)
            && ($parts['port'] ?? 443) === 443
            && !array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))
            && !preg_match('/[\x00-\x20\\\\]/', $url);
    }

    private function request(string $method, string $url, array $headers, string $body)
    {
        if (!self::valid_url($url)) {
            return new WP_Error('yc_url', __('Проверьте HTTPS-адрес календаря Яндекса.', 'wss-wcb-yandex-calendar'));
        }
        $response = wp_remote_request($url, [
            'limit_response_size' => $method === 'GET' ? 1048577 : null,
            'method' => $method, 'timeout' => $this->timeout, 'redirection' => 0,
            'sslverify' => true, 'reject_unsafe_urls' => true,
            'headers' => $headers + [
                'Authorization' => 'Basic ' . base64_encode($this->email . ':' . $this->password),
                'User-Agent' => 'WSS-WooCommerce-Bookings-Yandex-Calendar/' . WSS_WCB_YC_VERSION,
            ],
            'body' => $body,
        ]);
        if (is_wp_error($response)) {
            return new WP_Error('yc_transport', __('Ошибка соединения с CalDAV.', 'wss-wcb-yandex-calendar'), ['retry' => true]);
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if (in_array($code, $method === 'PUT' ? [200, 201, 204] : [200, 207], true)) {
            return $response;
        }
        $retry = trim((string) wp_remote_retrieve_header($response, 'retry-after'));
        $delay = ctype_digit($retry) ? (int) $retry : max(0, (int) strtotime($retry) - time());
        $msg = 'CalDAV HTTP ' . $code;
        if (in_array($code, [401, 403], true)) {
            $msg .= __('. Проверьте пароль приложения и права записи в календарь.', 'wss-wcb-yandex-calendar');
        } elseif (in_array($code, [409, 412], true)) {
            $msg .= __('. Конфликт события. Сверьте обе версии вручную.', 'wss-wcb-yandex-calendar');
        } elseif ($code >= 300 && $code < 400) {
            $msg .= __('. Укажите конечный HTTPS-адрес без перенаправления.', 'wss-wcb-yandex-calendar');
        }
        return new WP_Error('yc_http_' . $code, $msg, [
            'retry' => in_array($code, [0, 408, 429], true) || ($code >= 500 && $code < 600),
            'delay' => $delay,
        ]);
    }

    public function test_connection()
    {
        $r = $this->request('PROPFIND', $this->calendar_url, [
            'Depth' => '0', 'Content-Type' => 'application/xml; charset=utf-8',
        ], '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:"><d:prop><d:resourcetype/></d:prop></d:propfind>');
        if (is_wp_error($r)) {
            return $r;
        }
        $xml = wp_remote_retrieve_body($r);
        if (!class_exists('DOMDocument') || !$xml || strlen($xml) > 524288 || stripos($xml, '<!DOCTYPE') !== false) {
            return new WP_Error('yc_xml', __('Для проверки календаря нужен XML-ответ CalDAV и PHP DOM.', 'wss-wcb-yandex-calendar'));
        }
        $doc = new DOMDocument();
        if (@$doc->loadXML($xml, LIBXML_NONET)) {
            $xpath = new DOMXPath($doc);
            $xpath->registerNamespace('d', 'DAV:');
            $xpath->registerNamespace('c', 'urn:ietf:params:xml:ns:caldav');
            if ($xpath->query('/d:multistatus/d:response/d:propstat[contains(d:status," 200 ")]/d:prop/d:resourcetype/c:calendar')->length) {
                return true;
            }
        }
        return new WP_Error('yc_not_calendar', __('CalDAV не подтвердил тип ресурса. Проверьте адрес календаря.', 'wss-wcb-yandex-calendar'));
    }


    // Accept only the same event, ignoring transport folding and generated timestamps.
    private function comparable(string $body): string
    {
        $body = str_replace("\r\n", "\n", $body);
        $body = preg_replace("/\n[ \t]/", '', $body);
        return preg_replace('/^(DTSTAMP|CREATED|LAST-MODIFIED):[0-9]{8}T[0-9]{6}Z$/m', '$1:', rtrim($body, "\n"));
    }

    private function reconcile(string $url, string $ics, WP_Error $failure)
    {
        $remote = $this->request('GET', $url, ['Accept'=>'text/calendar'], '');
        if (is_wp_error($remote) || (int) wp_remote_retrieve_response_code($remote) !== 200) {
            return $failure;
        }
        $tag = trim((string) wp_remote_retrieve_header($remote, 'etag'));
        $body = wp_remote_retrieve_body($remote);
        if (!preg_match('/^"[\x21\x23-\x7e]*"$/D', $tag) || !is_string($body) || strlen($body) > 1048576
            || strpos($ics, "BEGIN:VCALENDAR\r\n") !== 0 || $this->comparable($ics) !== $this->comparable($body)) {
            return $failure;
        }
        return ['url'=>$url, 'etag'=>$tag, 'code'=>200];
    }


    public function put_event(string $uid, string $ics, string $etag = '', string $previous_url = '')
    {
        $url = $this->calendar_url . rawurlencode($uid) . '.ics';
        $headers = ['Content-Type' => 'text/calendar; charset=utf-8'];
        if ($previous_url !== '' && $url === $previous_url) {
            if (!preg_match('/^"[\x21\x23-\x7e]*"$/D', $etag)) {
                return new WP_Error('yc_no_etag', __('Нет сильного ETag. Сверьте событие с календарём вручную.', 'wss-wcb-yandex-calendar'));
            }
            $headers['If-Match'] = $etag;
        } else {
            $headers['If-None-Match'] = '*';
        }
        $r = $this->request('PUT', $url, $headers, $ics);
        if (is_wp_error($r)) {
            return $r->get_error_code() === 'yc_http_412' ? $this->reconcile($url, $ics, $r) : $r;
        }
        return [
            'url' => $url, 'etag' => trim((string) wp_remote_retrieve_header($r, 'etag')),
            'code' => wp_remote_retrieve_response_code($r),
        ];
    }
}
