<?php
/** Optional bounded thumbnail generation for staging sites without local originals. */
defined('ABSPATH') || exit;

final class WSS_Search_Thumbnails {
    public const OPTION = 'wss_search_thumbnail_settings';
    private static int $requested_size = 300;

    public static function settings(): array {
        return self::sanitize(get_option(self::OPTION, []));
    }

    public static function sanitize($raw): array {
        $raw = is_array($raw) ? $raw : [];
        $source = is_string($raw['source'] ?? null) ? trim($raw['source']) : '';
        $url = wp_parse_url($source);
        if ($source !== '' && (!is_array($url) || ($url['scheme'] ?? '') !== 'https'
            || empty($url['host']) || isset($url['user']) || isset($url['pass'])
            || isset($url['port']) || isset($url['query']) || isset($url['fragment'])
            || !in_array($url['path'] ?? '', ['', '/'], true))) {
            $source = '';
        }
        return [
            'source' => $source !== '' ? untrailingslashit(esc_url_raw($source)) : '',
            'enabled' => ($source !== '' && !empty($raw['enabled'])) ? 1 : 0,
            'refresh_hours' => in_array((int)($raw['refresh_hours'] ?? 24), [24,168,720], true) ? (int)($raw['refresh_hours'] ?? 24) : 24,
        ];
    }

    public static function enabled(): bool {
        $s = self::settings();
        return !empty($s['enabled']) && $s['source'] !== '';
    }

    private static function size(int $size): int { return $size <= 100 ? 100 : 300; }

    private static function cache_file(int $id, int $size): array {
        $mime = (string)get_post_mime_type($id);
        $ext = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp'][$mime] ?? '';
        if ($ext === '') return [];
        $upload = wp_get_upload_dir();
        if (!empty($upload['error']) || empty($upload['basedir']) || empty($upload['baseurl'])) return [];
        $salt = substr(hash('sha256', (string)wp_get_attachment_url($id).'|'.self::settings()['source'].'|'.(string)get_post_modified_time('U',true,$id)), 0, 12);
        $name = sprintf('%d-%d-%s.%s', $id, $size, $salt, $ext);
        return [
            'path' => trailingslashit($upload['basedir']).'wss-search-thumbs/'.$name,
            'url' => trailingslashit($upload['baseurl']).'wss-search-thumbs/'.$name,
            'mime' => $mime,
        ];
    }

    /** Refresh checks are lazy: no remote HTTP requests while the file is fresh. */
    private static function refresh_seconds(): int {
        return self::settings()['refresh_hours'] * HOUR_IN_SECONDS;
    }

    private static function has_cache(array $cache): bool {
        return isset($cache['path']) && is_file($cache['path']) && filesize($cache['path']) > 32;
    }

    private static function is_fresh(array $cache): bool {
        return self::has_cache($cache) && (time() - (int)filemtime($cache['path'])) < self::refresh_seconds();
    }

    /** Version static image URLs when regenerated, avoiding stale browser/CDN images. */
    private static function cached_url(array $cache): string {
        clearstatcache(true, $cache['path']);
        return add_query_arg('wssv', (string)filemtime($cache['path']).'-'.(string)filesize($cache['path']), $cache['url']);
    }

    /** URL to real small file when cached, otherwise to a signed on-demand image. */
    public static function url(int $id, int $size=300): string {
        if (!self::enabled() || $id <= 0 || !wp_attachment_is_image($id)) return '';
        $size = self::size($size);
        $cache = self::cache_file($id,$size);
        if (!$cache) return '';
        if (self::is_fresh($cache)) return self::cached_url($cache);
        return add_query_arg([
            'id' => $id,
            'size' => $size,
            'sig' => self::signature($id,$size),
        ], rest_url(WSS_Woo_Ajax_Search::REST_NAMESPACE.'/thumbnail'));
    }

    private static function signature(int $id, int $size): string {
        return substr(hash_hmac('sha256', $id.'|'.$size, wp_salt('auth')),0,32);
    }

    public static function register_route(): void {
        register_rest_route(WSS_Woo_Ajax_Search::REST_NAMESPACE, '/thumbnail', [
            'methods' => WP_REST_Server::READABLE,
            'permission_callback' => '__return_true',
            'callback' => [__CLASS__, 'serve'],
            'args' => [
                'id' => ['type' => 'integer', 'minimum' => 1, 'validate_callback' => 'rest_validate_request_arg'],
                'size' => ['type' => 'integer', 'validate_callback' => 'rest_validate_request_arg'],
                'sig' => ['type' => 'string', 'validate_callback' => 'rest_validate_request_arg'],
            ],
        ]);
    }

