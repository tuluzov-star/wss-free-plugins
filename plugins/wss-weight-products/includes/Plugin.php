<?php
namespace WSS\WeightProducts;

use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	public static function compatibility(): void {
		if ( class_exists( FeaturesUtil::class ) ) {
			foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $feature ) {
				FeaturesUtil::declare_compatibility( $feature, WSS_WEIGHT_PRODUCTS_FILE, true );
			}
		}
	}

	/** Recognise the earlier store-specific edition by its public configuration API. */
	public static function conflict(): bool {
		if ( class_exists( 'WC_Measurement_Price_Calculator', false )
			|| class_exists( 'WC_Measurement_Price_Calculator_Loader', false )
			|| function_exists( 'wc_measurement_price_calculator' ) ) {
			return true;
		}
		foreach ( get_declared_classes() as $class ) {
			if ( str_ends_with( $class, '_Weight_Products_Settings' )
				&& defined( $class . '::LEGACY_META' )
				&& '_wc_price_calculator' === constant( $class . '::LEGACY_META' )
				&& is_callable( array( $class, 'get_config' ) ) ) {
				return true;
			}
		}
		return false;
	}

	public static function boot(): void {
		add_action( 'init', static function () {
			load_plugin_textdomain( 'wss-weight-products', false, dirname( plugin_basename( WSS_WEIGHT_PRODUCTS_FILE ) ) . '/languages' );
		} );
		if ( ! class_exists( 'WooCommerce' ) || self::conflict() ) {
			add_action( 'admin_notices', static function () {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}
				$message = class_exists( 'WooCommerce' )
					? __( 'WSS Weight Products is paused. Disable the previous Weight Products edition or Measurement Price Calculator before using WSS.', 'wss-weight-products' )
					: __( 'WSS Weight Products requires WooCommerce.', 'wss-weight-products' );
				echo '<div class="notice notice-warning"><p>' . esc_html( $message ) . '</p></div>';
			} );
			return;
		}
		require_once __DIR__ . '/Weight.php';
		require_once __DIR__ . '/Labels.php';
		require_once __DIR__ . '/ProductEditor.php';
		require_once __DIR__ . '/ProductForm.php';
		require_once __DIR__ . '/Cart.php';
		require_once __DIR__ . '/Orders.php';
		if ( is_admin() ) {
			ProductEditor::hooks();
		}
		ProductForm::hooks();
		Cart::hooks();
		Orders::hooks();
	}
}
