<?php
/** Per-search-profile appearance settings; no changes to ranking or search options. */
defined('ABSPATH') || exit;

final class WSS_Search_Presentation {
    public const OPTION = 'wss_search_presentation_profiles';

    public static function defaults(): array {
        return array(
            'layout' => 'classic', // Opt-in: previous pages remain identical until saved.
            'skin' => 'standard',
            'card_mode' => 'inherit',
            'columns' => 4,
            'container_width' => 1440,
            'show_excerpt' => 1,
            'show_rating' => 0,
            'show_stock' => 0,
            'hero_enabled' => 0,
            'hero_kicker' => '',
            'hero_title' => '',
            'hero_text' => '',
            'hero_image' => '',
        );
    }

    public static function get(string $id): array {
        $id = sanitize_key($id);
        $all = get_option(self::OPTION, array());
        $row = is_array($all) && isset($all[$id]) && is_array($all[$id]) ? $all[$id] : array();
        // Sanitize even persisted data: older options and direct updates may be malformed.
        return self::sanitize(array_merge(self::defaults(), $row));
    }

    public static function sanitize($raw): array {
        $raw = is_array($raw) ? $raw : array();
        $out = self::defaults();
        foreach (array(
            'layout' => array('classic', 'catalog'),
            'skin' => array('standard', 'bordeaux'),
            'card_mode' => array('inherit', 'theme', 'custom'),
        ) as $key => $allowed) {
            if (isset($raw[$key]) && is_string($raw[$key]) && in_array($raw[$key], $allowed, true)) {
                $out[$key] = $raw[$key];
            }
        }
        $out['columns'] = max(2, min(5, absint($raw['columns'] ?? 4)));
        $out['container_width'] = max(760, min(1800, absint($raw['container_width'] ?? 1440)));
        foreach (array('show_excerpt', 'show_rating', 'show_stock', 'hero_enabled') as $key) {
            $out[$key] = empty($raw[$key]) ? 0 : 1;
        }
        $out['hero_kicker'] = sanitize_text_field(is_scalar($raw['hero_kicker'] ?? null) ? (string)$raw['hero_kicker'] : '');
        $out['hero_kicker'] = function_exists('mb_substr') ? mb_substr($out['hero_kicker'], 0, 60) : substr($out['hero_kicker'], 0, 60);
        $out['hero_title'] = sanitize_text_field(is_scalar($raw['hero_title'] ?? null) ? (string)$raw['hero_title'] : '');
        $out['hero_text'] = sanitize_textarea_field(is_scalar($raw['hero_text'] ?? null) ? (string)$raw['hero_text'] : '');
        $out['hero_title'] = function_exists('mb_substr') ? mb_substr($out['hero_title'], 0, 120) : substr($out['hero_title'], 0, 120);
        $out['hero_text'] = function_exists('mb_substr') ? mb_substr($out['hero_text'], 0, 400) : substr($out['hero_text'], 0, 400);
        $url = isset($raw['hero_image']) && is_string($raw['hero_image']) ? esc_url_raw(trim($raw['hero_image']), array('https')) : '';
        // A profile cannot cause the browser to fetch images from arbitrary third-party domains.
        $home_host = strtolower((string)wp_parse_url(home_url('/'), PHP_URL_HOST));
        $image_host = strtolower((string)wp_parse_url($url, PHP_URL_HOST));
        $out['hero_image'] = ($url !== '' && $image_host !== '' && $image_host === $home_host) ? $url : '';
        return $out;
    }

    /** Secure import/export migration: profile IDs are supplied by the search-profile list. */
    public static function sanitize_collection($raw, array $allowed_ids): array {
        if (!is_array($raw)) return array();
        $out = array();
        foreach ($allowed_ids as $id) {
            $id = sanitize_key((string)$id);
            if (isset($raw[$id]) && is_array($raw[$id])) {
                $out[$id] = self::sanitize($raw[$id]);
            }
        }
        return $out;
    }

    public static function is_catalog(array $presentation): bool {
        return ($presentation['layout'] ?? 'classic') === 'catalog';
    }

    public static function init_admin(): void {
        add_action('admin_menu', array(__CLASS__, 'menu'), 115);
        add_action('admin_post_wss_save_presentation', array(__CLASS__, 'save'));
    }

