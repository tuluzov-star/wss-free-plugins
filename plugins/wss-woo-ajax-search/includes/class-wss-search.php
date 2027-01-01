<?php
/** Search runtime; no dependencies on active theme or paid plugins. */
defined('ABSPATH') || exit;

final class WSS_Woo_Ajax_Search {
    public const VERSION = '1.1.2';
    public const OPTION = 'wss_woo_search_settings';
    public const REST_NAMESPACE = 'wss-woo-search/v1';
    public const REST_PATH = '/products'; // Original endpoint retained for existing installations.

    public static function defaults(): array {
        return array(
            'post_types'           => array('product'),
            'search_fields'        => array('post_title', 'post_excerpt', 'post_content'),
            'search_sku'           => 1,
            'search_categories'    => 0,
            'custom_meta_keys'     => '',
            'category_ids'         => array(),
            'in_stock_only'       => 1,
            'sentence'            => 0,
            'orderby'             => 'relevance',
            'limit'               => 8,
            'min_length'          => 2,
            'delay'               => 250,
            'show_images'         => 1,
            'show_prices'         => 0,
            'show_excerpt'        => 0,
            'show_post_type'      => 0,
            'placeholder'         => __('Search products…', 'wss-woo-ajax-search'),
            'empty_text'          => __('No results found', 'wss-woo-ajax-search'),
            'loading_text'        => __('Searching…', 'wss-woo-ajax-search'),
            // Widget-scoped palette; unchanged defaults preserve the 0.2 / RC.2 look.
            'color_field_bg'      => '#ffffff',
            'color_field_text'    => '#222222',
            'color_placeholder'   => '#858d94',
            'color_field_border'  => '#d6dce0',
            'color_focus'         => '#16a6c1',
            'color_clear_bg'      => '#ffffff',
            'color_clear_icon'    => '#5c666b',
            'color_submit_bg'     => '#ffffff',
            'color_submit_icon'   => '#5c666b',
            'color_dropdown_bg'   => '#ffffff',
            'color_dropdown_border' => '#d6dce0',
            'color_result_text'   => '#202a30',
            'color_result_hover'  => '#f2f8fa',
            'color_price'         => '#256b4d',
            'color_muted'         => '#657078',
            'color_link'          => '#078eaa',
        );
    }

    /** Bound public query text consistently in the widget, REST, and results page. */
    public static function limit_query_text(string $term): string {
        if (function_exists('mb_substr')) return mb_substr($term, 0, 80, 'UTF-8');
        // Non-mbstring hosts: bound by Unicode code points, not raw UTF-8 bytes.
        if (preg_match('/^.{0,80}/us', $term, $match)) return $match[0];
        return substr($term, 0, 80);
    }

    public static function settings(): array {
        $stored = get_option(self::OPTION, array());
        return array_merge(self::defaults(), is_array($stored) ? $stored : array());
    }

    /** Color fields for sanitization and CSS custom properties. */
    public static function color_fields(): array {
        return array(
            'color_field_bg' => 'field-bg', 'color_field_text' => 'field-text',
            'color_placeholder' => 'placeholder', 'color_field_border' => 'field-border',
            'color_focus' => 'focus', 'color_clear_bg' => 'clear-bg',
            'color_clear_icon' => 'clear-icon', 'color_submit_bg' => 'submit-bg',
            'color_submit_icon' => 'submit-icon', 'color_dropdown_bg' => 'dropdown-bg',
            'color_dropdown_border' => 'dropdown-border', 'color_result_text' => 'result-text',
            'color_result_hover' => 'result-hover', 'color_price' => 'price',
            'color_muted' => 'muted', 'color_link' => 'link',
        );
    }

    public static function widget_palette(array $settings): string {
        $defaults = self::defaults();
        $declarations = array();
        foreach (self::color_fields() as $key => $token) {
            $candidate = isset($settings[$key]) && is_string($settings[$key]) ? sanitize_hex_color($settings[$key]) : null;
            $color = $candidate ?: $defaults[$key];
            // Fixed custom property names and verified hex values: no arbitrary CSS injection.
            $declarations[] = '--wss-' . $token . ':' . $color;
        }
        return implode(';', $declarations) . ';';
    }

    public static function searchable_types(): array {
        $all = get_post_types(array('public' => true, 'exclude_from_search' => false), 'objects');
        unset($all['attachment'], $all['product_variation'], $all['shop_order'], $all['shop_coupon'], $all['shop_order_refund']);
        return array_filter($all, 'is_post_type_viewable');
    }

