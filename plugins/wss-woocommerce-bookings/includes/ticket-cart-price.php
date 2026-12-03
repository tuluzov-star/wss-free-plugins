<?php
/**
 * Normalize the cart product's visible price fields for a selected ticket type.
 *
 * A Child ticket at £35 is a standalone price, not a sale from the product's
 * default Adult price. WooCommerce Blocks reads both price and regular_price
 * from the cart product object and otherwise displays a false "Save £20".
 *
 * This changes only the per-cart product instance; the saved product and its
 * configured ticket types are not modified.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

function wss_wc_bookings_align_ticket_cart_price($product, float $unit_price): void {
    if (!is_object($product) || !method_exists($product, 'set_price')) {
        return;
    }

    $unit_price = max(0.0, $unit_price);
    $product->set_price($unit_price);

    if (method_exists($product, 'set_regular_price')) {
        $product->set_regular_price($unit_price);
    }

    if (method_exists($product, 'set_sale_price')) {
        $product->set_sale_price('');
    }
}