    public static function menu(): void {
        add_submenu_page('wss-woo-ajax-search', __('Profile appearance', 'wss-woo-ajax-search'), __('Layouts and styles', 'wss-woo-ajax-search'),
            'manage_options', 'wss-presentation', array(__CLASS__, 'admin_page'));
    }

    public static function save(): void {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Insufficient permissions.', 'wss-woo-ajax-search'), '', array('response' => 403));
        check_admin_referer('wss_save_presentation');
        $id = isset($_POST['profile']) && is_string($_POST['profile']) ? sanitize_key(wp_unslash($_POST['profile'])) : 'default';
        $profiles = WSS_Search_Profiles::all();
        if (!isset($profiles[$id])) wp_die(esc_html__('Profile not found.', 'wss-woo-ajax-search'), '', array('response' => 400));
        $raw = isset($_POST['presentation']) && is_array($_POST['presentation']) ? wp_unslash($_POST['presentation']) : array();
        $settings = self::sanitize($raw);
        $all = get_option(self::OPTION, array());
        if (!is_array($all)) $all = array();
        $all[$id] = $settings;
        update_option(self::OPTION, $all, false);
        wp_safe_redirect(add_query_arg(array('page'=>'wss-presentation', 'profile'=>$id, 'updated'=>'1'), admin_url('admin.php')));
        exit;
    }

