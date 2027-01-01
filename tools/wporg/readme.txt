=== WSS Weight Products ===
Tags: woocommerce, weight, price per kg, inventory
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell WooCommerce products by weight. Customers choose kilograms per portion and the number of portions, with a live price estimate.

== Description ==

Three portions of 0.35 kg at 24 per kg weigh 1.05 kg and cost 25.20 before taxes and discounts. The cart and order show three pieces. A second weight for the same product creates a separate line.

* Set a minimum, maximum and increment in kilograms for each simple product or variable parent.
* Use the regular or sale price of the selected variation. Customers can enter a dot or comma.
* Validate weight on the server and recalculate the line from the catalog price. WooCommerce handles tax and coupons.
* Supply the selected weight for shipping in the store's configured unit.
* Use classic cart and checkout pages or Cart and Checkout blocks. Orders use WooCommerce CRUD and support High-Performance Order Storage (HPOS).
* Display English or Russian labels. A custom product label keeps the text you enter.

WooCommerce 9.0 or later is required. The plugin works locally without an API key or an external service.

== Installation ==

1. Back up your store. Test on a staging copy and review any existing orders, stock units and product integrations.
2. Install and activate WooCommerce, then WSS Weight Products. Disable any earlier Weight Products edition and Measurement Price Calculator. The plugin pauses its shopping and order hooks while these calculators are active.
3. In the standard product editor, open Product data > General and enable Price by weight. Enter prices per kilogram for the product or its variations.
4. Choose weight limits and a step. Defaults are 0.1 to 5 kg in steps of 0.05 kg. The first step starts at the minimum. The field accepts up to six decimal places when stock management is off.
5. If you manage stock, complete the setup below before selling. Save the product and test a purchase, including shipping and a partial refund.

== Stock and migration ==

For WooCommerce stock management, enter inventory in whole grams. For example, 2.5 kg is 2500 grams. Review thresholds, shared stock and stock synchronisation. Set all weight limits and steps to at most three decimal places. Then confirm Stock in grams in the parent product settings.

The plugin does not convert stock automatically. Managed products remain unavailable for weight purchases until you confirm the unit. When stock management is off, there is no inventory setup.

Before changing inventory units, reconcile open orders, refunds and reservations in their original units. The plugin reads compatible kilogram settings from _wc_price_calculator. Saving through the product editor stores the new settings and keeps the original metadata. Disabling price by weight for a product overrides legacy settings.

== Frequently Asked Questions ==

= How can I test the calculator without a product? =

Add [wss_weight_calculator] to a page. The example uses English, a sample rate of 24 and the store currency. It does not add products to the cart.

= How do customers select weight in a block theme? =

For a weighted product the Add to Cart with Options block uses the standard WooCommerce product form. The cart and checkout blocks continue to use the Store API. To change the chosen weight, remove the line and choose it again. The quantity field changes the number of portions.

= Can I use a custom storefront? =

Submit the product or variation ID and the number of portions to the WooCommerce Store API cart/add-item route with its usual authentication. Include the weight in kilograms under extensions, for example:

    {"id":123,"quantity":3,"extensions":{"wss-weight-products":{"kg":"0.35"}}}

Use the real product ID and test custom quick-buy forms, price extensions and any manually created orders separately.

= What is stored? =

The plugin stores product settings, cart selections and order item metadata for the chosen weight, price, total weight and applicable stock units. These records remain after deactivation or removal to preserve order history.

= How do I switch back? =

Pause sales of weighted products, reconcile outstanding orders and record the current inventory. Disable the plugin, restore the previous inventory units and pricing, and review sessions and caches before reopening. Check that prices per kilogram cannot be charged as prices per piece.

== Changelog ==

= 1.0.1 =
* Reject fractional pack counts and preserve small legacy weights on reorder.

= 1.0.0 =
* Initial release with per-kilogram pricing, weight selection, server-side validation, shipping weight and optional inventory in grams.
