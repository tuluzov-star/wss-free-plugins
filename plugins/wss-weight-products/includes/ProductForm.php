<?php
namespace WSS\WeightProducts;

defined( 'ABSPATH' ) || exit;

final class ProductForm {
	public static function hooks(): void {
		add_shortcode( 'wss_weight_calculator', array( self::class, 'example' ) );
		add_action( 'woocommerce_before_add_to_cart_button', array( self::class, 'product' ) );
		add_action( 'woocommerce_before_add_to_cart_quantity', array( self::class, 'quantity' ) );
		add_filter( 'woocommerce_get_price_html', array( self::class, 'price' ), 20, 2 );
		add_filter( 'woocommerce_loop_add_to_cart_link', array( self::class, 'link' ), 20, 3 );
		add_filter( 'woocommerce_get_availability_text', array( self::class, 'availability' ), 20, 2 );
		add_filter( 'render_block_woocommerce/add-to-cart-with-options', array( self::class, 'block' ), 20, 3 );
		add_filter( 'woocommerce_ajax_get_endpoint', array( Labels::class, 'endpoint' ), 20, 2 );
		add_action( 'woocommerce_cart_actions', array( Labels::class, 'hidden' ) );
		add_action( 'woocommerce_checkout_after_customer_details', array( Labels::class, 'hidden' ) );
		add_action( 'wp_enqueue_scripts', static function () {
			global $post;
			if ( is_product() || ( $post instanceof \WP_Post && has_shortcode( $post->post_content, 'wss_weight_calculator' ) ) ) {
				self::assets();
			}
		} );
	}

	private static function assets(): void {
		$url = plugin_dir_url( WSS_WEIGHT_PRODUCTS_FILE ) . 'assets/';
		wp_enqueue_style( 'wss-weight-products', $url . 'weight.css', array(), WSS_WEIGHT_PRODUCTS_VERSION );
		wp_enqueue_script( 'wss-weight-products', $url . 'weight.js', array( 'jquery' ), WSS_WEIGHT_PRODUCTS_VERSION, true );
	}

	public static function price( $html, $product ) {
		if ( '' === $html || ! Weight::settings( $product ) || str_contains( $html, 'wss-weight-unit' ) ) {
			return $html;
		}
		return $html . ' <span class="wss-weight-unit">/ ' . esc_html( Labels::text( 'kg' ) ) . '</span>';
	}

	public static function link( $html, $product, $args = array() ) {
		if ( ! Weight::settings( $product ) || ! $product->is_in_stock() || ! $product->is_purchasable() ) {
			return $html;
		}
		$classes = preg_split( '/\s+/', $args['class'] ?? 'button' );
		$classes = array_diff( $classes, array( 'ajax_add_to_cart', 'add_to_cart_button' ) );
		return sprintf(
			'<a class="%s" href="%s" aria-label="%s">%s</a>',
			esc_attr( implode( ' ', $classes ) ),
			esc_url( $product->get_permalink() ),
			esc_attr( sprintf( Labels::text( 'Choose weight for %s' ), $product->get_name() ) ),
			esc_html( Labels::text( 'Choose weight' ) )
		);
	}

	/** The interactive options block does not forward arbitrary form fields to the Store API. */
	public static function block( $html, $parsed, $block ) {
		global $product;
		$target = isset( $block->context['postId'] ) ? wc_get_product( $block->context['postId'] ) : $product;
		if ( ! Weight::settings( $target ) || $target->is_type( 'variation' ) ) {
			return $html;
		}
		$previous = $product;
		$product  = $target;
		ob_start();
		try {
			woocommerce_template_single_add_to_cart();
			return ob_get_contents();
		} finally {
			ob_end_clean();
			$product = $previous;
		}
	}

	public static function availability( $text, $product ) {
		$config = Weight::settings( $product );
		if ( ! $config || ! $product->managing_stock() ) {
			return $text;
		}
		if ( 'yes' !== $config['stock'] ) {
			return Labels::text( 'Weight purchases are temporarily unavailable.' );
		}
		$stock = (int) $product->get_stock_quantity();
		if ( '' === $text || $stock <= 0 ) {
			return $text;
		}
		return sprintf( Labels::text( '%s kg in stock' ), Weight::display( Weight::kg( $stock * 1000 ) ) );
	}

