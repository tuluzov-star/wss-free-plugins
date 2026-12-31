# WSS Weight Products

Sell portions by weight in WooCommerce. Set a price per kilogram and let the customer choose kilograms per portion and the number of portions. With a rate of 24 per kg, three portions of 0.35 kg weigh 1.05 kg and cost 25.20 before taxes and discounts.

[Interactive example](https://demo.tuluzov.com/weight-products/) · [Product page](https://website-support.ru/plugins/wss-weight-products/) · [Full setup, Store API and rollback instructions](readme.txt)

## Quick start

1. On a staging copy, install WooCommerce and the WSS Weight Products ZIP. Disable any earlier Weight Products edition and Measurement Price Calculator. If a conflicting calculator is active, WSS pauses its storefront and order hooks.
2. In the standard product editor, open **Product data → General → Price by weight**. Set regular and sale prices per kg. A variable product supplies common weight limits and each variation supplies its own rate.
3. Try a minimum of 0.1 kg, a maximum of 5 kg and a step of 0.05 kg. The storefront accepts either a comma or a dot. Test checkout with two different weights and an ordinary product.
4. For a standalone example, add the shortcode <code>[wss_weight_calculator]</code> to a page. It uses the store currency, an English interface and a sample rate. The example does not need a product or access the cart.

**Managed inventory uses whole grams.** Before switching units, reconcile open orders and reservations. Enter 2500 for 2.5 kg, review thresholds and inventory synchronisation, then confirm **Stock in grams**. The plugin does not convert stock automatically. Managed products remain unavailable until you confirm the unit. When WooCommerce stock management is disabled, no stock setup is needed.

## Compatibility and updates

Requires WordPress 6.5+, WooCommerce 9.0+ and PHP 8.2+. Supports English and Russian, simple and variable products, standard product forms, Cart and Checkout blocks, and HPOS. The Add to Cart with Options block uses the classic purchase form for weight products. External quick-buy forms must submit the weight. Test price-changing extensions separately.

WordPress update checks read the [public WSS release manifest](https://raw.githubusercontent.com/tuluzov-star/wss-free-plugins/main/manifest.json) and download eligible ZIP updates from the same GitHub repository. The updater does not require a license key. GitHub receives the normal HTTP request information. See [GitHub's privacy statement](https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement).

## Установка и проверка

[Инструкция на русском и порядок отката](readme.txt) · [Пример расчёта](https://demo.tuluzov.com/weight-products/)

Включите «Цена по весу» в основных настройках товара. Укажите цену за килограмм и допустимый диапазон веса порции. Проверьте стоимость трёх порций по 0,35 кг, доставку и количество в заказе. При складском учёте сначала переведите остатки в целые граммы и подтвердите единицы учёта. Старые остатки автоматически не пересчитываются.

License: GPL-2.0-or-later.
