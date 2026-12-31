# WSS WooCommerce Bookings Free

Бесплатное ядро бронирований для WooCommerce.

## 0.5.13

Сверка мест и защита от повторного резервирования работают через WooCommerce. Для записи резервов требуются InnoDB, GET_LOCK и поддержка @@session.in_transaction. При конфликте с оплатой проверьте транзакцию вручную. Перед возвратом к 0.5.12 снимите фоновые задания деактивацией и сверьте резервы. Замена ZIP не отменяет операции с заказами.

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

## 0.5.13-rc.3

Перед WC_Order::payment_complete проверяется резерв. При конфликте сверить транзакцию с провайдером вручную. Не повторять списание. Для failed сначала повторно открыть оплату через WooCommerce. Прерывание сверки не сбрасывает последний сохранённый пакет. Откат на 0.5.13-rc.2.

## 0.5.13-rc.2

Откройте «WSS Bookings → Расписание → Сверка мест». После первого запуска проверка идёт группами по 1000 слотов через WP-Cron. Следующий полный цикл начнётся через сутки после завершения. Сверка сравнивает счётчики с позициями заказов, возвратами и картой резервирования. Отображаются первые 30 расхождений. Для слотов без привязки к заказам проверьте импорт и ручные записи. Счётчики автоматически не исправляются.

Для неоплаченных заказов checkout и Store API действует настройка WooCommerce «Удерживать запас» в минутах. Пустое поле или ноль отключает проверку просрочки плагином. Работает стандартный фильтр woocommerce_cancel_unpaid_order. Заказы с идентификатором транзакции или подтверждённой оплатой, ручные и on-hold не отменяются этой проверкой. Владельцам платёжных систем с отложенным подтверждением следует согласовать длительность удержания с периодом подтверждения.

Для возврата замените пакет на 0.5.13-rc.1. Перед возвратом деактивируйте RC.2 для снятия её задач. Сохраните копию БД. Проверяйте статусы платежей и резервы после замены.

## 0.5.13-rc.1

- Остатки всех слотов заказа меняются в одной транзакции. Для резерва нужны InnoDB, GET_LOCK и поддержка @@session.in_transaction. При недоступности блокировки оформление останавливается.
- Повторная обработка заказа учитывает уже занятые места. Отмена, ошибка и полный возврат освобождают резерв. Частичный возврат освобождает только возвращённое количество билетов.
- Ранее созданные блокировки действуют также после отключения дополнения Pro. Создание новых блокировок остаётся функцией Pro.
- При ошибке освобождения проверьте примечания заказа и журнал WooCommerce с источником wss-wc-bookings. Сверьте число бронирований со счётчиком перед ручными правками.
- Перед обновлением сохраните БД и предыдущий ZIP. Для отката замените пакет на 0.5.12 без удаления данных. Не открывайте конкурентное бронирование на старой версии.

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
