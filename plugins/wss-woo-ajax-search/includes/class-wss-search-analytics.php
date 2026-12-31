<?php
/** Aggregated, optional search analytics. Never stores IP, cookies or account identifiers. */
defined('ABSPATH') || exit;
final class WSS_Search_Analytics {
    public static function table(): string { global $wpdb; return $wpdb->prefix . 'wss_search_daily'; }
    public static function activate(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $collate = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $table (
            day date NOT NULL,
            profile_id varchar(40) NOT NULL,
            query_hash char(32) NOT NULL,
            query_text varchar(190) NOT NULL,
            searches bigint(20) unsigned NOT NULL DEFAULT 0,
            clicks bigint(20) unsigned NOT NULL DEFAULT 0,
            zero_results bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (day,profile_id,query_hash),
            KEY query_time (day)
        ) $collate;");
        update_option('wss_search_schema_version', '1', false);
    }
    private static function clean_term(string $term): string {
        $term = sanitize_text_field($term);
        $term = trim(preg_replace('/\s+/u', ' ', $term) ?? $term);
        // The same rules apply to both search and click events.
        if (str_contains($term, '@') || preg_match('/(?:\\D*\\d){7}|https?:\\/\\/|www\\./iu', $term)) return '';
        return WSS_Woo_Ajax_Search::limit_query_text($term);
    }
    public static function count(string $profile, string $term, bool $zero): void {
        if (empty(WSS_Search_Profiles::advanced()['analytics'])) return;
        global $wpdb;
        $term = self::clean_term($term);
        if ($term === '') return;
        $day = current_time('Y-m-d');
        $hash = md5($term);
        $table = self::table();
        // Query text is length-capped. Values are passed through prepare; no user data in SQL identifiers.
        $wpdb->query($wpdb->prepare(
            "INSERT INTO $table (day,profile_id,query_hash,query_text,searches,zero_results) VALUES (%s,%s,%s,%s,1,%d)
             ON DUPLICATE KEY UPDATE searches=searches+1, zero_results=zero_results+VALUES(zero_results)",
            $day,$profile,$hash,$term,$zero ? 1 : 0
        ));
    }
    public static function click(WP_REST_Request $request) {
        if (empty(WSS_Search_Profiles::advanced()['analytics'])) return new WP_REST_Response(null,204);
        $id = absint($request->get_param('id'));
        $post = get_post($id);
        $profile = WSS_Search_Profiles::get((string)$request->get_param('profile'))['id'];
        $term = self::clean_term((string)$request->get_param('term'));
        $settings = WSS_Search_Profiles::get($profile)['settings'];
        // A public event endpoint should not reveal whether an arbitrary ID exists.
        if (!$id || $term === '' || !$post instanceof WP_Post || $post->post_status !== 'publish'
            || $post->post_password !== '' || !is_post_publicly_viewable($post)
            || !isset(WSS_Woo_Ajax_Search::searchable_types()[$post->post_type])
            || !in_array($post->post_type, (array)$settings['post_types'], true)) {
            return new WP_REST_Response(null,204);
        }
        if ($post->post_type === 'product') {
            $product = function_exists('wc_get_product') ? wc_get_product($id) : null;
            if (!$product instanceof WC_Product || !$product->is_visible()
                || in_array($product->get_catalog_visibility(), array('hidden','catalog'), true)
                || (!empty($settings['in_stock_only']) && !$product->is_in_stock())) {
                return new WP_REST_Response(null,204);
            }
        }
        global $wpdb;
        $table = self::table();
        // Clicks may increment an existing aggregate, never create arbitrary query text.
        $wpdb->query($wpdb->prepare("UPDATE $table SET clicks=clicks+1 WHERE day=%s AND profile_id=%s AND query_hash=%s AND query_text=%s",
            current_time('Y-m-d'),$profile,md5($term),$term));
        return new WP_REST_Response(null,204);
    }
    public static function cleanup(): void {
        global $wpdb;
        $days = (int)WSS_Search_Profiles::advanced()['analytics_retention'];
        $wpdb->query($wpdb->prepare('DELETE FROM '.self::table().' WHERE day < %s', gmdate('Y-m-d', time() - $days * DAY_IN_SECONDS)));
    }
}
