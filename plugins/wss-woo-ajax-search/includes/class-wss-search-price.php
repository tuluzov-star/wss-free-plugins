<?php
/** Price compatibility for variable products in search results; no price mutations. */
defined('ABSPATH') || exit;

final class WSS_Search_Price {
    /** Get the visible min/max variation prices using WooCommerce tax-aware API. */
    public static function range($product): ?array {
        if (!($product instanceof WC_Product) || !$product->is_type('variable')) return null;
        $data = $product->get_variation_prices(true);
        if (!isset($data['price']) || !is_array($data['price'])) return null;
        $values = array();
        foreach ($data['price'] as $price) {
            if (is_numeric($price) && (float)$price >= 0) $values[] = (float)$price;
        }
        if (!$values) return null;
        return array(min($values), max($values));
    }

    /** Null means no price exists, as opposed to a legitimately free product. */
    public static function value($product): ?float {
        if (!($product instanceof WC_Product)) return null;
        $raw = $product->get_price();
        if ($raw !== '' && $raw !== null && is_numeric($raw)) return (float)$raw;
        $range = self::range($product);
        return $range ? $range[0] : null;
    }

    /** Show a range only when the regular WooCommerce HTML is unavailable. */
    public static function fallback_html($product): string {
        if (!($product instanceof WC_Product) || !function_exists('wc_price')) return '';
        $range = self::range($product);
        if (!$range) return '';
        [$min, $max] = $range;
        if ($min === $max) return wc_price($min);
        return wc_format_price_range($min,$max);
    }

    public static function price_html($html, $product): string {
        return $html === '' ? self::fallback_html($product) : (string)$html;
    }
}
