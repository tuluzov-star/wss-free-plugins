<?php
namespace WSS\WeightProducts;

use WC_Order_Item_Product;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

defined( 'ABSPATH' ) || exit;

final class Orders {
	public static function hooks(): void {
		add_action( 'woocommerce_checkout_create_order_line_item', array( self::class, 'record' ), 20, 3 );
		add_filter( 'woocommerce_order_again_cart_item_data', array( self::class, 'again' ), 20, 2 );
		add_filter( 'woocommerce_order_item_quantity', array( self::class, 'stock_units' ), 20, 3 );
		add_filter( 'woocommerce_can_restock_refunded_items', array( self::class, 'restock' ), PHP_INT_MAX, 3 );
	}

	public static function record( $item, $key, $line ): void {
		if ( ! $item instanceof WC_Order_Item_Product ) {
			return;
		}
		$error = Cart::line_error( $line, $key, $line['quantity'] );
		if ( $error ) {
			throw new RouteException( 'wss_weight_invalid', esc_html( $error ), 400 );
		}
		if ( ! isset( $line[ Weight::KEY ] ) ) {
			return;
		}
		// Abort on stale/tampered prices. WooCommerce remains the authority for coupons and tax.
		$fresh = Cart::price( $line );
		if ( ! isset( $fresh['wss_weight_rate'] ) || '' === $fresh['wss_weight_rate']
			|| (float) $fresh['data']->get_price() !== (float) $line['data']->get_price() ) {
			throw new RouteException( 'wss_weight_price', esc_html( Labels::text( 'The price changed. Refresh your cart before checking out.' ) ), 409 );
		}
		$settings = Weight::settings( $line['data'] );
		$kg       = $fresh[ Weight::KEY ];
		$count    = (int) $line['quantity'];
		$total    = Weight::kg( Weight::mg( $kg ) * $count );
		$label    = Labels::label( $settings['label'], 'Weight' );
		$item->add_meta_data( $label . ' (' . Labels::text( 'kg' ) . ')', Weight::display( $kg ), true );
		$item->add_meta_data( '_wss_weight_kg', $kg, true );
		$item->add_meta_data( '_wss_weight_total_kg', $total, true );
		$item->add_meta_data( '_wss_weight_rate', $fresh['wss_weight_rate'], true );
		$item->add_meta_data( '_measurement_data', Weight::measurement( $kg, $count ), true );
		if ( 'yes' === $settings['stock'] && $line['data']->managing_stock() ) {
			$item->add_meta_data( '_wss_weight_grams_per_item', intdiv( Weight::mg( $kg ), 1000 ), true );
		}
	}

	public static function again( $data, $item ) {
		if ( $item instanceof WC_Order_Item_Product && Weight::settings( $item->get_product() ) ) {
			$kg = $item->get_meta( '_wss_weight_kg' );
			$data[ Weight::KEY ] = $kg ?: Weight::measured_kg( $item->get_meta( '_measurement_data' ) );
		}
		return $data;
	}

	/** Reservation and reduction consume integer grams, while the order keeps piece counts. */
	public static function stock_units( $quantity, $order, $item ) {
		$grams = $item instanceof WC_Order_Item_Product ? (int) $item->get_meta( '_wss_weight_grams_per_item' ) : 0;
		return $grams > 0 ? $grams * $quantity : $quantity;
	}

	/** Re-enter WooCommerce with adjusted refund quantities to preserve native notes and mixed orders. */
	public static function restock( $allowed, $order, $lines ) {
		static $inside = false;
		if ( ! $allowed || $inside || ! is_array( $lines ) ) {
			return $allowed;
		}
		$changed = false;
		foreach ( $lines as $id => $refund ) {
			if ( empty( $refund['qty'] ) ) {
				continue;
			}
			$item  = $order->get_item( $id );
			$grams = $item instanceof WC_Order_Item_Product ? (int) $item->get_meta( '_wss_weight_grams_per_item' ) : 0;
			if ( $grams > 0 ) {
				$remaining = max( 0, (int) $item->get_meta( '_reduced_stock' ) );
				$lines[ $id ]['qty'] = min( $remaining, $grams * absint( $refund['qty'] ) );
				$changed = true;
			}
		}
		if ( ! $changed ) {
			return $allowed;
		}
		$inside = true;
		try {
			wc_restock_refunded_items( $order, $lines );
		} finally {
			$inside = false;
		}
		return false;
	}
}
