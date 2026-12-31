<?php
/** Optional integrations loaded on search result pages only. */
defined('ABSPATH') || exit;

final class WSS_Search_Theme_Adapter {
    /** Native catalog handling is opt-in. The default results page works without a theme adapter. */
    public static function native_catalog(): bool {
        return !is_admin() && !wp_doing_ajax() && !(defined('REST_REQUEST') && REST_REQUEST)
            && !WSS_Search_Results::is_page() && class_exists('WooCommerce')
            && WSS_Search_Profiles::get('default')['settings']['post_types'] === array('product')
            && (bool) apply_filters('wss_search_native_catalog', false);
    }

    public static function rank_native(WP_Query $query): void {
        if (!$query->is_main_query() || !$query->is_search() || $query->is_feed()
            || !self::native_catalog() || !apply_filters('wss_search_native_product_query', false, $query)
            || $query->get('suppress_filters') || !is_string($query->get('s'))) return;
        $term = $query->get('s');
        $needle = WSS_Woo_Ajax_Search::limit_query_text(sanitize_text_field(wp_unslash($term)));
        $min = WSS_Search_Profiles::get('default')['settings']['min_length'];
        if ((function_exists('mb_strlen') ? mb_strlen(trim($needle)) : preg_match_all('/./us', trim($needle))) < (int) $min) return;
        $ids = WSS_Search_Engine::ranked_product_ids($needle);
        $scope = $query->get('post__in');
        if ($scope) $ids = array_intersect($ids, (array) $scope);
        $ids = array_diff($ids, (array) $query->get('post__not_in'));
        $query->set('post__in', $ids ? array_values($ids) : array(0));
        if (empty($_GET['orderby']) || $_GET['orderby'] === 'relevance') {
            $query->set('orderby', 'post__in');
        }
        // Avoid a second literal text match on SKU/layout hits. Restore the
        // original term before downstream search filters and the theme run.
        $query->set('s', '');
        $restore = static function ($sql, $current) use ($query, $term, &$restore) {
            if ($current === $query) {
                $query->set('s', $term);
                remove_filter('posts_search', $restore, -100);
            }
            return $sql;
        };
        add_filter('posts_search', $restore, -100, 2);
    }

    /** Allow sites to register their own markup/scripts without modifying this plugin. */
    public static function render_footer(): void {
        $theme = (string) get_template();
        do_action('wss_search_theme_footer', $theme);
    }
}
