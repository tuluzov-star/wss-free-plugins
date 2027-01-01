<?php
namespace WSS\WeightProducts;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use WC_Product;

defined( 'ABSPATH' ) || exit;

final class Cart {
	public static function hooks(): void {
		add_filter( 'woocommerce_store_api_add_to_cart_data', array( self::class, 'store_request' ), 20, 2 );
		add_filter( 'woocommerce_add_to_cart_validation', array( self::class, 'validate_add' ), 20, 6 );
		add_filter( 'woocommerce_add_cart_item_data', array( self::class, 'identity' ), 20, 4 );
		add_filter( 'woocommerce_add_cart_item', array( self::class, 'price' ), 20 );
		add_filter( 'woocommerce_get_cart_item_from_session', array( self::class, 'restore' ), 20 );
		add_action( 'woocommerce_before_calculate_totals', array( self::class, 'reprice' ), 100 );
		add_filter( 'woocommerce_update_cart_validation', array( self::class, 'validate_update' ), 20, 4 );
		add_filter( 'woocommerce_store_api_product_quantity_maximum', array( self::class, 'maximum' ), 20, 3 );
		add_action( 'woocommerce_check_cart_items', array( self::class, 'check' ), 20 );
		add_action( 'woocommerce_store_api_cart_errors', array( self::class, 'store_check' ), 20, 2 );
		add_filter( 'woocommerce_get_item_data', array( self::class, 'details' ), 20, 2 );
		add_filter( 'woocommerce_cart_item_price', array( self::class, 'rate' ), 20, 2 );
	}

	public static function store_request( $data, $request ) {
		if ( Weight::settings( wc_get_product( $data['id'] ) ) ) {
			$data['cart_item_data'][ Weight::KEY ] = $request['extensions']['wss-weight-products']['kg'] ?? '';
		}
		return $data;
	}

