<?php
/**
 * Plugin Name: WSS Yandex Calendar for WooCommerce Bookings
 * Description: Передаёт новые будущие бронирования из WooCommerce Bookings и WSS WooCommerce Bookings в Яндекс.Календарь по CalDAV.
 * Version: 1.0.6
 * Author: WSS
 * Author URI: https://website-support.ru/
 * Update URI: https://website-support.ru/plugins/yandex-calendar-for-woocommerce-bookings/
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * WC requires at least: 7.0
 * WC tested up to: 11.4
 * Requires Plugins: woocommerce
 * Text Domain: wss-wcb-yandex-calendar
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/includes/wss-i18n.php';
WSS_Plugin_I18n_202609::register(__FILE__, 'wss-wcb-yandex-calendar');
require_once __DIR__ . '/includes/class-wss-update-cache-control.php';
WSS_Update_Cache_Control_20260915::register( 'wss_wcb_yc_free_update_info' );

define('WSS_WCB_YC_VERSION', '1.0.6');
define('WSS_WCB_YC_FILE', __FILE__);
define('WSS_WCB_YC_PATH', plugin_dir_path(__FILE__));
define('WSS_WCB_YC_URL', plugin_dir_url(__FILE__));
require_once WSS_WCB_YC_PATH . 'includes/class-wss-wcb-yc-updater.php';

if (class_exists('WSS_WCB_YC_Updater')) {
    new WSS_WCB_YC_Updater(
        WSS_WCB_YC_FILE,
        WSS_WCB_YC_VERSION,
        'https://website-support.ru/plugins/yandex-calendar-for-woocommerce-bookings/'
    );
}

add_action('before_woocommerce_init', static function () {
    if (class_exists('Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
        Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

require_once WSS_WCB_YC_PATH . 'includes/class-wss-wcb-yc-caldav-client.php';
require_once WSS_WCB_YC_PATH . 'includes/class-wss-wcb-yc-ics-builder.php';
require_once WSS_WCB_YC_PATH . 'includes/class-wss-wcb-yc-plugin.php';

add_action('plugins_loaded', static function () {
    WSS_WCB_YC_Plugin::instance();
});

register_activation_hook(__FILE__, static function () {
    update_option('wss_wcb_yc_needs_flush', 1, false);
});


// Keep Bookings' one-time onboarding for the next normal admin visit.
// The Hub still validates the challenge, proof and loaded plugin itself.
add_action('admin_init', static function () {
    if (!wp_doing_ajax() || ($_POST['action'] ?? '') !== 'wss_boot_probe'
        || ($_REQUEST['action'] ?? '') !== 'wss_boot_probe') {
        return;
    }
    $job = get_option('wss_hub_pending');
    if (($job['id'] ?? '') === 'wss_yandex_calendar_sync_pro') {
        add_filter('pre_option_wc_bookings_show_templates_on_activation', '__return_true');
    }
}, 0);

// Limit the table adapter to this plugin's own administration screens.
add_action(
    'admin_enqueue_scripts',
    static function (): void {
        global $plugin_page;
        $screens = array( 'wss-wcb-yandex-calendar' );
        if ( is_network_admin() || is_user_admin() || ! in_array( $plugin_page ?? '', $screens, true )
            || ! current_user_can( 'manage_woocommerce' ) || wp_script_is( 'wux-native-2', 'enqueued' ) ) {
            return;
        }
        add_filter(
            'admin_body_class',
            static function ( $classes ) {
                return $classes . ' wux-native ';
            }
        );
        wp_enqueue_style( 'wux-native-2', plugins_url( 'wux-native.css', __FILE__ ), array(), '2.0.0' );
        wp_enqueue_script( 'wux-native-2', plugins_url( 'wux-native.js', __FILE__ ), array(), '2.0.0', true );
        wp_localize_script(
            'wux-native-2',
            'wuxNativeTable',
            array( 'label' => 0 === strpos( determine_locale(), 'ru' ) ? 'Прокручиваемая таблица' : 'Scrollable table' )
        );
    },
    30
);
