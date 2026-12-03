# WSS WooCommerce Bookings Free

Бесплатное ядро бронирований для WooCommerce.

## Возможности Free

- Включение бронирования у товара WooCommerce.
- Ручное добавление слотов расписания.
- Простой генератор слотов по выбранным датам.
- Календарь на фронте.
- Кнопки времени и выбор количества билетов.
- Проверка вместимости и запись даты/времени в заказ.

## Обновления

Плагин использует стандартный механизм обновлений WordPress, как и остальные WSS-плагины.

- Проверка Free-обновлений выполняется через `https://website-support.ru/wp-json/wss-updates/v1/check`.
- Новая версия показывается на стандартной странице «Плагины» WordPress и устанавливается кнопкой обновления.
- Клиентский сайт не должен обращаться к приватному GitHub-репозиторию напрямую.
- `website-support.ru` является публичным шлюзом обновлений, а `releases/manifest.json` в приватном репозитории — источником метаданных релиза.
- Релиз считается готовым к выдаче только после появления ZIP, указанного в `zip_path` manifest.

## Pro-расширение

Pro добавляет импорт из WooCommerce Bookings, массовые действия, блокировки дат, календарь броней, списки гостей, экспорт, типы билетов, режим “весь день” и настройки внешнего вида.

## 0.5.12 — English booking dates

- On English-language sites, public slot labels use `Fri, 23 Oct 2026` instead of `23.10.2026, fri`, respecting the WordPress site's timezone.
- Russian-language booking date labels retain the existing `d.m.Y` format and translated weekday abbreviations; no broad localization change.
- No change to cart quantities, ticket prices, slot capacity, order metadata, cancellation or payment flows.
- Add isolated regression tests for English dates, daylight-saving boundaries, malformed date keys and the untouched Russian branch.

## 0.5.11 — Ticket-specific prices in Cart and Checkout Blocks

- A selected Child ticket at £35 is its own ticket price, not a £20 discount from the Adult £55 product price.
- In the cart, align the line's price, regular price and sale state to its selected ticket type to prevent false strikethrough prices and "Save £20" messages in WooCommerce Blocks.
- Apply the same display-price normalization to backward-compatible pre-0.5.9 cart entries without changing order pricing, slot reservation hooks or booking capacity.
- Added a focused PHP regression test for Adult/Child display pricing and negative-price normalization.

## 0.5.10 — Ticket quantities and Checkout Block reservations

- Fixed ticket-type splitting so Adult/Child rows keep their own selected quantities instead of each inheriting the total ticket count.
- Added WooCommerce Checkout Block / Store API reservation support through `woocommerce_store_api_checkout_order_processed`.
- Kept the existing reservation path idempotent, so classic and block checkout cannot reserve the same order twice.
- Cancellation, failed and refunded statuses continue to release only reservations previously recorded by WSS Bookings.

## 0.5.9 — Separate ticket rows

- Adult, child and other configured ticket types are added as separate WooCommerce cart/order rows.
- Each row keeps its own quantity and unit price while sharing the selected booking slot.
- Slot capacity validation now sums all cart rows that point to the same slot.
- Existing pre-0.5.9 cart data remains supported for backward compatibility.

## 0.5.8 — Guided booking flow

- Product form follows the natural Date → Time → Tickets order.
- Booking button stays disabled until a valid slot and, when enabled, ticket quantity are selected.
- Related/catalog booking products open the product page instead of bypassing booking selection with AJAX add-to-cart.
- Single-product CTA uses the configured booking button text.
- Pro ticket products show the minimum configured ticket price with a “From” prefix while calculations remain unchanged.

## 0.5.2 — English localization

English PHP and JavaScript translations are bundled. Russian remains available.
Existing plugin directory and main file are unchanged.
