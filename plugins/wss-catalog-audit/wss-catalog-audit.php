<?php
/**
 * Plugin Name: WSS Catalog Audit Free
 * Description: Аудит каталога WooCommerce, отчёты, история и фоновые проверки.
 * Version: 0.150.0
 * Requires at least: 6.5
 * Requires PHP: 8.2
 * Requires Plugins: woocommerce
 * WC requires at least: 9.0
 * WC tested up to: 11.4
 * Author: WSS
 * License: GPL-2.0-or-later
 * Text Domain: wss-catalog-audit
 * Update URI: https://website-support.ru/plugins/wss-catalog-audit/
 */
namespace WSS\CatalogAudit;

defined( 'ABSPATH' ) || exit;

const VERSION = '0.150.0';
const FILE = __FILE__;
const PRO = false;

require_once __DIR__ . '/includes/Background.php';
Background::register();
require_once __DIR__ . '/includes/Updates.php';
Updates::register();

add_shortcode( 'wss_catalog_audit_demo', static function (): string {
    require_once __DIR__ . '/includes/demo.php';
    return demo_report();
} );

add_action( 'before_woocommerce_init', static function () {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', FILE, true );
    }
} );

register_activation_hook( FILE, static function ( $network ) {
    require_once __DIR__ . '/includes/Audit.php';
    Audit::install( (bool) $network );
} );

function load_audit(): void {
    require_once __DIR__ . '/includes/History.php';
    require_once __DIR__ . '/includes/Changes.php';
    require_once __DIR__ . '/includes/HistoryControl.php';
    require_once __DIR__ . '/includes/Batch.php';
    require_once __DIR__ . '/includes/Priority.php';
    require_once __DIR__ . '/includes/Commerce.php';
    require_once __DIR__ . '/includes/Content.php';
    require_once __DIR__ . '/includes/ContentReport.php';
    require_once __DIR__ . '/includes/Characteristics.php';
    require_once __DIR__ . '/includes/Profiles.php';

    require_once __DIR__ . '/includes/Storefront.php';
    require_once __DIR__ . '/includes/SeoPage.php';
    require_once __DIR__ . '/includes/Seo.php';
    require_once __DIR__ . '/includes/Trial.php';
    require_once __DIR__ . '/includes/Library.php';
    require_once __DIR__ . '/includes/Images.php';
    require_once __DIR__ . '/includes/Rules.php';
    require_once __DIR__ . '/includes/Audit.php';
    require_once __DIR__ . '/includes/Dashboard.php';
    require_once __DIR__ . '/includes/Admin.php';
}
if ( is_admin() ) {
    load_audit();
    add_action( 'admin_post_wss_ca_history', [ HistoryControl::class, 'post' ] );
    add_action( 'admin_post_wss_ca_rules', [ Admin::class, 'rules' ] );
    add_action( 'admin_menu', [ Admin::class, 'menu' ], 60 );
    add_filter( 'plugin_action_links_' . plugin_basename( FILE ), [ Admin::class, 'links' ] );
    add_action( 'wp_ajax_wss_catalog_audit', [ Admin::class, 'ajax' ] );
    add_action( 'admin_post_wss_catalog_csv', [ Admin::class, 'export' ] );
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    \WP_CLI::add_command( 'wss-catalog-audit status', static function () {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            \WP_CLI::error( 'Укажите пользователя с правом manage_woocommerce через --user.' );
        }
        require_once __DIR__ . '/includes/Audit.php';
        try {
            $s = Audit::state();
            if ( ! is_string( $s['phase'] ?? null ) ) {
                throw new \UnexpectedValueException();
            }
            \WP_CLI::line( wp_json_encode( [
                'version'    => VERSION,
                'edition'    => 'Free',
                'phase'      => $s['phase'],
                'total'      => (int) ( $s['total'] ?? 0 ),
                'seen'       => (int) ( $s['seen'] ?? 0 ),
                'flagged'    => (int) ( $s['flagged'] ?? 0 ),
                'reused'     => (int) ( $s['reused'] ?? 0 ),
                'background' => ! empty( $s['job'] ),
                'scheduler'  => Background::available(),
                'has_error'  => ! empty( $s['error'] ),
            ] ) );
        } catch ( \Throwable $e ) {
            \WP_CLI::error( 'Не удалось прочитать состояние аудита. Проверьте таблицу отчёта.' );
        }
    }, [ 'shortdesc' => 'Показать состояние аудита в JSON без изменения отчёта.' ] );
}


// WSS UX native 2
add_action('admin_enqueue_scripts',static function () {
    global $plugin_page;
    if (is_network_admin() || is_user_admin() || !in_array($plugin_page ?? '', ["wss-catalog-audit"], true)) return;
    add_filter('admin_body_class',static fn($classes)=>$classes.' wux-native ');
    wp_enqueue_style('wux-native-2',plugins_url('wux-native.css',__FILE__),[],'2.0.0');
    wp_enqueue_script('wux-native-2',plugins_url('wux-native.js',__FILE__),[],'2.0.0',true);
    wp_localize_script('wux-native-2','wuxNativeTable',['label'=>str_starts_with(determine_locale(),'ru')?'Прокручиваемая таблица':'Scrollable table']);
},30);
