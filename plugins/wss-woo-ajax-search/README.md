# WSS Woo AJAX Search Free 1.1.1

Живой поиск товаров WooCommerce и публичных материалов WordPress. Для поиска не нужны отдельный сервер, платный модуль или специальная тема. Интерфейс работает на русском и английском языках.

## Быстрый запуск

1. Сделайте резервную копию базы и файлов. Загрузите ZIP через «Плагины → Добавить плагин» и активируйте WSS Woo AJAX Search. При переходе с внутренней версии 1.1.0 загрузите ZIP вручную с заменой текущего плагина.
2. Откройте **WSS AJAX Search**. Проверьте источники, категории, поля, отображение цен и наличие. По умолчанию новая установка ищет по названию, краткому и полному описанию и артикулу товаров в наличии. Без WooCommerce выберите записи или страницы.
3. Поместите в блок «Шорткод» строку `[wss_woo_ajax_search]`. Работает и сокращённая запись `[wss_search]`.
4. Проверьте название и точный артикул товара в приватном окне. Подсказки появляются с двух символов, после паузы 250 мс. По умолчанию показывается до восьми вариантов. Кнопка поиска и Enter открывают полную выдачу. Без JavaScript форма отправляет GET-запрос.
5. Если прежняя установка использует адаптер конкретной темы, до замены подключите его отдельную версию на тестовой копии. В универсальный ZIP клиентские интеграции не входят.

Минимум для плагина — WordPress 6.2 и PHP 8.0. Для товарного поиска нужен WooCommerce 9.0 или новее. Используйте поддерживаемые вашим выпуском WooCommerce версии WordPress и PHP. Обращений к заказам нет. Объявлена совместимость с HPOS.

## Настройка

- В «Умном поиске» задайте свои синонимы, веса совпадений, коррекцию раскладки, транслитерацию и нормализацию русских окончаний. Словарь опечаток строится по запросу небольшими пакетами через WP-Cron. До построения словаря поиск похожих слов ограничен последними 450 заголовками.
- Для второго виджета добавьте профиль в «Экземплярах». Пример для профиля с идентификатором `catalog` — `[wss_woo_ajax_search id="catalog" placeholder="Поиск по каталогу" label="Поиск" mobile_fullscreen="0"]`. Неизвестный профиль использует настройки основного. Атрибут `min_length` управляет виджетом. Сервер проверяет собственное ограничение.
- «Карточки и выдача» поддерживают стандартный шаблон WooCommerce и карточки WSS. В «Макетах и стилях» можно настроить отдельный макет профиля, сетку, баннер и оформление. Для баннера подходит HTTPS-изображение с этого сайта.
- Результаты сортируются внутри ограниченной выборки. По умолчанию это 240 кандидатов, допустимый диапазон от 50 до 350. Число найденных результатов, цены и пагинация относятся к этой выборке. При переполнении для выбранной категории запрашивается отдельная выборка того же размера. Точное совпадение SKU и заголовка проверяется до общего текстового поиска. Для большого каталога проверьте реальные запросы и время ответа на копии сайта.
- Экспорт и импорт настроек в JSON находятся в «Умном поиске». Импорт заменяет настройки. Аналитика и файлы миниатюр в экспорт не входят.
- Прежний шорткод `[wpdreams_ajaxsearchpro]` доступен для совместимости, только если при регистрации его не занял другой плагин.

## Доступ и данные

Настройки, импорт, экспорт, запуск словаря и очистка доступны администраторам с правом `manage_options`. Публичные маршруты REST используют пространство `wss-woo-search/v1`. Поиск и страница результатов читают опубликованные материалы доступных для поиска типов без пароля. У товаров учитываются видимость WooCommerce и настройки наличия. При обновлении существующие явно заданные параметры сохраняются. Проверьте «Только товары в наличии», если отсутствующие товары нужно исключать всегда.

Поиск по произвольным полям позволяет определить наличие совпадения. Задавайте только заведомо публичные поля. Защищённые ключи по умолчанию исключены. Для ранее настроенного публичного поля с подчёркиванием разработчик может явно разрешить конкретный ключ фильтром `wss_search_public_meta_key`. Для SKU предусмотрена отдельная настройка.

Аналитика по умолчанию выключена. При включении плагин хранит тексты запросов и счётчики за день по профилям, по умолчанию до 90 дней с очисткой через WP-Cron. Он отбрасывает строки с @, очевидными веб-адресами и длинными наборами цифр. Пользователи могут вводить другие персональные данные. Определите срок хранения и политику конфиденциальности до включения. Поисковые строки также могут попадать в журналы сервера и историю браузера.

Для тестовых копий есть отдельный кеш миниатюр, выключенный по умолчанию. При включении с разрешённого администратором HTTPS-источника могут загружаться изображения, отсутствующие локально. Оставьте эту функцию выключенной на рабочем сайте. Обновления Free распространяет [website-support.ru](https://website-support.ru/plugins/wss-woo-ajax-search/).

## Проверка и откат

Проверьте подсказки, артикул, выдачу по Enter, категории, цену и вторую страницу. Проверьте скрытый товар, товар с паролем и запись в черновиках из гостевой сессии. При конфликте отключите плагин, восстановите предыдущую папку `wss-woo-ajax-search` и при необходимости импортируйте сохранённую конфигурацию. Перед возвратом к встроенному адаптеру старой версии отключите отдельный адаптер. Деактивация не удаляет настройки и таблицы. Для полного восстановления используйте резервную копию с учётом новых заказов.

---

## English

WSS Woo AJAX Search Free provides live suggestions, ranked results, category and price filters, per-widget profiles, spelling suggestions and optional analytics. It requires WordPress 6.2+ and PHP 8.0+. Product search requires WooCommerce 9.0+ and its platform requirements. HPOS is supported. For a WordPress-only site choose posts or pages in **WSS AJAX Search**.

Back up the site, upload and activate the ZIP, then insert `[wss_woo_ajax_search]` or `[wss_search]` in a Shortcode block. Upgrade from the internal 1.1.0 build manually. Install the separate adapter on staging first if a legacy theme previously relied on built-in integration. Fresh installs search in-stock products by title, excerpt, content and SKU. Existing settings take precedence. Check the preview and full results as a guest. Hidden, password-protected and unpublished items should stay excluded.

Use **Smart search** for synonyms, ranking, spelling, JSON backup and analytics. **Profiles** supports separate widgets such as `[wss_woo_ajax_search id="catalog" placeholder="Search products"]`. **Cards and results** and **Layouts and styles** control product templates, filters and layout. The default candidate window is 240, configurable from 50 to 350. Counts, sorting and pagination cover the returned window. A selected category can use a second bounded query. Refine broad searches for more precise results.

Analytics and remote staging thumbnails are off by default. Enabling analytics saves query text and daily counts, with a default 90-day retention period. Basic filtering cannot reliably remove all personal information. Review your privacy policy and only search truly public custom fields. On staging, remote thumbnail generation may contact an HTTPS media host configured by an administrator.

To roll back, deactivate the plugin, replace its folder with the previous version and restore settings from your export or backup. Deactivate the companion adapter before reverting to a version with built-in theme integrations. Deactivation retains data.
