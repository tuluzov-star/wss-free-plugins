=== WSS Weight Products ===
Contributors: wss
Tags: woocommerce, weight, price per kg, stock
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.2
Requires Plugins: woocommerce
Stable tag: 1.0.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Set a price per kilogram in WooCommerce. Customers choose the weight of each portion and order one or more portions.

== Description ==

A customer buying three 0.35 kg portions at 24 per kg gets 1.05 kg for 25.20 before taxes and discounts. Each portion counts as one item. Two portions of different weights have separate cart lines.

* Configure weight limits for simple products and variable parents. Each variation uses its own price.
* Accept a dot or comma and show an accessible live estimate in the shop currency. The server validates the selection and uses the current product price.
* Keep WooCommerce coupons, tax calculations, shipping weight and per-line order metadata. Cart and Checkout blocks use the Store API. Classic forms use standard WooCommerce hooks.
* Show English or Russian labels. A custom field label stays as the editor entered it.
* Try the example shortcode [wss_weight_calculator] on a page. It uses the same calculator with an English interface and a sample rate of 24. It does not read a product or add items to a cart.

== Installation ==

1. Back up your store. Test the switch on staging, especially existing stock and open orders. Requires WooCommerce 9.0 or later and PHP 8.2 or later.
2. Disable the previous Weight Products edition and Measurement Price Calculator. If either is active, WSS pauses its storefront and order hooks and displays an admin warning.
3. Upload the ZIP under Plugins > Add New > Upload Plugin and activate it.
4. Edit a simple or variable product in the standard WooCommerce product editor. Under Product data > General, enable Price by weight. Enter regular and optional sale prices per kg for the product or its variations.
5. Set the minimum, maximum and increment in kg. Defaults are 0.1, 5 and 0.05. Steps start at the minimum. The field accepts up to six decimal places and six digits before the decimal separator.
6. If WooCommerce manages stock, complete the stock setup below before selling. Save and test the product through checkout.

== Stock and migration ==

Without stock management, only price and shipping weight change. With stock management, set WooCommerce inventory in whole grams. For 2.5 kg enter 2500. Review low-stock thresholds, shared parent stock and any inventory sync. Enable Stock in grams in the parent product settings. All limits and increments must then use at most three decimal places. A managed product stays unavailable for weight purchases until the unit is confirmed. Standard backorder settings still apply.

No stock field is converted automatically. Close or reconcile outstanding reservations, orders and refunds in their original units before changing units. WooCommerce records grams for stock operations on new weight orders. The order quantity remains in pieces. Shipping uses the weight unit set in WooCommerce.

Supported kilogram settings in _wc_price_calculator are read without a bulk migration. Saving through the product editor creates WSS settings. An explicit opt-out overrides old settings. Other store-specific product keys require manual setup or a private adapter on the wss_weight_products_legacy_settings filter. Existing keys and order history are retained. The plugin also reads compatible cart measurements and writes _measurement_data on new weight lines.

== Frequently Asked Questions ==

= How does the plugin work with blocks? =

For weighted products, the Add to Cart with Options block uses the standard WooCommerce product form to submit the selection. The cart and checkout continue using their native block interfaces. Custom clients can POST to /wp-json/wc/store/v1/cart/add-item with normal WooCommerce authentication and a body such as:

{"id":123,"quantity":3,"extensions":{"wss-weight-products":{"kg":"0.35"}}}

Use the real product or variation ID. Change quantities in pieces. To change the weight, remove the line and choose it again. External quick-buy forms must supply the weight. Manually entered admin orders, subscription renewals and price-changing extensions require separate testing.

= How do I verify a sale? =

Use a simple product priced at 24 per kg with stock management off. Try 0.35 kg and quantity 3. Check 25.20 before tax and discounts, 1.05 kg total and 3 items in the order. The input 0.36 should fail on the default step. Then test a second weight and an ordinary product. For inventory testing start with 1200 grams, order three 350 g portions and refund one with restocking. Verify 150 grams after reduction and 500 after restocking.

= How do I roll back? =

Pause new weight purchases, settle outstanding orders and record the current inventory. Disable the plugin and restore the previous plugin and inventory units from your verified backup. Review active sessions and caches before reopening. Product settings and order metadata remain when the plugin is removed. Do not leave per-kg prices exposed as ordinary per-item prices.

== Настройка на русском ==

1. Сделайте резервную копию. На тестовой копии отключите прежний модуль продажи по весу и Measurement Price Calculator. Загрузите ZIP через «Плагины» и активируйте.
2. В редакторе товара откройте «Данные товара» → «Основные». Включите «Цена по весу». Укажите цену за килограмм, минимум 0,1 кг, максимум 5 кг и шаг 0,05 кг. У вариативного товара ограничения общие, цена задаётся в каждой вариации.
3. Если ведёте складской учёт, сначала завершите операции со старыми единицами измерения. Пересчитайте остатки и пороговые значения в целые граммы, например 2500 для 2,5 кг. Подтвердите «Остатки в граммах». Автоматического пересчёта нет. Без подтверждения покупка при включённом учёте запасов блокируется.
4. Проверьте стоимость и доставку. При цене 24 за кг три порции по 0,35 кг дают 1,05 кг и сумму 25,20 до налогов и скидок. Для отката приостановите продажи, завершите открытые заказы, отключите модуль и восстановите прежние единицы учёта. Данные заказов сохраняются.

== Changelog ==

= 1.0.1 =
* Reject fractional pack counts on cart updates. Preserve exact small weights when reordering legacy items.

= 1.0.0 =
* Initial release with per-kilogram pricing, English and Russian product forms, Store API cart support, HPOS order metadata and optional gram-based inventory.