	public static function quantity(): void {
		global $product;
		if ( Weight::settings( $product ) && ! $product->is_sold_individually() ) {
			echo '<span class="wss-weight-quantity">' . esc_html( Labels::text( 'Quantity' ) ) . '</span>';
		}
	}

	public static function product(): void {
		global $product;
		$config = Weight::settings( $product );
		if ( ! $config ) {
			return;
		}
		$price = $product->is_type( 'variable' ) ? null : wc_get_price_to_display( $product );
		self::calculator( $config, $price, false );
	}

	/** Read-only example using the same view as a purchasable product. */
	public static function example(): string {
		ob_start();
		self::calculator( Weight::BASE, 24.0, true );
		return ob_get_clean();
	}

	private static function calculator( array $settings, ?float $price, bool $demo ): void {
		self::assets();
		$language = $demo ? 'en' : Labels::language();
		$unit     = Labels::text( 'kg', $language );
		$label    = $demo ? 'Enter weight' : Labels::label( $settings['label'], 'Enter weight' );
		$id       = wp_unique_id( 'wss-weight-' );
		$start    = $demo ? '0.35' : $settings['min'];
		$options  = array(
			'min'       => $settings['min'],
			'max'       => $settings['max'],
			'step'      => $settings['step'],
			'price'     => $price,
			'decimals'  => wc_get_price_decimals(),
			'separator' => wc_get_price_decimal_separator(),
			'thousands' => wc_get_price_thousand_separator(),
			'format'    => html_entity_decode( get_woocommerce_price_format(), ENT_QUOTES, 'UTF-8' ),
			'symbol'    => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
			'unit'      => $unit,
			'invalid'   => Labels::text( 'Check the weight, step and quantity.', $language ),
			'choose'    => Labels::text( 'Choose a variation to see the total.', $language ),
		);
		?>
		<div class="wss-weight" lang="<?php echo esc_attr( $language ); ?>" data-wss-weight="<?php echo esc_attr( wp_json_encode( $options ) ); ?>">
			<?php if ( $demo ) : ?>
				<p><strong>Try the weight calculator</strong></p>
				<p><?php echo wp_kses_post( wc_price( $price ) ); ?> / kg. This example does not add items to your cart.</p>
			<?php else : ?>
				<?php Labels::hidden(); ?>
				<input type="hidden" name="weight_needed" value="<?php echo esc_attr( $start ); ?>">
				<input type="hidden" name="_measurement_needed" value="<?php echo esc_attr( $start ); ?>">
				<input type="hidden" name="_measurement_needed_unit" value="kg">
			<?php endif; ?>
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label . ' (' . $unit . ')' ); ?></label>
			<div class="wss-weight-controls">
				<button type="button" data-wss-step="-1" aria-label="<?php echo esc_attr( Labels::text( 'Decrease weight', $language ) ); ?>">−</button>
				<input id="<?php echo esc_attr( $id ); ?>" class="wss-weight-input" type="text" inputmode="decimal" maxlength="13" required
					<?php if ( ! $demo ) : ?>name="wss_weight_kg"<?php endif; ?>
					value="<?php echo esc_attr( $start ); ?>" aria-describedby="<?php echo esc_attr( $id ); ?>-hint">
				<button type="button" data-wss-step="1" aria-label="<?php echo esc_attr( Labels::text( 'Increase weight', $language ) ); ?>">+</button>
			</div>
			<small id="<?php echo esc_attr( $id ); ?>-hint"><?php
				echo esc_html( sprintf(
					Labels::text( 'Allowed weight: %1$s–%2$s kg, step %3$s kg.', $language ),
					Weight::display( $settings['min'] ),
					Weight::display( $settings['max'] ),
					Weight::display( $settings['step'] )
				) );
			?></small>
			<?php if ( $demo ) : ?>
				<label for="<?php echo esc_attr( $id ); ?>-qty">Quantity</label>
				<input id="<?php echo esc_attr( $id ); ?>-qty" type="number" class="wss-weight-count" value="3" min="1" step="1" required>
			<?php endif; ?>
			<output aria-live="polite">
				<span class="wss-weight-message"></span>
				<span class="wss-weight-result" hidden>
					<?php echo esc_html( Labels::text( 'Item total', $language ) ); ?>
					<strong></strong><small></small>
				</span>
			</output>
		</div>
		<?php
	}
}