    /** Remap only an attachment path, never a visitor-provided URL. */
    private static function source_url(int $id): string {
        $source = self::settings()['source'];
        $url = wp_get_attachment_url($id);
        $base = wp_get_upload_dir()['baseurl'] ?? '';
        if (!$url || !$base || !str_starts_with($url, trailingslashit($base))) return '';
        $path = substr($url,strlen(untrailingslashit($base)));
        // Same uploads path, different fixed host. Only these files may be fetched.
        $base_path = wp_parse_url($base,PHP_URL_PATH) ?: '/wp-content/uploads';
        return $source.rtrim($base_path,'/').$path;
    }

    private static function status_header(string $status): void {
        if (!headers_sent()) header('X-WSS-Thumbnail-Status: '.sanitize_key($status));
    }

    private static function fail(int $id, string $reason = 'unknown') {
        // Keep previously working thumbnails during an origin outage. Retry in 15 minutes.
        $cache = self::cache_file($id,self::$requested_size);
        if (self::has_cache($cache)) {
            @touch($cache['path'], time() - self::refresh_seconds() + 15 * MINUTE_IN_SECONDS);
            self::status_header('stale-'.$reason);
            wp_safe_redirect(self::cached_url($cache),302,'WSS Search');
            exit;
        }
        self::status_header('fallback-'.$reason);
        $source = self::source_url($id);
        if ($source && wp_http_validate_url($source)) {
            wp_redirect($source,302,'WSS Search');
            exit;
        }
        return new WP_Error('wss_thumbnail_unavailable',__('Image unavailable', 'wss-woo-ajax-search'),['status'=>404]);
    }

    private static function fail_with_temp(int $id, string $reason, ?string &$temp) {
        self::discard_temp($temp);
        return self::fail($id, $reason);
    }

    /** Explicit cleanup is necessary before redirect/exit (finally is not reliable on exit). */
    private static function discard_temp(?string &$temp): void {
        if ($temp !== null && is_file($temp)) @unlink($temp);
        $temp = null;
    }