    public static function admin_page(): void {
        if (!current_user_can('manage_options')) return;
        $profiles = WSS_Search_Profiles::all();
        $id = isset($_GET['profile']) && is_string($_GET['profile']) ? sanitize_key(wp_unslash($_GET['profile'])) : 'default';
        if (!isset($profiles[$id])) $id='default';
        $s=self::get($id);
        echo '<div class="wrap"><h1>'.esc_html__('WSS profile layouts and styles', 'wss-woo-ajax-search').'</h1>';
        if (!empty($_GET['updated'])) echo '<div class="notice notice-success is-dismissible"><p>'.esc_html__('Appearance saved for the selected profile.', 'wss-woo-ajax-search').'</p></div>';
        echo '<p>'.esc_html__('These settings leave the search engine and other profiles unchanged. The classic layout preserves the previous appearance.', 'wss-woo-ajax-search').'</p>';
        echo '<form method="get" action="'.esc_url(admin_url('admin.php')).'"><input type="hidden" name="page" value="wss-presentation"><label for="wss-presentation-profile">'.esc_html__('Search profile', 'wss-woo-ajax-search').' </label> <select id="wss-presentation-profile" name="profile">';
        foreach($profiles as $key=>$p) echo '<option value="'.esc_attr($key).'" '.selected($id,$key,false).'>'.esc_html((string)($p['name'] ?? $key)).' ('.esc_html($key).')</option>';
        echo '</select> <button class="button">'.esc_html__('Open profile', 'wss-woo-ajax-search').'</button></form>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('wss_save_presentation');
        echo '<input type="hidden" name="action" value="wss_save_presentation"><input type="hidden" name="profile" value="'.esc_attr($id).'">';
        echo '<table class="form-table" role="presentation">';
        self::select_row('layout',__('Page layout', 'wss-woo-ajax-search'),array('classic'=>__('Classic', 'wss-woo-ajax-search'),'catalog'=>__('Catalog with sidebar filters and sorting controls', 'wss-woo-ajax-search')),$s);
        self::select_row('skin',__('Color preset', 'wss-woo-ajax-search'),array('standard'=>__('Standard', 'wss-woo-ajax-search'),'bordeaux'=>__('Bordeaux and gold', 'wss-woo-ajax-search')),$s);
        self::select_row('card_mode',__('Card source', 'wss-woo-ajax-search'),array('inherit'=>__('Use general WSS card settings', 'wss-woo-ajax-search'),'theme'=>__('WooCommerce / theme template', 'wss-woo-ajax-search'),'custom'=>__('WSS cards', 'wss-woo-ajax-search')),$s);
        echo '<tr><th><label for="wss-presentation-columns">'.esc_html__('Desktop columns', 'wss-woo-ajax-search').'</label></th><td><input id="wss-presentation-columns" type="number" name="presentation[columns]" min="2" max="5" value="'.esc_attr((string)$s['columns']).'"> <span class="description">'.esc_html__('The catalog layout supports four columns alongside the filters.', 'wss-woo-ajax-search').'</span></td></tr>';
        echo '<tr><th><label for="wss-presentation-width">'.esc_html__('Width in px', 'wss-woo-ajax-search').'</label></th><td><input id="wss-presentation-width" type="number" name="presentation[container_width]" min="760" max="1800" step="10" value="'.esc_attr((string)$s['container_width']).'"></td></tr>';
        foreach(array('show_excerpt'=>__('Short description', 'wss-woo-ajax-search'),'show_rating'=>__('Rating', 'wss-woo-ajax-search'),'show_stock'=>__('Availability', 'wss-woo-ajax-search')) as $key=>$label) {
            echo '<tr><th>'.esc_html($label).'</th><td><label><input type="checkbox" name="presentation['.esc_attr($key).']" value="1" '.checked((int)$s[$key],1,false).'> '.esc_html__('Show on custom catalog cards', 'wss-woo-ajax-search').'</label></td></tr>';
        }
        echo '<tr><th>'.esc_html__('Promotional banner', 'wss-woo-ajax-search').'</th><td><label><input type="checkbox" name="presentation[hero_enabled]" value="1" '.checked((int)$s['hero_enabled'],1,false).'> '.esc_html__('Show above search results', 'wss-woo-ajax-search').'</label><p class="description">'.esc_html__('Use a shop photo or leave the image blank to use a gradient background.', 'wss-woo-ajax-search').'</p></td></tr>';
        echo '<tr><th><label for="wss-presentation-hero-kicker">'.esc_html__('Text above title', 'wss-woo-ajax-search').'</label></th><td><input class="regular-text" id="wss-presentation-hero-kicker" type="text" maxlength="60" name="presentation[hero_kicker]" value="'.esc_attr($s['hero_kicker']).'"></td></tr>';
        echo '<tr><th><label for="wss-presentation-hero-title">'.esc_html__('Banner title', 'wss-woo-ajax-search').'</label></th><td><input class="regular-text" id="wss-presentation-hero-title" type="text" maxlength="120" name="presentation[hero_title]" value="'.esc_attr($s['hero_title']).'"></td></tr>';
        echo '<tr><th><label for="wss-presentation-hero-text">'.esc_html__('Banner text', 'wss-woo-ajax-search').'</label></th><td><textarea class="large-text" id="wss-presentation-hero-text" rows="3" maxlength="400" name="presentation[hero_text]">'.esc_textarea($s['hero_text']).'</textarea></td></tr>';
        echo '<tr><th><label for="wss-presentation-hero-image">'.esc_html__('Banner image', 'wss-woo-ajax-search').'</label></th><td><input class="large-text" id="wss-presentation-hero-image" type="url" placeholder="'.esc_attr(home_url('/wp-content/uploads/example.jpg')).'" name="presentation[hero_image]" value="'.esc_attr($s['hero_image']).'"><p class="description">'.esc_html__('Optional. Use an HTTPS image from this site only.', 'wss-woo-ajax-search').'</p></td></tr>';
        echo '</table>';
        submit_button(__('Save profile appearance', 'wss-woo-ajax-search'));
        echo '</form><p><strong>'.esc_html__('Preview', 'wss-woo-ajax-search').'</strong> <a target="_blank" rel="noopener" href="'.esc_url(WSS_Search_Results::url(__('chocolate', 'wss-woo-ajax-search'),$id)).'">'.esc_html__('Open search results in a new tab', 'wss-woo-ajax-search').'</a>.</p>';

    }

    private static function select_row(string $key,string $label,array $choices,array $s): void {
        echo '<tr><th><label for="wss-presentation-'.esc_attr($key).'">'.esc_html($label).'</label></th><td><select id="wss-presentation-'.esc_attr($key).'" name="presentation['.esc_attr($key).']">';
        foreach($choices as $value=>$text) echo '<option value="'.esc_attr($value).'" '.selected($s[$key],$value,false).'>'.esc_html($text).'</option>';
        echo '</select></td></tr>';
    }
}
