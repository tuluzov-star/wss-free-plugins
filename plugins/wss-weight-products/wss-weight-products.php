<?php
/**
 * Plugin Name: WSS Weight Products
 * Plugin URI: https://website-support.ru/plugins/wss-weight-products/
 * Description: Sell products by weight in WooCommerce. Choose kilograms per item and keep quantities in pieces.
 * Version: 1.0.0
 * Author: WSS
 * Author URI: https://website-support.ru/
 * Update URI: https://website-support.ru/plugins/wss-weight-products/
 * Requires at least: 6.5
 * Requires PHP: 8.2
 * Requires Plugins: woocommerce
 * WC requires at least: 9.0
 * WC tested up to: 11.4
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wss-weight-products
 * Domain Path: /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'WSS_WEIGHT_PRODUCTS_VERSION', '1.0.0' );
define( 'WSS_WEIGHT_PRODUCTS_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-wss-free-updater.php';
WSS_WEIGHT_PRODUCTS_Updater::register();
require_once __DIR__ . '/includes/class-wss-update-state-sanitizer.php';
WSS_Update_State_Sanitizer_20260915::register( WSS_WEIGHT_PRODUCTS_FILE );

require_once __DIR__ . '/includes/Plugin.php';

add_action( 'before_woocommerce_init', array( \WSS\WeightProducts\Plugin::class, 'compatibility' ) );
add_action( 'plugins_loaded', array( \WSS\WeightProducts\Plugin::class, 'boot' ), 40 );
