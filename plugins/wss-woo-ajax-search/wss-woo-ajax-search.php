<?php
/**
 * Plugin Name: WSS Woo AJAX Search
 * Description: Independent WooCommerce & WordPress live search with relevance, suggestions, profiles and analytics.
 * Version: 1.1.1
 * Plugin URI: https://website-support.ru/plugins/wss-woo-ajax-search/
 * Update URI: https://website-support.ru/plugins/wss-woo-ajax-search/
 * Domain Path: /languages
 * Requires at least: 6.2
 * Requires PHP: 8.0
 * WC requires at least: 9.0
 * WC tested up to: 11.4
 * Author: wss
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wss-woo-ajax-search
 */

defined('ABSPATH') || exit;

define( 'WSS_WAS_VERSION', '1.1.1' );
define( 'WSS_WAS_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-wss-free-updater.php';
WSS_WAS_Updater::register();
require_once __DIR__ . '/includes/class-wss-update-state-sanitizer.php';
WSS_Update_State_Sanitizer_20260915::register( WSS_WAS_FILE );

require_once __DIR__.'/includes/class-wss-search.php';
require_once __DIR__.'/includes/class-wss-search-profiles.php';
require_once __DIR__.'/includes/class-wss-search-price.php';
require_once __DIR__.'/includes/class-wss-search-thumbnails.php';
require_once __DIR__.'/includes/class-wss-search-engine.php';
require_once __DIR__.'/includes/class-wss-search-typos.php';
require_once __DIR__.'/includes/class-wss-search-analytics.php';
require_once __DIR__.'/includes/class-wss-search-results.php';
require_once __DIR__.'/includes/class-wss-search-display.php';
require_once __DIR__.'/includes/class-wss-search-presentation.php';
require_once __DIR__.'/includes/class-wss-search-theme-adapter.php';

add_action('init', static function (): void {
    load_plugin_textdomain('wss-woo-ajax-search', false, dirname(plugin_basename(__FILE__)) . '/languages');
}, 0);

// Search reads public products through WooCommerce APIs. It does not access orders.
add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

WSS_Woo_Ajax_Search::init();
WSS_Search_Typos::register();
add_action('pre_get_posts', array('WSS_Search_Theme_Adapter', 'rank_native'), 120);

register_activation_hook(__FILE__, static function(): void {
    WSS_Search_Analytics::activate();
    WSS_Search_Typos::install();
    if (!wp_next_scheduled('wss_search_cleanup_daily')) wp_schedule_event(time()+DAY_IN_SECONDS,'daily','wss_search_cleanup_daily');
});
register_deactivation_hook(__FILE__, static function(): void {
    wp_clear_scheduled_hook('wss_search_cleanup_daily');
});
add_action('wss_search_cleanup_daily', array('WSS_Search_Analytics','cleanup'));
// WordPress's upload-and-replace workflow does not invoke activation hooks.
// One-time migration is therefore also checked on the first admin request.
add_action('admin_init',static function(): void {
    if (!current_user_can('manage_options')) return;
    if (get_option('wss_search_schema_version') !== '1') WSS_Search_Analytics::activate();
    if (get_option('wss_search_dictionary_schema') !== WSS_Search_Typos::SCHEMA) WSS_Search_Typos::install();
    if (!wp_next_scheduled('wss_search_cleanup_daily')) wp_schedule_event(time()+DAY_IN_SECONDS,'daily','wss_search_cleanup_daily');
});

if (is_admin()) {
    require_once __DIR__.'/includes/class-wss-search-admin.php';
    require_once __DIR__.'/includes/class-wss-search-advanced-admin.php';
    WSS_Woo_Ajax_Search_Admin::init();
    WSS_Search_Advanced_Admin::init();
    WSS_Search_Display::init_admin();
    WSS_Search_Presentation::init_admin();
}

// WSS UX native 2
add_action('admin_enqueue_scripts',static function () {
    global $plugin_page;
    if (is_network_admin() || is_user_admin() || !in_array($plugin_page ?? '', ["wss-woo-ajax-search","wss-search-advanced","wss-search-profiles","wss-search-analytics","wss-presentation","wss-search-display"], true)) return;
    add_filter('admin_body_class',static function ($classes) { return $classes.' wux-native '; });
    wp_enqueue_style('wux-native-2',plugins_url('wux-native.css',__FILE__),[],'2.0.0');
    wp_enqueue_script('wux-native-2',plugins_url('wux-native.js',__FILE__),[],'2.0.0',true);
    wp_localize_script('wux-native-2','wuxNativeTable',['label'=>0 === strpos(determine_locale(),'ru')?'Прокручиваемая таблица':'Scrollable table']);
},30);
