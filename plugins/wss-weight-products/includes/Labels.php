<?php
namespace WSS\WeightProducts;

defined( 'ABSPATH' ) || exit;

final class Labels {
	public static function language(): string {
		// Presentation hint only. The Store API and checkout keep their own authentication.
		$hint = $_POST['wss_weight_lang'] ?? $_GET['wss_weight_lang'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification
		$lang = in_array( $hint, array( 'ru', 'en' ), true ) ? $hint : '';
		if ( ! $lang && function_exists( 'pll_current_language' ) ) {
			$lang = pll_current_language( 'slug' );
		}
		$lang = apply_filters( 'wss_weight_products_language', $lang ?: determine_locale() );
		return is_string( $lang ) && preg_match( '/^ru(?:[-_]|$)/i', $lang ) ? 'ru' : 'en';
	}

	/** Read a separate catalogue for AJAX without changing WordPress's global locale. */
	public static function text( string $message, ?string $language = null ): string {
		$language ??= self::language();
		if ( 'en' === $language ) {
			return $message;
		}
		if ( 'ru_RU' === determine_locale() ) {
			return translate( $message, 'wss-weight-products' );
		}
		static $ru;
		if ( null === $ru ) {
			$ru = new \MO();
			$ru->import_from_file( dirname( __DIR__ ) . '/languages/wss-weight-products-ru_RU.mo' );
		}
		return $ru->translate( $message );
	}

	public static function label( mixed $label, string $fallback ): string {
		if ( ! is_string( $label ) || in_array( $label, array( '', 'Укажите вес', 'Enter weight', 'Вес', 'Weight' ), true ) ) {
			return self::text( $fallback );
		}
		return $label;
	}

	public static function hidden(): void {
		printf( '<input type="hidden" name="wss_weight_lang" value="%s">', esc_attr( self::language() ) );
	}

	public static function endpoint( $url, $action ) {
		// Keep WooCommerce's literal endpoint token intact when adding the hint.
		return add_query_arg( array( 'wc-ajax' => $action, 'wss_weight_lang' => self::language() ), $url );
	}
}
