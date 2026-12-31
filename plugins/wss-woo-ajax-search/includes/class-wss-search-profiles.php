<?php
/** Per-widget configuration and migrations. No destructive changes to 0.2 options. */
defined('ABSPATH') || exit;

final class WSS_Search_Profiles {
    public const OPTION = 'wss_woo_search_profiles';
    public const ADVANCED = 'wss_woo_search_advanced';
    public static function advanced_defaults(): array {
        return array(
            'synonyms' => '',
            'transliteration' => 1, 'keyboard_layout' => 1, 'morphology' => 1,
            'typos' => 1, 'categories_suggestions' => 1,
            'mobile_fullscreen' => 0, 'analytics' => 0, 'analytics_retention' => 90,
            'candidate_limit' => 240, 'per_page' => 12,
            'rank_sku' => 100, 'rank_exact' => 95, 'rank_prefix' => 70,
            'rank_title' => 55, 'rank_category' => 25,
            'rank_excerpt' => 18, 'rank_content' => 8, 'rank_stock' => 3,
            'rank_accessory_context_penalty' => 25,
        );
    }
    public static function advanced(): array {
        $saved = get_option(self::ADVANCED, array());
        return array_merge(self::advanced_defaults(), is_array($saved) ? $saved : array());
    }
    public static function all(): array {
        $saved = get_option(self::OPTION, array());
        if (!is_array($saved)) $saved = array();
        $default = array('name' => __('Default search', 'wss-woo-ajax-search'), 'settings' => array());
        return array_merge(array('default' => $default), $saved);
    }
    public static function get(string $id): array {
        $profiles = self::all();
        $id = sanitize_key($id);
        if (!isset($profiles[$id]) || !is_array($profiles[$id])) $id = 'default';
        $opts = WSS_Woo_Ajax_Search::settings();
        $extra = isset($profiles[$id]['settings']) && is_array($profiles[$id]['settings']) ? $profiles[$id]['settings'] : array();
        return array('id' => $id, 'name' => (string)($profiles[$id]['name'] ?? $id), 'settings' => array_merge($opts, $extra));
    }
    public static function sanitize_advanced($raw): array {
        $d = self::advanced_defaults();
        $raw = is_array($raw) ? $raw : array();
        $out = array();
        foreach (array('transliteration','keyboard_layout','morphology','typos','categories_suggestions','mobile_fullscreen','analytics') as $key) {
            $out[$key] = empty($raw[$key]) ? 0 : 1;
        }
        $out['synonyms'] = is_string($raw['synonyms'] ?? null) ? sanitize_textarea_field($raw['synonyms']) : $d['synonyms'];
        $out['synonyms'] = function_exists('mb_substr') ? mb_substr($out['synonyms'], 0, 6500) : substr($out['synonyms'], 0, 6500);
        foreach (array('analytics_retention'=>array(7,365), 'candidate_limit'=>array(50,350), 'per_page'=>array(6,30),
            'rank_sku'=>array(0,150), 'rank_exact'=>array(0,150), 'rank_prefix'=>array(0,150),
            'rank_title'=>array(0,150), 'rank_category'=>array(0,150), 'rank_excerpt'=>array(0,150),
            'rank_content'=>array(0,150), 'rank_stock'=>array(0,30),
            'rank_accessory_context_penalty'=>array(0,60)) as $key => $range) {
            $out[$key] = max($range[0], min($range[1], (int)($raw[$key] ?? $d[$key])));
        }
        return $out;
    }
    public static function sanitize_profiles($raw): array {
        $result = array();
        if (!is_array($raw)) return $result;
        foreach (array_slice($raw, 0, 12, true) as $id => $data) {
            $id = sanitize_key((string)$id);
            if (!preg_match('/^[a-z][a-z0-9_-]{0,32}$/', $id) || $id === 'default' || !is_array($data)) continue;
            $name = sanitize_text_field(is_scalar($data['name'] ?? null) ? (string)$data['name'] : $id);
            $settings = is_array($data['settings'] ?? null) ? $data['settings'] : array();
            $raw_types = is_array($settings['post_types'] ?? null) ? $settings['post_types'] : array('product');
            $types = array_intersect(array_map('sanitize_key',array_filter($raw_types,'is_scalar')),array_keys(WSS_Woo_Ajax_Search::searchable_types()));
            $raw_fields = is_array($settings['search_fields'] ?? null) ? $settings['search_fields'] : array('post_title');
            $fields = array_intersect(array_filter($raw_fields,'is_scalar'),array('post_title','post_excerpt','post_content'));
            $result[$id] = array('name' => $name, 'settings' => array(
                'post_types' => array_values(array_map('sanitize_key', $types)) ?: array('product'),
                'search_fields' => array_values($fields) ?: array('post_title'),
                'search_sku' => empty($settings['search_sku']) ? 0 : 1,
                'search_categories' => empty($settings['search_categories']) ? 0 : 1,
                'limit' => max(2,min(20,(int)($settings['limit'] ?? 8))),
                'placeholder' => sanitize_text_field(is_scalar($settings['placeholder'] ?? null) ? (string)$settings['placeholder'] : __('Search…', 'wss-woo-ajax-search')),
            ));
        }
        return $result;
    }
}
