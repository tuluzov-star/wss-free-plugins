<?php
namespace WSS\WeightProducts;

use WC_Admin_Meta_Boxes;
use WC_Product;

defined( 'ABSPATH' ) || exit;

final class ProductEditor {
	public static function hooks(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( self::class, 'fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( self::class, 'save' ) );
		add_filter( 'manage_edit-product_columns', static function ( $columns ) {
			$columns['wss_weight'] = __( 'Price by weight', 'wss-weight-products' );
			return $columns;
		} );
		add_action( 'manage_product_posts_custom_column', static function ( $column, $id ) {
			if ( 'wss_weight' === $column && Weight::settings( wc_get_product( $id ) ) ) {
				echo esc_html__( 'Per kg', 'wss-weight-products' );
			}
		}, 10, 2 );
	}

	public static function fields(): void {
		global $product_object;
		if ( ! $product_object instanceof WC_Product ) {
			return;
		}
		$config = Weight::settings( $product_object );
		$values = $config ?? Weight::BASE;
		echo '<div class="options_group show_if_simple show_if_variable">';
		wp_nonce_field( 'wss_weight_save_' . $product_object->get_id(), 'wss_weight_nonce', false );
		woocommerce_wp_checkbox( array(
			'id'          => '_wss_weight_enabled',
			'value'       => $config ? 'yes' : 'no',
			'label'       => __( 'Price by weight', 'wss-weight-products' ),
			'description' => __( 'Enter regular and sale prices per kg. All variations inherit these weight limits.', 'wss-weight-products' ),
		) );
		$fields = array(
			'min'   => __( 'Minimum (kg)', 'wss-weight-products' ),
			'max'   => __( 'Maximum (kg)', 'wss-weight-products' ),
			'step'  => __( 'Step (kg)', 'wss-weight-products' ),
			'label' => __( 'Custom field label', 'wss-weight-products' ),
		);
		foreach ( $fields as $key => $title ) {
			woocommerce_wp_text_input( array(
				'id'    => '_wss_weight_' . $key,
				'value' => $values[ $key ],
				'label' => $title,
			) );
		}
		woocommerce_wp_checkbox( array(
			'id'          => '_wss_weight_stock',
			'value'       => $values['stock'],
			'label'       => __( 'Stock in grams', 'wss-weight-products' ),
			'description' => __( 'Required when managing stock. Set stock and thresholds in whole grams first (2.5 kg = 2500). This checkbox does not convert stock.', 'wss-weight-products' ),
		) );
		echo '</div>';
	}

	public static function save( WC_Product $product ): void {
		$nonce = $_POST['wss_weight_nonce'] ?? '';
		if ( ! is_string( $nonce ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $nonce ) ), 'wss_weight_save_' . $product->get_id() )
			|| ! current_user_can( 'edit_post', $product->get_id() ) || ! $product->is_type( array( 'simple', 'variable' ) ) ) {
			return;
		}
		if ( 'yes' !== ( $_POST['_wss_weight_enabled'] ?? '' ) ) {
			if ( Weight::settings( $product ) ) {
				$product->update_meta_data( '_wss_weight_enabled', 'no' );
			}
			return;
		}
		$settings = Weight::BASE;
		foreach ( array( 'min', 'max', 'step' ) as $key ) {
			$raw = wp_unslash( $_POST[ '_wss_weight_' . $key ] ?? '' );
			$settings[ $key ] = Weight::kg( Weight::mg( $raw ) );
		}
		$settings['label'] = sanitize_text_field( wp_unslash( $_POST['_wss_weight_label'] ?? '' ) );
		$settings['stock'] = 'yes' === ( $_POST['_wss_weight_stock'] ?? '' ) ? 'yes' : 'no';
		if ( ! Weight::valid_settings( $settings ) ) {
			WC_Admin_Meta_Boxes::add_error( __( 'Weight settings were not saved. Use positive values with minimum ≤ maximum and up to six decimal places, or three for stock in grams.', 'wss-weight-products' ) );
			return;
		}
		if ( $product->managing_stock() && 'yes' !== $settings['stock'] ) {
			WC_Admin_Meta_Boxes::add_error( __( 'Weight purchases are paused until stock in grams is confirmed.', 'wss-weight-products' ) );
		}
		$product->update_meta_data( '_wss_weight_enabled', 'yes' );
		foreach ( $settings as $key => $value ) {
			$product->update_meta_data( '_wss_weight_' . $key, $value );
		}
	}
}
