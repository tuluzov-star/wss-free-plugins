<?php
namespace WSS\WeightProducts;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/** Store canonical kg strings. Do step and stock arithmetic in integer milligrams. */
final class Weight {
	public const KEY = 'wss_weight_kg';
	public const BASE = array( 'min' => '0.1', 'max' => '5', 'step' => '0.05', 'label' => '', 'stock' => 'no' );

	public static function mg( mixed $number ): int {
		if ( ! is_scalar( $number ) || is_bool( $number ) ) {
			return 0;
		}
		$text = str_replace( ',', '.', trim( (string) $number ) );
		if ( ! preg_match( '/^(?:[0-9]{1,6}(?:\.[0-9]{1,6})?|\.[0-9]{1,6})$/D', $text ) ) {
			return 0;
		}
		$parts = explode( '.', $text );
		return (int) $parts[0] * 1000000 + (int) str_pad( $parts[1] ?? '', 6, '0' );
	}

	public static function kg( int $mg ): string {
		return rtrim( rtrim( sprintf( '%d.%06d', intdiv( $mg, 1000000 ), $mg % 1000000 ), '0' ), '.' );
	}

	public static function display( string $kg ): string {
		return str_replace( '.', wc_get_price_decimal_separator(), $kg );
	}

	public static function settings( mixed $product ): ?array {
		if ( ! $product instanceof WC_Product || ! $product->is_type( array( 'simple', 'variation', 'variable' ) ) ) {
			return null;
		}
		$id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		if ( ! $id ) {
			return null;
		}
		$enabled = get_post_meta( $id, '_wss_weight_enabled', true );
		if ( '' === $enabled ) {
			// A site can supply a private migration adapter without shipping store identifiers.
			$legacy = apply_filters( 'wss_weight_products_legacy_settings', self::legacy( get_post_meta( $id, '_wc_price_calculator', true ) ), $id );
			return is_array( $legacy ) ? array_intersect_key( $legacy, self::BASE ) + self::BASE : null;
		}
		if ( 'yes' !== $enabled ) {
			return null;
		}
		$options = self::BASE;
		foreach ( $options as $key => $default ) {
			$value = get_post_meta( $id, '_wss_weight_' . $key, true );
			$options[ $key ] = '' === $value ? $default : $value;
		}
		return $options;
	}

	private static function legacy( mixed $source ): ?array {
		$pricing = $source['weight']['pricing'] ?? array();
		$weight  = $source['weight']['weight'] ?? array();
		if ( 'weight' !== ( $source['calculator_type'] ?? '' )
			|| 'yes' !== ( $pricing['enabled'] ?? '' ) || 'yes' !== ( $pricing['calculator']['enabled'] ?? '' )
			|| 'kg' !== ( $pricing['unit'] ?? 'kg' ) || 'kg' !== ( $weight['unit'] ?? 'kg' ) ) {
			return null;
		}
		$settings = self::BASE;
		foreach ( array( 'min', 'max', 'step' ) as $key ) {
			$value = $weight['input_attributes'][ $key ] ?? '';
			if ( '' !== $value ) {
				$settings[ $key ] = self::kg( self::mg( $value ) );
			}
		}
		$settings['label'] = sanitize_text_field( $weight['label'] ?? '' );
		return $settings;
	}

	public static function valid_settings( array $settings ): bool {
		$min  = self::mg( $settings['min'] );
		$max  = self::mg( $settings['max'] );
		$step = self::mg( $settings['step'] );
		return $min && $step && $max >= $min
			&& ( 'yes' !== $settings['stock'] || ( 0 === $min % 1000 && 0 === $step % 1000 && 0 === $max % 1000 ) );
	}

	public static function accepts( array $settings, int $mg ): bool {
		$min = self::mg( $settings['min'] );
		return self::valid_settings( $settings ) && $mg >= $min && $mg <= self::mg( $settings['max'] )
			&& 0 === ( $mg - $min ) % self::mg( $settings['step'] );
	}

	public static function measurement( string $kg, int $count ): array {
		return array(
			'weight'                   => array( 'unit' => 'kg', 'value' => $kg ),
			'_measurement_needed_unit' => 'kg',
			'_measurement_needed'      => (float) $kg,
			'_quantity'                => $count,
		);
	}

	public static function measured_kg( mixed $data ): string {
		$weight = $data['weight'] ?? '';
		$value  = $data['_measurement_needed'] ?? ( is_array( $weight ) ? ( $weight['value'] ?? '' ) : $weight );
		$unit   = $data['_measurement_needed_unit'] ?? ( $weight['unit'] ?? 'kg' );

		// Recover the writer's exact decimal only if its paired float and unit agree.
		if ( is_float( $value ) && 'kg' === $unit && is_array( $weight )
			&& 'kg' === ( $weight['unit'] ?? null ) && is_string( $weight['value'] ?? null )
			&& self::mg( $weight['value'] ) > 0 && (float) $weight['value'] === $value ) {
			$value = $weight['value'];
		}
		$mg     = self::mg( $value );
		return match ( $unit ) {
			'kg' => self::kg( $mg ),
			'g'  => 0 === $mg % 1000 ? self::kg( intdiv( $mg, 1000 ) ) : '',
			default => '',
		};
	}
}