    public static function serve(WP_REST_Request $request) {
        $id = absint($request->get_param('id'));
        $size = absint($request->get_param('size'));
        $sig = (string)$request->get_param('sig');
        if (!self::enabled() || $id <= 0 || !in_array($size,[100,300],true)
            || !hash_equals(self::signature($id,$size),$sig) || !wp_attachment_is_image($id)) {
            return new WP_Error('wss_thumbnail_not_found',__('Image unavailable', 'wss-woo-ajax-search'),['status'=>404]);
        }
        self::$requested_size = $size;
        $cache = self::cache_file($id,$size);
        if (!$cache) return self::fail($id, 'unsupported-mime');
        if (self::is_fresh($cache)) {
            self::status_header('cache-hit');
            wp_safe_redirect(self::cached_url($cache),302,'WSS Search');
            exit;
        }
        $path = get_attached_file($id);
        $temp = null;
        if (!is_string($path) || !is_file($path)) {
            $source = self::source_url($id);
            if (!$source || !wp_http_validate_url($source)) return self::fail($id, 'source-url');

            // WordPress HTTP transports may return an empty in-memory body on some
            // hosts. Stream the response directly to a temporary file instead.
            // Retain the original 8 MiB safety cap and strict image validation.
            $temp = wp_tempnam('wss-search-image');
            if (!$temp || !is_file($temp)) return self::fail($id, 'temporary-file');
            $max_bytes = 8 * 1024 * 1024;
            $response = wp_safe_remote_get($source, [
                'timeout' => 20,
                'redirection' => 0,
                // Some media origins return HTTP 200 with an empty response to the
                // default WordPress user agent / HTTP 1.0. Keep the request scoped
                // to the configured HTTPS uploads host, with redirects disabled.
                'user-agent' => 'Mozilla/5.0',
                'httpversion' => '1.1',
                'limit_response_size' => $max_bytes,
                'stream' => true,
                'filename' => $temp,
                'headers' => ['Accept' => 'image/jpeg,image/png,image/webp'],
            ]);
            if (is_wp_error($response)) {
                self::discard_temp($temp);
                return self::fail($id, 'source-request');
            }
            $status = (int) wp_remote_retrieve_response_code($response);
            if ($status !== 200) {
                self::discard_temp($temp);
                return self::fail($id, 'source-http-'.$status);
            }
            clearstatcache(true, $temp);
            $bytes = is_file($temp) ? (int) filesize($temp) : 0;
            if ($bytes < 32) {
                self::discard_temp($temp);
                return self::fail($id, 'source-stream-empty');
            }
            if ($bytes >= $max_bytes) {
                self::discard_temp($temp);
                return self::fail($id, 'source-size-limit');
            }
            $path = $temp;
        }
        try {
            $info = @getimagesize($path);
            if (!$info || $info[0]<=0 || $info[1]<=0 || $info[0]>8000 || $info[1]>8000
                || !in_array($info['mime'] ?? '',['image/jpeg','image/png','image/webp'],true)) return self::fail_with_temp($id, 'image-data', $temp);
            if (!function_exists('wp_get_image_editor')) require_once ABSPATH.'wp-admin/includes/image.php';
            $editor = wp_get_image_editor($path);
            if (is_wp_error($editor)) return self::fail_with_temp($id, 'image-editor', $temp);
            $editor->set_quality(82);
            $resize = $editor->resize($size,$size,false);
            if (is_wp_error($resize)) return self::fail_with_temp($id, 'image-resize', $temp);
            $dir=dirname($cache['path']);
            if (!is_dir($dir) && !wp_mkdir_p($dir)) return self::fail_with_temp($id, 'cache-dir', $temp);
            // The directory is web-accessible: only sanitized image files are stored here.
            $staging = $dir.'/tmp-'.wp_generate_uuid4().'-'.basename($cache['path']);
            $saved = $editor->save($staging,$cache['mime']);
            if (is_wp_error($saved) || !is_file($staging)) return self::fail_with_temp($id, 'image-save', $temp);
            if (!@rename($staging,$cache['path'])) {
                @unlink($staging);
                return self::fail_with_temp($id, 'cache-rename', $temp);
            }
            self::discard_temp($temp);
            self::status_header('created');
            wp_safe_redirect(self::cached_url($cache),302,'WSS Search');
            exit;
        } finally {
            if ($temp && is_file($temp)) @unlink($temp);
        }
    }

    /** Admin-only scoped cache purge; no media library originals or other uploads. */
    public static function clear_cache_action(): void {
        if (!current_user_can('manage_options')) wp_die(__('Insufficient permissions.', 'wss-woo-ajax-search'), '', ['response' => 403]);
        check_admin_referer('wss_search_clear_thumbnails');
        $upload = wp_get_upload_dir();
        $removed = 0;
        if (empty($upload['error']) && !empty($upload['basedir'])) {
            $dir = trailingslashit($upload['basedir']).'wss-search-thumbs';
            if (is_dir($dir)) {
                try {
                    foreach (new DirectoryIterator($dir) as $entry) {
                        if ($removed >= 10000) break;
                        if (!$entry->isFile() || $entry->isLink()) continue;
                        if (!preg_match('/^\d+-(?:100|300)-[0-9a-f]{12}\.(?:jpg|png|webp)$/D', $entry->getFilename())) continue;
                        if (@unlink($entry->getPathname())) ++$removed;
                    }
                } catch (UnexpectedValueException $exception) {
                    // No destructive fallback outside this dedicated directory.
                }
            }
        }
        wp_safe_redirect(add_query_arg([
            'page' => 'wss-search-display',
            'wss_thumb_removed' => $removed,
        ], admin_url('admin.php')));
        exit;
    }

    /** Replace theme image URL only while rendering a search result card. */
    public static function image_downsize($result, $id, $size) {
        $name = is_string($size) ? $size : '';
        if ($name === 'full' || $name === 'woocommerce_gallery_thumbnail') return $result;
        $url=self::url((int)$id,300);
        if (!$url) return $result;
        $meta=wp_get_attachment_metadata($id);
        $width=(int)($meta['width'] ?? 0);
        $height=(int)($meta['height'] ?? 0);
        if ($width>0 && $height>0) {
            $factor=min(1,300/max($width,$height));
            return [$url,max(1,(int)round($width*$factor)),max(1,(int)round($height*$factor)),true];
        }
        return [$url,300,300,true];
    }
    public static function empty_srcset($sources) { return []; }
}