    public static function init(): void {
        add_action('rest_api_init', array(__CLASS__, 'register_route'));
        add_action('rest_api_init', array('WSS_Search_Results', 'register_route'));
        add_action('rest_api_init', array('WSS_Search_Thumbnails', 'register_route'));
        add_action('wp_enqueue_scripts', array(__CLASS__, 'enqueue_assets'));
        add_action('init', array(__CLASS__, 'register_shortcodes'), 100);
        add_filter('template_include', array('WSS_Search_Results','template'), 50);
        add_filter('body_class', array('WSS_Search_Results','body_class'));
        add_filter('wp_robots', array('WSS_Search_Results','robots'));
        add_filter('redirect_canonical', array('WSS_Search_Results','canonical'));
        add_filter('pre_get_document_title', array('WSS_Search_Results','title'));
        add_action('wp_enqueue_scripts',array('WSS_Search_Results','assets'),25);
    }

    public static function register_shortcodes(): void {
        add_shortcode('wss_woo_ajax_search', array(__CLASS__, 'render_shortcode'));
        add_shortcode('wss_search', array(__CLASS__, 'render_shortcode'));
        // Legacy compatibility only when Ajax Search Pro does not own its shortcode.
        if (!shortcode_exists('wpdreams_ajaxsearchpro')) {
            add_shortcode('wpdreams_ajaxsearchpro', array(__CLASS__, 'render_shortcode'));
        }
    }

    public static function enqueue_assets(): void {
        wp_enqueue_style('wss-woo-ajax-search', plugins_url('assets/search.css', dirname(__DIR__) . '/wss-woo-ajax-search.php'), array(), self::VERSION);
        wp_enqueue_script('wss-woo-ajax-search', plugins_url('assets/search.js', dirname(__DIR__) . '/wss-woo-ajax-search.php'), array(), self::VERSION, true);
    }