	private static function selected( array $data ): int {
		if ( array_key_exists( Weight::KEY, $data ) ) {
			return Weight::mg( $data[ Weight::KEY ] );
		}
		// WooCommerce authenticates its own cart request. No client price is consumed.
		$value = $_POST[ Weight::KEY ] ?? $_POST['weight_needed'] ?? $_POST['_measurement_needed'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		return Weight::mg( wp_unslash( $value ) );
	}

	private static function remaining( WC_Product $product, string $skip ): int {
		$session = WC()->session;
		$exclude = $session ? (int) ( $session->get( 'store_api_draft_order' ) ?: $session->get( 'order_awaiting_payment' ) ) : 0;
		$grams   = (int) $product->get_stock_quantity() - (int) wc_get_held_stock_quantity( $product, $exclude );
		foreach ( WC()->cart->cart_contents ?? array() as $key => $line ) {
			if ( $key !== $skip && isset( $line[ Weight::KEY ] )
				&& $product->get_stock_managed_by_id() === $line['data']->get_stock_managed_by_id() ) {
				$grams -= intdiv( Weight::mg( $line[ Weight::KEY ] ), 1000 ) * (int) $line['quantity'];
			}
		}
		return max( 0, $grams );
	}

	public static function maximum( $limit, $product, $line ) {
		$config = Weight::settings( $product );
		if ( $config && 'yes' === $config['stock'] && $product->managing_stock() && ! $product->backorders_allowed() ) {
			$grams = intdiv( Weight::mg( $line[ Weight::KEY ] ?? $config['min'] ), 1000 );
			if ( $grams > 0 ) {
				return min( $limit, intdiv( self::remaining( $product, $line['key'] ?? '' ), $grams ) );
			}
		}
		return $limit;
	}

	private static function error( WC_Product $product, array $settings, int $mg, mixed $count, string $skip = '' ): string {
		if ( ! Weight::accepts( $settings, $mg ) || ! is_numeric( $count ) || $count < 1
			|| (float) $count !== (float) (int) $count || $count > intdiv( PHP_INT_MAX, $mg ) ) {
			return Labels::text( 'Check the weight, step and quantity.' );
		}
		if ( $product->managing_stock() ) {
			if ( 'yes' !== $settings['stock'] ) {
				return Labels::text( 'Weight purchases are temporarily unavailable.' );
			}
			if ( ! $product->backorders_allowed() && intdiv( $mg, 1000 ) * $count > self::remaining( $product, $skip ) ) {
				return Labels::text( 'There is not enough stock for the selected total weight.' );
			}
		}
		return '';
	}

	private static function notice( string $message ): bool {
		if ( '' !== $message && ! wc_has_notice( $message, 'error' ) ) {
			wc_add_notice( esc_html( $message ), 'error' );
		}
		return '' === $message;
	}

	public static function validate_add( $passed, $id, $quantity, $variation = 0, $attributes = array(), $data = array() ) {
		$product = wc_get_product( $variation ?: $id );
		$config  = Weight::settings( $product );
		return ! $passed || ! $config ? $passed : self::notice( self::error( $product, $config, self::selected( $data ), $quantity ) );
	}

	/** Only the canonical selection belongs in cart identity. Never persist a submitted rate. */
	public static function identity( $data, $id, $variation, $quantity ) {
		$product = wc_get_product( $variation ?: $id );
		$config  = Weight::settings( $product );
		unset( $data['wss_weight_rate'] );
		if ( ! $config ) {
			unset( $data[ Weight::KEY ] );
			return $data;
		}
		$mg    = self::selected( $data );
		$error = self::error( $product, $config, $mg, $quantity );
		if ( $error ) {
			// This filter also runs for direct WC_Cart calls and before Store API validation.
			throw new RouteException( 'wss_weight_invalid', esc_html( $error ), 400 );
		}
		$data[ Weight::KEY ] = Weight::kg( $mg );
		unset( $data['pricing_item_meta_data'] );
		return $data;
	}

	public static function restore( $line ) {
		if ( ! isset( $line[ Weight::KEY ] ) && isset( $line['pricing_item_meta_data'] ) && Weight::settings( $line['data'] ) ) {
			$legacy = $line['pricing_item_meta_data'];
			$line[ Weight::KEY ] = Weight::measured_kg( $legacy );
			$line['quantity'] = $legacy['_quantity'] ?? $line['quantity'];
		}
		return self::price( $line );
	}

	/** Work with a fresh clone per line. A second calculation must not multiply a previous result. */
	public static function price( $line ) {
		if ( ! isset( $line[ Weight::KEY ] ) ) {
			return $line;
		}
		$base     = wc_get_product( $line['variation_id'] ?: $line['product_id'] );
		$settings = Weight::settings( $base );
		$mg       = Weight::mg( $line[ Weight::KEY ] );
		unset( $line['wss_weight_rate'] );
		if ( ! $settings || ! Weight::accepts( $settings, $mg ) ) {
			return $line;
		}
		$kg      = Weight::kg( $mg );
		$product = clone $base;
		foreach ( array( 'regular_price', 'sale_price', 'price' ) as $field ) {
			$rate = $base->{ 'get_' . $field }();
			if ( '' !== $rate ) {
				$product->{ 'set_' . $field }( wc_format_decimal( (float) $rate * (float) $kg, max( 8, wc_get_price_decimals() + 4 ), true ) );
			}
		}
		$product->set_weight( wc_get_weight( (float) $kg, get_option( 'woocommerce_weight_unit', 'kg' ), 'kg' ) );
		$line['data']                   = $product;
		$line[ Weight::KEY ]            = $kg;
		$line['wss_weight_rate']        = $base->get_price();
		$line['pricing_item_meta_data'] = Weight::measurement( $kg, (int) $line['quantity'] );
		return $line;
	}

	public static function reprice( $cart ): void {
		foreach ( $cart->cart_contents as $key => $line ) {
			if ( isset( $line[ Weight::KEY ] ) ) {
				$cart->cart_contents[ $key ] = self::price( $line );
			}
		}
	}

	public static function line_error( array $line, string $key, mixed $count ): string {
		$config = Weight::settings( $line['data'] );
		if ( ! $config ) {
			return isset( $line[ Weight::KEY ] ) ? Labels::text( 'The weight options changed. Remove this item and select it again.' ) : '';
		}
		return self::error( $line['data'], $config, Weight::mg( $line[ Weight::KEY ] ?? null ), $count, $key );
	}

	public static function validate_update( $passed, $key, $line, $quantity ) {
		return $passed && ( ( is_numeric( $quantity ) && 0.0 === (float) $quantity ) || self::notice( self::line_error( $line, $key, $quantity ) ) );
	}

	public static function check(): void {
		foreach ( WC()->cart->get_cart() as $key => $line ) {
			self::notice( self::line_error( $line, $key, $line['quantity'] ) );
		}
	}

	public static function store_check( $errors, $cart ): void {
		foreach ( $cart->get_cart() as $key => $line ) {
			$message = self::line_error( $line, $key, $line['quantity'] );
			if ( $message ) {
				$errors->add( 'wss_weight_invalid', $message );
				return;
			}
		}
	}

	public static function rate( $html, $line ) {
		if ( ! isset( $line['wss_weight_rate'], $line[ Weight::KEY ] ) ) {
			return $html;
		}
		$price = wc_get_price_to_display( $line['data'], array( 'price' => $line['wss_weight_rate'], 'display_context' => 'cart' ) );
		return wc_price( $price ) . ' / ' . esc_html( Labels::text( 'kg' ) );
	}

	public static function details( $details, $line ) {
		if ( ! isset( $line['wss_weight_rate'], $line[ Weight::KEY ] ) ) {
			return $details;
		}
		$config = Weight::settings( $line['data'] );
		$kg     = $line[ Weight::KEY ];
		$unit   = ' ' . Labels::text( 'kg' );
		$details[] = array( 'key' => esc_html( Labels::label( $config['label'] ?? '', 'Weight' ) ), 'value' => Weight::display( $kg ) . $unit );
		if ( $line['quantity'] > 1 ) {
			$total = Weight::kg( Weight::mg( $kg ) * (int) $line['quantity'] );
			$details[] = array( 'key' => Labels::text( 'Total weight' ), 'value' => Weight::display( $total ) . $unit );
		}
		$details[] = array( 'key' => Labels::text( 'Rate' ), 'value' => wp_strip_all_tags( self::rate( '', $line ) ) );
		return $details;
	}
}
