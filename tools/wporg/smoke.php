<?php
/** Disposable WordPress.org build fixture. Keep this file outside the plugin ZIP. */
defined( 'WP_CLI' ) && WP_CLI || exit( 2 );

function wss_org_assert( $value, string $test ): void {
	if ( ! $value ) {
		throw new RuntimeException( 'Failed: ' . $test );
	}
	WP_CLI::log( 'PASS ' . $test );
}

wss_org_assert( defined( 'WSS_ORG_CI' ) && WSS_ORG_CI && 'http://wss-test.test' === home_url()
	&& site_url() === home_url() && ! is_multisite() && 1 === get_current_user_id(), 'disposable site' );
wss_org_assert( defined( 'WSS_WEIGHT_PRODUCTS_VERSION' ) && '1.0.1' === WSS_WEIGHT_PRODUCTS_VERSION && defined( 'WC_VERSION' ), 'plugin and WooCommerce active' );
wss_org_assert( ! class_exists( 'WSS_WEIGHT_PRODUCTS_Updater', false ) && ! class_exists( 'WSS_Update_State_Sanitizer_20260915', false )
	&& ! has_filter( 'update_plugins_website-support.ru' ), 'custom updater absent' );
$plugin = get_file_data( WSS_WEIGHT_PRODUCTS_FILE, array( 'uri' => 'Update URI', 'dependency' => 'Requires Plugins' ) );
wss_org_assert( '' === $plugin['uri'] && 'woocommerce' === $plugin['dependency'], 'directory updates and dependency' );

$requests = array();
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$requests ) {
	foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $trace ) {
		if ( isset( $trace['file'] ) && str_starts_with( $trace['file'], dirname( WSS_WEIGHT_PRODUCTS_FILE ) . '/' ) ) {
			$requests[] = wp_parse_url( $url, PHP_URL_HOST );
			break;
		}
	}
	return new WP_Error( 'offline', 'No HTTP during this fixture' );
}, PHP_INT_MAX, 3 );
add_filter( 'pre_wp_mail', '__return_true' );
if ( ! WC()->cart || ! WC()->session ) {
	wc_load_cart();
}
$cart = WC()->cart;
$cart->empty_cart();
$example = do_shortcode( '[wss_weight_calculator]' );
wss_org_assert( str_contains( $example, 'data-wss-weight=' ) && ! str_contains( $example, 'name="wss_weight_kg"' ), 'standalone calculator' );
global $product;
$product = new WC_Product_Simple();
$product->set_name( 'Weight fixture' );
$product->set_status( 'publish' );
$product->set_regular_price( '24' );
$product->set_price( '24' );
$product->set_tax_status( 'none' );
$product->update_meta_data( '_wss_weight_enabled', 'yes' );
$product->save();
$id = $product->get_id();
foreach ( array( 'en' => 'Enter weight', 'ru' => 'Укажите вес' ) as $language => $caption ) {
	$_POST['wss_weight_lang'] = $language;
	ob_start();
	woocommerce_template_single_add_to_cart();
	$form = ob_get_clean();
	wss_org_assert( str_contains( $form, $caption ) && 1 === substr_count( $form, 'name="wss_weight_kg"' ), 'product form ' . $language );
}
// In a Russian request, the standard domain must support WordPress language packs.
add_filter( 'pre_determine_locale', $ru_locale = static fn() => 'ru_RU' );
add_filter( 'gettext_wss-weight-products', $translation = static function ( $translated, $source ) {
	return 'Enter weight' === $source ? 'Введите вес' : $translated;
}, 10, 2 );
wss_org_assert( 'Введите вес' === \WSS\WeightProducts\Labels::text( 'Enter weight' ), 'native translation domain' );
remove_filter( 'gettext_wss-weight-products', $translation, 10 );
remove_filter( 'pre_determine_locale', $ru_locale );
unset( $_POST['wss_weight_lang'] );
foreach ( array( '0.36', '<b>0.35</b>', '0.3%205', '3.5e-1', array( '0.35' ) ) as $bad ) {
	$_POST['wss_weight_kg'] = $bad;
	wss_org_assert( ! apply_filters( 'woocommerce_add_to_cart_validation', true, $id, 1 ), 'reject malformed or off-step POST' );
	wc_clear_notices();
}
foreach ( array( 'wss_weight_kg', 'weight_needed', '_measurement_needed' ) as $field ) {
	unset( $_POST['wss_weight_kg'] );
	$_POST[ $field ] = ' 0,35 ';
	wss_org_assert( apply_filters( 'woocommerce_add_to_cart_validation', true, $id, 1 ), 'valid decimal POST ' . $field );
	unset( $_POST[ $field ] );
}
wss_org_assert( ! $cart->add_to_cart( $id, 1, 0, array(), array( 'wss_weight_kg' => '0.36' ) ), 'reject off-step weight' );
wc_clear_notices();
$key = $cart->add_to_cart( $id, 3, 0, array(), array( 'wss_weight_kg' => '0,35', 'wss_weight_rate' => 0 ) );
$cart->calculate_totals();
$cart->calculate_totals();
wss_org_assert( $key && abs( $cart->get_subtotal() - 25.2 ) < 0.00001 && 3 === (int) $cart->get_cart_item( $key )['quantity'], 'authoritative server total' );
$order = wc_create_order();
WC()->checkout()->create_order_line_items( $order, $cart );
$order->calculate_totals();
$order->save();
$items = array_values( wc_get_order( $order->get_id() )->get_items() );
wss_org_assert( 1 === count( $items ) && '1.05' === $items[0]->get_meta( '_wss_weight_total_kg' ), 'order metadata' );
wss_org_assert( ! $requests, 'no plugin HTTP requests' );
$cart->empty_cart();
WP_CLI::log( 'WSS_WPORG_PASS' );