    public static function render_shortcode($atts = array()): string {
        $id = isset($atts['id']) ? sanitize_key((string)$atts['id']) : 'default';
        $profile = WSS_Search_Profiles::get($id);
        $id = $profile['id'];
        $opts = $profile['settings'];
        $advanced = WSS_Search_Profiles::advanced();
        $atts = shortcode_atts(array(
            'placeholder' => $opts['placeholder'],
            'label'       => __('Search this site', 'wss-woo-ajax-search'),
            'min_length'  => (string) $opts['min_length'],
            'mobile_fullscreen' => '', // Optional per-shortcode override for embedded results-page search.
        ), is_array($atts) ? $atts : array(), 'wss_woo_ajax_search');

        $min = max(1, min(6, (int) $atts['min_length']));
        $mobile_fullscreen = $atts['mobile_fullscreen'] === ''
            ? !empty($advanced['mobile_fullscreen'])
            : in_array(strtolower((string)$atts['mobile_fullscreen']), array('1', 'yes', 'true'), true);
        $uid = wp_unique_id('wss-woo-search-');
        $result_id = $uid . '-results';
        $query_key = isset($_GET['wss_results']) ? 'wss_q' : 's';
        $value = isset($_GET[$query_key]) && is_string($_GET[$query_key])
            ? self::limit_query_text(sanitize_text_field(wp_unslash($_GET[$query_key]))) : '';
        $native = $id === 'default' && WSS_Search_Theme_Adapter::native_catalog();
        $results_url = $native ? home_url('/') : WSS_Search_Results::url('', $id);

        ob_start();
        ?>
        <div class="wss-woo-search" data-wss-woo-search style="<?php echo esc_attr(self::widget_palette($opts)); ?>"
             data-endpoint="<?php echo esc_url(rest_url(self::REST_NAMESPACE . self::REST_PATH)); ?>"
             data-profile="<?php echo esc_attr($id); ?>"
             data-click-endpoint="<?php echo esc_url(rest_url(self::REST_NAMESPACE . '/click')); ?>"
             data-analytics="<?php echo !empty($advanced['analytics']) ? '1' : '0'; ?>"
             data-results-base="<?php echo esc_url($results_url); ?>"
             data-mobile-fullscreen="<?php echo $mobile_fullscreen ? '1' : '0'; ?>"
             data-min-length="<?php echo esc_attr((string) $min); ?>"
             data-delay="<?php echo esc_attr((string) (int) $opts['delay']); ?>"
             data-heading="<?php echo esc_attr__('Categories', 'wss-woo-ajax-search'); ?>"
             data-suggestion="<?php echo esc_attr__('Did you mean %s?', 'wss-woo-ajax-search'); ?>"
             data-unavailable="<?php echo esc_attr__('Search temporarily unavailable', 'wss-woo-ajax-search'); ?>"
             data-short="<?php echo esc_attr__('Minimum characters: %d', 'wss-woo-ajax-search'); ?>"
             data-empty-text="<?php echo esc_attr($opts['empty_text']); ?>"
             data-loading-text="<?php echo esc_attr($opts['loading_text']); ?>">
            <form class="wss-woo-search__form" method="get" action="<?php echo esc_url(home_url('/')); ?>" role="search">
                <?php if ($native): ?>
                <input type="hidden" name="post_type" value="product" />
                <?php else: ?>
                <input type="hidden" name="wss_results" value="1" />
                <input type="hidden" name="wss_profile" value="<?php echo esc_attr($id); ?>" />
                <?php endif; ?>
                <label class="screen-reader-text" for="<?php echo esc_attr($uid); ?>"><?php echo esc_html($atts['label']); ?></label>
                <input class="wss-woo-search__input" type="search" id="<?php echo esc_attr($uid); ?>" name="<?php echo $native ? 's' : 'wss_q'; ?>"
                       value="<?php echo esc_attr($value); ?>" placeholder="<?php echo esc_attr($atts['placeholder']); ?>"
                       autocomplete="off" aria-autocomplete="list" aria-controls="<?php echo esc_attr($result_id); ?>"
                       aria-expanded="false" />
                <button class="wss-woo-search__clear" type="button" aria-label="<?php echo esc_attr__('Clear search', 'wss-woo-ajax-search'); ?>" hidden><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
                <button class="wss-woo-search__submit" type="submit" aria-label="<?php echo esc_attr__('Search', 'wss-woo-ajax-search'); ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="10.8" cy="10.8" r="6.4"></circle><path d="m15.5 15.5 5.2 5.2"></path></svg>
                </button>
            </form>
            <div class="wss-woo-search__dropdown" id="<?php echo esc_attr($result_id); ?>" hidden>
                <div class="wss-woo-search__status" role="status" aria-live="polite"></div>
                <div class="wss-woo-search__list"></div>
                <div class="wss-woo-search__categories"></div>
                <a class="wss-woo-search__all" href="<?php echo esc_url($results_url); ?>" hidden><?php echo esc_html__('Show all results', 'wss-woo-ajax-search'); ?></a>
            </div>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    public static function register_route(): void {
        register_rest_route(self::REST_NAMESPACE, self::REST_PATH, array(
            'methods' => WP_REST_Server::READABLE,
            'permission_callback' => '__return_true', // Public, published content only.
            'callback' => array(__CLASS__, 'search'),
            'args' => array(
                'term' => array('required' => true, 'type' => 'string', 'validate_callback' => 'rest_validate_request_arg', 'sanitize_callback' => 'sanitize_text_field'),
                'lang' => array('required' => false, 'type' => 'string', 'validate_callback' => 'rest_validate_request_arg', 'sanitize_callback' => 'sanitize_key'),
                'profile' => array('required' => false, 'type' => 'string', 'validate_callback' => 'rest_validate_request_arg', 'sanitize_callback' => 'sanitize_key'),
            ),
        ));
        register_rest_route(self::REST_NAMESPACE,'/click',array(
            'methods'=>WP_REST_Server::CREATABLE,
            'permission_callback'=>'__return_true',
            'callback'=>array('WSS_Search_Analytics','click'),
            'args'=>array(
                'term'=>array('required'=>true,'type'=>'string','validate_callback'=>'rest_validate_request_arg','sanitize_callback'=>'sanitize_text_field'),
                'profile'=>array('required'=>false,'type'=>'string','validate_callback'=>'rest_validate_request_arg','sanitize_callback'=>'sanitize_key'),
                'id'=>array('required'=>true,'type'=>'integer','validate_callback'=>'rest_validate_request_arg','sanitize_callback'=>'absint'),
            ),
        ));
    }

    public static function search(WP_REST_Request $request) {
        $term = self::limit_query_text(sanitize_text_field((string)$request->get_param('term')));
        $profile = sanitize_key((string)$request->get_param('profile'));
        $lang = sanitize_key((string)$request->get_param('lang'));
        $result = WSS_Search_Engine::run($term,$profile,$lang);
        WSS_Search_Analytics::count(WSS_Search_Profiles::get($profile)['id'],$term,$result['total']===0);
        return rest_ensure_response($result);
    }
}
