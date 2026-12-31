<?php
if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-wss-wcb-yc-bulk.php';
require_once __DIR__ . '/class-wss-wcb-yc-items.php';

class WSS_WCB_YC_Plugin
{
    use WSS_YC_Bulk, WSS_YC_Items;
    private const RUN = 'wss_yc_batch_v2';
    private const TICK = 'wss_yc_watch_v2';
    private const OPTION = 'wss_wcb_yc_options';
    private const LAST_NOTICE = 'wss_wcb_yc_last_notice';

    private static ?self $instance = null;

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function is_pro_available(): bool
    {
        return (bool) apply_filters('wss_wcb_yc_is_pro', false);
    }

    private function __construct()
    {
        $this->batch_hooks();
        add_action('admin_menu', [$this, 'admin_menu'], 70);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_notices', [$this, 'admin_notices']);
        add_action('admin_post_wss_wcb_yc_test_connection', [$this, 'handle_test_connection']);
        add_action('admin_post_wss_wcb_yc_sync_future', [$this, 'handle_manual_sync_future']);
        add_action('admin_post_wss_wcb_yc_clear_links', [$this, 'handle_clear_links']);

        add_action('woocommerce_new_booking', [$this, 'queue_booking_sync'], 30, 1);
        add_action('save_post_wc_booking', [$this, 'queue_booking_sync_from_save'], 30, 3);
        add_action('transition_post_status', [$this, 'queue_booking_sync_from_status_change'], 30, 3);
        add_action('woocommerce_order_status_changed', [$this, 'queue_order_bookings_sync'], 30, 4);

        add_action('updated_option', [$this, 'maybe_auto_sync_after_options_save'], 10, 3);
        add_action('wss_wcb_yc_sync_booking', [$this, 'sync_booking'], 10, 1);
        add_action('wss_wcb_yc_sync_future_batch', [$this, 'sync_future_batch'], 10, 1);
    }

    private const OPTIONAL = [
        'customer_name' => 'Имя', 'customer_phone' => 'Телефон', 'customer_email' => 'Электронная почта',
        'admin_order_url' => 'Ссылка на заказ', 'admin_booking_url' => 'Ссылка на бронирование',
    ];

    public static function defaults(): array
    {
        return [
            'enabled'         => '0',
            'email'           => '',
            'app_password'    => '',
            'caldav_url'      => '',
            'timezone'        => wp_timezone_string() ?: 'Europe/Moscow',
            'active_statuses' => ['processing', 'completed'],
            'auto_sync_after_save' => '1',
            'batch_size'      => 50,
            'title_template'  => __( 'Экскурсия: {product_name} — {persons} {persons_label} — заказ #{order_id}', 'wss-wcb-yandex-calendar' ),
            'description_template' => __( "Бронирование #{booking_id}\n{product_name}\n{start_datetime} — {end_datetime}\n{persons} {persons_label}", 'wss-wcb-yandex-calendar' ),
            'shared_fields' => [],
        ];
    }

    public static function options(): array
    {
        $saved = get_option(self::OPTION, []);
        if (!is_array($saved)) {
            $saved = [];
        }
        $options = wp_parse_args($saved, self::defaults());
        $options['active_statuses'] = is_array($options['active_statuses']) ? $options['active_statuses'] : ['processing', 'completed'];
        $options['batch_size'] = max(5, min(200, (int) $options['batch_size']));

        if (!self::is_pro_available()) {
            $defaults = self::defaults();
            $options['active_statuses'] = ['processing', 'completed'];
            $options['auto_sync_after_save'] = '0';
            $options['shared_fields'] = [];
            $options['batch_size'] = $defaults['batch_size'];
            $options['title_template'] = $defaults['title_template'];
            $options['description_template'] = $defaults['description_template'];
        }

        return WSS_Plugin_I18n_202609::defaults($options, 'wss-wcb-yandex-calendar');
    }

    public function admin_menu(): void
    {
        $parent = class_exists('WooCommerce') ? 'woocommerce' : 'options-general.php';
        add_submenu_page(
            $parent,
            'Yandex Calendar',
            'Yandex Calendar',
            'manage_woocommerce',
            'wss-wcb-yandex-calendar',
            [$this, 'render_settings_page']
        );
    }

    public function register_settings(): void
    {
        register_setting('wss_wcb_yc_settings', self::OPTION, [
            'type'              => 'array',
            'sanitize_callback' => [$this, 'sanitize_options'],
            'default'           => self::defaults(),
        ]);
    }

    public function sanitize_options($input): array
    {
        $saved = get_option(self::OPTION, []);
        $old = is_array($saved) ? wp_parse_args($saved, self::defaults()) : self::defaults();
        $input = is_array($input) ? $input : [];

        foreach ($input as $field => $value) {
            if (!in_array($field, ['active_statuses', 'shared_fields'], true) && !is_scalar($value)) {
                add_settings_error(self::OPTION, 'yc_type', __('Проверьте значения полей.', 'wss-wcb-yandex-calendar'));
                return $old;
            }
        }
        $url = trim((string) ($input['caldav_url'] ?? ''));
        if ($url !== '' && !WSS_WCB_YC_CalDAV_Client::valid_url($url)) {
            add_settings_error(self::OPTION, 'yc_url', __('Укажите HTTPS-адрес календаря Яндекса.', 'wss-wcb-yandex-calendar'));
            return $old;
        }
        $zone = trim((string) ($input['timezone'] ?? wp_timezone_string()));
        if (!WSS_WCB_YC_ICS_Builder::is_fixed_offset($zone)
            && !in_array($zone, timezone_identifiers_list(DateTimeZone::ALL_WITH_BC), true)) {
            add_settings_error(self::OPTION, 'yc_tz', __('Укажите часовой пояс, например Europe/Moscow.', 'wss-wcb-yandex-calendar'));
            return $old;
        }
        $password = isset($input['app_password']) ? (string) $input['app_password'] : '';
        if ($password === '') {
            $password = $old['app_password'];
        }

        $defaults = self::defaults();
        $is_pro = self::is_pro_available();
        $statuses = ['processing', 'completed'];

        if ($is_pro && !empty($input['active_statuses']) && is_array($input['active_statuses'])) {
            $statuses = [];
            $available_statuses = array_keys($this->available_order_statuses());
            foreach ($input['active_statuses'] as $status) {
                if (!is_string($status)) { continue; }
                $status = $this->normalize_order_status_key($status);
                if (in_array($status, $available_statuses, true)) {
                    $statuses[] = $status;
                }
            }
            if (!$statuses) {
                $statuses = ['processing', 'completed'];
            }
        }

        $clean = [
            'enabled'         => !empty($input['enabled']) ? '1' : '0',
            'email'           => sanitize_email($input['email'] ?? ''),
            'app_password'    => $password,
            'caldav_url'      => esc_url_raw(trim((string) ($input['caldav_url'] ?? ''))),
            'timezone'        => sanitize_text_field($input['timezone'] ?? (wp_timezone_string() ?: 'Europe/Moscow')),
            'active_statuses' => array_values(array_unique($statuses)),
            'auto_sync_after_save' => ($is_pro && !empty($input['auto_sync_after_save'])) ? '1' : '0',
            'batch_size'      => $is_pro ? max(5, min(200, (int) ($input['batch_size'] ?? 50))) : $defaults['batch_size'],
            'title_template'  => $is_pro ? sanitize_text_field($input['title_template'] ?? $defaults['title_template']) : $defaults['title_template'],
            'description_template' => $is_pro ? wp_kses_post($input['description_template'] ?? $defaults['description_template']) : $defaults['description_template'],
        ];

        $clean['timezone'] = $zone;
        $clean['shared_fields'] = array_values(array_intersect(array_keys(self::OPTIONAL),
            array_filter((array) ($input['shared_fields'] ?? []), 'is_string')));
        if (!$is_pro) {
            foreach (['active_statuses', 'auto_sync_after_save', 'batch_size', 'title_template', 'description_template', 'shared_fields'] as $name) {
                $clean[$name] = $old[$name];
            }
        }
        return $clean;
    }


    public function maybe_auto_sync_after_options_save(string $option, $old_value, $value): void
    {
        if ($option !== self::OPTION || !is_array($value)) {
            return;
        }

        $options = self::options();
        if (!$this->is_pro() || $options['enabled'] !== '1' || $options['auto_sync_after_save'] !== '1' || !$this->has_required_settings($options)) {
            return;
        }

        if (!$this->is_pro()) {
            $this->redirect_notice('warning', __( 'Первичная синхронизация будущих бронирований доступна в Pro-версии.', 'wss-wcb-yandex-calendar' ));
        }

        $result = $this->schedule_future_sync();
        if (is_wp_error($result)) {
            set_transient(self::LAST_NOTICE, ['type' => 'error', 'message' => $result->get_error_message()], 60);
            return;
        }

        set_transient(self::LAST_NOTICE, ['type' => 'success', 'message' => sprintf(__( __('Настройки сохранены. Отобрано для синхронизации %d. Проверьте состояние выборки в диагностике.', 'wss-wcb-yandex-calendar'), 'wss-wcb-yandex-calendar' ), (int) $result)], 60);
    }

    public function render_settings_page(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(__( 'Недостаточно прав.', 'wss-wcb-yandex-calendar' ));
        }

        $options = self::options();
        $is_pro = $this->is_pro();
        $statuses = $this->available_order_statuses();
        ?>
        <div class="wrap wss-wcb-yc-page">
            <h1>WSS Yandex Calendar for WooCommerce Bookings</h1>

            <?php $this->render_inline_notice(); $this->diagnostics(); ?>
            <?php $attention = get_option('wss_yc_attention', []); if (!empty($attention['message'])) : ?>
                <div class="notice notice-error inline"><p><?php echo esc_html($attention['message']); ?></p></div>
            <?php endif; ?>

            <?php if (!$is_pro) : ?>
                <div class="notice notice-info inline"><p><strong><?php echo esc_html__( 'Free-версия.', 'wss-wcb-yandex-calendar' ); ?></strong> <?php echo esc_html__( 'В бесплатной версии доступны один Яндекс.Календарь, проверка подключения и отправка новых активных бронирований со статусами заказа «Обработка» и «Выполнен». Первичная синхронизация будущих броней, шаблоны, настраиваемые статусы, пометка отменённых событий и очистка связей доступны в Pro.', 'wss-wcb-yandex-calendar' ); ?></p></div>
            <?php else : ?>
                <div class="notice notice-success inline"><p><strong><?php echo esc_html__( 'Pro-версия активна.', 'wss-wcb-yandex-calendar' ); ?></strong> <?php echo esc_html__( 'Доступны первичная синхронизация, шаблоны, настройка статусов и обработка отмен.', 'wss-wcb-yandex-calendar' ); ?></p></div>
            <?php endif; ?>

            <?php if (!class_exists('WC_Booking') && !class_exists('WSS_WooCommerce_Bookings')) : ?>
                <div class="notice notice-warning"><p><?php echo esc_html__( 'Настройки можно сохранить. Для синхронизации активируйте WooCommerce Bookings или WSS WooCommerce Bookings.', 'wss-wcb-yandex-calendar' ); ?></p></div>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php settings_fields('wss_wcb_yc_settings'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><?php echo esc_html__( 'Синхронизация', 'wss-wcb-yandex-calendar' ); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr(self::OPTION); ?>[enabled]" value="1" <?php checked($options['enabled'], '1'); ?>>
                                <?php echo esc_html__( 'Включить отправку будущих бронирований в Яндекс.Календарь', 'wss-wcb-yandex-calendar' ); ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="wss-wcb-yc-email"><?php echo esc_html__( 'Email Яндекса', 'wss-wcb-yandex-calendar' ); ?></label></th>
                        <td><input id="wss-wcb-yc-email" class="regular-text" type="email" name="<?php echo esc_attr(self::OPTION); ?>[email]" value="<?php echo esc_attr($options['email']); ?>" autocomplete="off"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="wss-wcb-yc-password"><?php echo esc_html__( 'Пароль приложения', 'wss-wcb-yandex-calendar' ); ?></label></th>
                        <td>
                            <input id="wss-wcb-yc-password" class="regular-text" type="password" name="<?php echo esc_attr(self::OPTION); ?>[app_password]" value="" autocomplete="new-password" placeholder="<?php echo esc_attr(__('Оставьте пустым, чтобы не менять', 'wss-wcb-yandex-calendar')); ?>">
                            <?php if (!empty($options['app_password'])) : ?>
                                <p class="description"><?php echo esc_html__( 'Пароль приложения уже сохранён. Для замены введите новый.', 'wss-wcb-yandex-calendar' ); ?></p>
                            <?php else : ?>
                                <p class="description"><?php echo esc_html__( 'Пароль приложения ещё не сохранён. Вставьте пароль и нажмите «Сохранить настройки» перед проверкой подключения.', 'wss-wcb-yandex-calendar' ); ?></p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="wss-wcb-yc-caldav"><?php echo esc_html__( 'CalDAV URL календаря', 'wss-wcb-yandex-calendar' ); ?></label></th>
                        <td>
                            <input id="wss-wcb-yc-caldav" class="large-text" type="url" name="<?php echo esc_attr(self::OPTION); ?>[caldav_url]" value="<?php echo esc_attr($options['caldav_url']); ?>" placeholder="https://caldav.yandex.ru/calendars/.../">
                            <p class="description"><?php echo esc_html__( 'Вставьте URL конкретного календаря. События будут записываться в этот один календарь.', 'wss-wcb-yandex-calendar' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="wss-wcb-yc-timezone"><?php echo esc_html__( 'Часовой пояс', 'wss-wcb-yandex-calendar' ); ?></label></th>
                        <td><input id="wss-wcb-yc-timezone" class="regular-text" type="text" name="<?php echo esc_attr(self::OPTION); ?>[timezone]" value="<?php echo esc_attr($options['timezone']); ?>" placeholder="Europe/Moscow"></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__( 'Статусы заказов', 'wss-wcb-yandex-calendar' ); ?></th>
                        <td>
                            <?php if ($is_pro) : ?>
                                <?php foreach ($statuses as $key => $label) : ?>
                                    <label style="display:block;margin:0 0 6px;">
                                        <input type="checkbox" name="<?php echo esc_attr(self::OPTION); ?>[active_statuses][]" value="<?php echo esc_attr($key); ?>" <?php checked(in_array($key, $options['active_statuses'], true)); ?>>
                                        <?php echo esc_html($label); ?>
                                    </label>
                                <?php endforeach; ?>
                                <p class="description"><?php echo esc_html__( 'Если заказ выходит из этих статусов или бронь отменена, ранее созданное событие будет оставлено с пометкой [ОТМЕНЕНО].', 'wss-wcb-yandex-calendar' ); ?></p>
                            <?php else : ?>
                                <p><strong><?php echo esc_html__( 'Обработка', 'wss-wcb-yandex-calendar' ); ?></strong> <?php echo esc_html__( 'и', 'wss-wcb-yandex-calendar' ); ?> <strong><?php echo esc_html__( 'Выполнен', 'wss-wcb-yandex-calendar' ); ?></strong>.</p>
                                <p class="description"><?php echo esc_html__( 'Изменение списка статусов и корректная пометка отменённых событий доступны в Pro.', 'wss-wcb-yandex-calendar' ); ?></p>
                            <?php endif; ?>
                        </td>
                    </tr>

                    <?php if ($is_pro) : ?>
                        <tr>
                            <th scope="row"><?php echo esc_html(__('Дополнительные данные', 'wss-wcb-yandex-calendar')); ?></th>
                            <td>
                                <p><?php echo esc_html(__('Поля отправляются только при наличии метки в шаблоне и вашего разрешения. Проверьте доступ к календарю и ранее переданные события.', 'wss-wcb-yandex-calendar')); ?></p>
                                <?php foreach (self::OPTIONAL as $field => $label) : ?>
                                    <label><input type="checkbox" name="<?php echo esc_attr(self::OPTION); ?>[shared_fields][]" value="<?php echo esc_attr($field); ?>" <?php checked(in_array($field, (array) $options['shared_fields'], true)); ?>>
                                    <?php echo esc_html(__($label, 'wss-wcb-yandex-calendar') . ' {' . $field . '}'); ?></label><br>
                                <?php endforeach; ?>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php echo esc_html__( 'Первичная синхронизация', 'wss-wcb-yandex-calendar' ); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="<?php echo esc_attr(self::OPTION); ?>[auto_sync_after_save]" value="1" <?php checked($options['auto_sync_after_save'], '1'); ?>>
                                    <?php echo esc_html__( 'После сохранения настроек поставить в очередь будущие бронирования за сегодня и дальше', 'wss-wcb-yandex-calendar' ); ?>
                                </label>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wss-wcb-yc-batch"><?php echo esc_html__( 'Размер пакета', 'wss-wcb-yandex-calendar' ); ?></label></th>
                            <td><input id="wss-wcb-yc-batch" class="small-text" type="number" min="5" max="200" name="<?php echo esc_attr(self::OPTION); ?>[batch_size]" value="<?php echo esc_attr((string) $options['batch_size']); ?>"> <?php echo esc_html__( 'бронирований', 'wss-wcb-yandex-calendar' ); ?></td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wss-wcb-yc-title"><?php echo esc_html__( 'Шаблон заголовка', 'wss-wcb-yandex-calendar' ); ?></label></th>
                            <td>
                                <input id="wss-wcb-yc-title" class="large-text" type="text" name="<?php echo esc_attr(self::OPTION); ?>[title_template]" value="<?php echo esc_attr($options['title_template']); ?>">
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wss-wcb-yc-desc"><?php echo esc_html__( 'Шаблон описания', 'wss-wcb-yandex-calendar' ); ?></label></th>
                            <td>
                                <textarea id="wss-wcb-yc-desc" class="large-text code" rows="12" name="<?php echo esc_attr(self::OPTION); ?>[description_template]"><?php echo esc_textarea($options['description_template']); ?></textarea>
                                <p class="description"><?php echo esc_html__( 'Доступные переменные: {booking_id}, {order_id}, {product_name}, {persons}, {persons_label}, {customer_name}, {customer_phone}, {customer_email}, {order_status}, {booking_status}, {start_datetime}, {end_datetime}, {admin_order_url}, {admin_booking_url}.', 'wss-wcb-yandex-calendar' ); ?></p>
                            </td>
                        </tr>
                    <?php else : ?>
                        <tr>
                            <th scope="row"><?php echo esc_html__( 'Pro-функции', 'wss-wcb-yandex-calendar' ); ?></th>
                            <td>
                                <p><?php echo esc_html__( 'В Pro доступны первичная синхронизация будущих броней, размер пакета, шаблоны заголовка/описания, выбор статусов заказов, обработка отмен и очистка связей.', 'wss-wcb-yandex-calendar' ); ?></p>
                            </td>
                        </tr>
                    <?php endif; ?>

                    <?php do_action('wss_wcb_yc_after_settings_fields', $options, $is_pro); ?>
                </table>

                <?php submit_button(__( 'Сохранить настройки', 'wss-wcb-yandex-calendar' )); ?>
            </form>

            <hr>

            <h2><?php echo esc_html__( 'Действия', 'wss-wcb-yandex-calendar' ); ?></h2>
            <p><?php echo esc_html__( 'Используйте кнопки после сохранения email, пароля приложения и CalDAV URL.', 'wss-wcb-yandex-calendar' ); ?></p>

            <div class="wss-wcb-yc-actions" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:0;">
                    <input type="hidden" name="action" value="wss_wcb_yc_test_connection">
                    <?php wp_nonce_field('wss_wcb_yc_test_connection'); ?>
                    <?php submit_button(__( 'Проверить подключение', 'wss-wcb-yandex-calendar' ), 'secondary', 'submit', false); ?>
                </form>

                <?php if ($is_pro) : ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:0;">
                        <input type="hidden" name="action" value="wss_wcb_yc_sync_future">
                        <?php wp_nonce_field('wss_wcb_yc_sync_future'); ?>
                        <?php submit_button(__( 'Синхронизировать будущие бронирования', 'wss-wcb-yandex-calendar' ), 'primary', 'submit', false); ?>
                    </form>

                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:0;" onsubmit="return confirm(<?php echo esc_attr(wp_json_encode(__('Удалить только связь booking → Yandex UID? События в Яндекс.Календаре не будут удалены.', 'wss-wcb-yandex-calendar'))); ?>);">
                        <input type="hidden" name="action" value="wss_wcb_yc_clear_links">
                        <?php wp_nonce_field('wss_wcb_yc_clear_links'); ?>
                        <label><input type="checkbox" name="wss_items_only" value="1">WSS WooCommerce Bookings (item-ID)</label>
                        <?php submit_button(__( 'Очистить связь у броней', 'wss-wcb-yandex-calendar' ), 'secondary', 'submit', false); ?>
                    </form>
                <?php else : ?>
                    <button type="button" class="button button-primary" disabled><?php echo esc_html__( 'Синхронизировать будущие бронирования — Pro', 'wss-wcb-yandex-calendar' ); ?></button>
                    <button type="button" class="button" disabled><?php echo esc_html__( 'Очистить связь у броней — Pro', 'wss-wcb-yandex-calendar' ); ?></button>
                <?php endif; ?>
            </div>
            <p class="description"><?php echo esc_html__( 'Кнопки используют уже сохранённые настройки. Если вы только что вставили email, пароль или CalDAV URL, сначала нажмите «Сохранить настройки».', 'wss-wcb-yandex-calendar' ); ?></p>
            <?php do_action('wss_wcb_yc_after_actions', $options, $is_pro); ?>

            <h2><?php echo esc_html__( 'Как работает отмена', 'wss-wcb-yandex-calendar' ); ?></h2>
            <p><?php echo esc_html__( 'В Free-версии отправляются новые активные бронирования. В Pro-версии событие не удаляется из календаря: заголовок обновляется с префиксом', 'wss-wcb-yandex-calendar' ); ?> <code><?php echo esc_html__( '[ОТМЕНЕНО]', 'wss-wcb-yandex-calendar' ); ?></code><?php echo esc_html__( '. Если позже появится новая активная бронь на то же время, она будет создана отдельным событием, потому что UID привязан к ID бронирования.', 'wss-wcb-yandex-calendar' ); ?></p>
        </div>
        <?php
    }

    public function admin_notices(): void
    {
        $notice = $this->get_current_notice();
        if (!$notice) {
            return;
        }

        printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($notice['type']), esc_html($notice['message']));
    }

    private function render_inline_notice(): void
    {
        $notice = $this->get_current_notice();
        if (!$notice) {
            return;
        }

        printf('<div class="notice notice-%s inline is-dismissible"><p>%s</p></div>', esc_attr($notice['type']), esc_html($notice['message']));
    }

    private function get_current_notice(): ?array
    {
        static $notice = null;
        static $loaded = false;

        if ($loaded) {
            return $notice;
        }

        $loaded = true;
        $notice = null;

        if (isset($_GET['wss_wcb_yc_notice'], $_GET['wss_wcb_yc_notice_type'])) {
            $type = sanitize_key(wp_unslash($_GET['wss_wcb_yc_notice_type']));
            $message = sanitize_text_field(wp_unslash($_GET['wss_wcb_yc_notice']));
            if ($message !== '') {
                $notice = [
                    'type'    => in_array($type, ['success', 'error', 'warning', 'info'], true) ? $type : 'info',
                    'message' => $message,
                ];
                return $notice;
            }
        }

        $transient_notice = get_transient(self::LAST_NOTICE);
        if ($transient_notice && is_array($transient_notice)) {
            delete_transient(self::LAST_NOTICE);
            $type = sanitize_key($transient_notice['type'] ?? 'info');
            $message = sanitize_text_field($transient_notice['message'] ?? '');
            if ($message !== '') {
                $notice = [
                    'type'    => in_array($type, ['success', 'error', 'warning', 'info'], true) ? $type : 'info',
                    'message' => $message,
                ];
            }
        }

        return $notice;
    }

    public function handle_test_connection(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(__( 'Недостаточно прав.', 'wss-wcb-yandex-calendar' ));
        }
        check_admin_referer('wss_wcb_yc_test_connection');

        $client = $this->client();
        if (is_wp_error($client)) {
            $this->redirect_notice('error', $client->get_error_message());
        }

        $result = $client->test_connection();
        if (is_wp_error($result)) {
            $this->redirect_notice('error', $result->get_error_message());
        }

        $this->redirect_notice('success', __( 'Подключение к Яндекс.Календарю успешно проверено.', 'wss-wcb-yandex-calendar' ));
    }

    public function handle_manual_sync_future(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(__( 'Недостаточно прав.', 'wss-wcb-yandex-calendar' ));
        }
        check_admin_referer('wss_wcb_yc_sync_future');

        if (!$this->is_pro()) {
            $this->redirect_notice('warning', __( 'Первичная синхронизация будущих бронирований доступна в Pro-версии.', 'wss-wcb-yandex-calendar' ));
        }

        $result = $this->schedule_future_sync();
        if (is_wp_error($result)) {
            $this->redirect_notice('error', $result->get_error_message());
        }

        $this->redirect_notice('success', sprintf(__( __('Отобрано для синхронизации %d. Проверьте состояние выборки в диагностике.', 'wss-wcb-yandex-calendar'), 'wss-wcb-yandex-calendar' ), (int) $result));
    }

    public function handle_clear_links(): void
    {
        if (!current_user_can('manage_woocommerce') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die(__( 'Недостаточно прав.', 'wss-wcb-yandex-calendar' ));
        }
        check_admin_referer('wss_wcb_yc_clear_links');

        if (!$this->is_pro()) {
            $this->redirect_notice('warning', __( 'Очистка связей доступна в Pro-версии.', 'wss-wcb-yandex-calendar' ));
        }

        $query = new WP_Query([
            'post_type'      => 'wc_booking',
            'post_status'    => 'any',
            'posts_per_page' => 500,
            'fields'         => 'ids',
            'meta_query'     => [
                [
                    'key'     => '_wss_yandex_calendar_uid',
                    'compare' => 'EXISTS',
                ],
            ],
        ]);

        global $wpdb;
        $refs = $query->posts;
        if (($_POST['wss_items_only'] ?? '') === '1') {
            $items = $wpdb->get_col("SELECT DISTINCT order_item_id FROM {$wpdb->prefix}woocommerce_order_itemmeta
                WHERE meta_key='_wss_yandex_calendar_uid' ORDER BY order_item_id LIMIT 500");
            $refs = array_map(static function ($id) { return 'item-' . (int) $id; }, $items);
        }
        $count = 0;
        foreach ($refs as $booking_id) {
            $lock = $this->lock_name($booking_id, 'write');
            if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== '1') {
                continue;
            }
            try {
                wp_clear_scheduled_hook(self::HOOK, [$booking_id]);
                if (function_exists('as_unschedule_all_actions') && did_action('action_scheduler_init')) {
                    as_unschedule_all_actions(self::HOOK, [$booking_id], self::GROUP);
                }
                foreach (['issue', 'overlap', 'flight'] as $suffix) {
                    delete_option('wss_yc_' . $suffix . '_' . $booking_id);
                }
                if ((get_option('wss_yc_attention')['id'] ?? null) === $booking_id) {
                    delete_option('wss_yc_attention');
                }
                $this->remove_meta($booking_id, '_wss_yc_slot_stamp');
                $this->remove_meta($booking_id, '_wss_yandex_calendar_last_error');
                $this->remove_meta($booking_id, '_wss_yc_payload');
                $this->remove_meta($booking_id, '_wss_yc_retry');
                $this->remove_meta($booking_id, '_wss_yandex_calendar_uid');
                $this->remove_meta($booking_id, '_wss_yandex_calendar_event_url');
                $this->remove_meta($booking_id, '_wss_yandex_calendar_etag');
                $this->remove_meta($booking_id, '_wss_yandex_calendar_synced_at');
                $this->remove_meta($booking_id, '_wss_yandex_calendar_cancelled');
                $count++;
            } finally {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        }

        $this->redirect_notice('success', sprintf(__( 'Связь с Яндекс UID очищена у %d бронирований. События в календаре не удалялись.', 'wss-wcb-yandex-calendar' ), $count));
    }

    public function queue_booking_sync_from_save(int $post_id, WP_Post $post, bool $update): void
    {
        if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
            return;
        }
        $this->queue_booking_sync($post_id);
    }

    public function queue_booking_sync_from_status_change(string $new_status, string $old_status, WP_Post $post): void
    {
        if ($post->post_type !== 'wc_booking') {
            return;
        }
        $this->queue_booking_sync((int) $post->ID);
    }

    public function queue_order_bookings_sync(int $order_id, string $old_status, string $new_status, $order): void
    {
        $this->queue_items($order_id);
        $booking_ids = $this->get_booking_ids_by_order_id($order_id);
        foreach ($booking_ids as $booking_id) {
            $this->queue_booking_sync($booking_id);
        }
    }

    private const HOOK = 'wss_wcb_yc_sync_booking';
    private const GROUP = 'wss-wcb-yandex-calendar';

    public function queue_booking_sync($booking_id): void
    {
        $id = $this->normalize_booking_id($booking_id);
        if ($id && $this->is_enabled()) {
            $this->enqueue($id, 0);
        }
    }

    private function lock_name($id, string $kind): string
    {
        global $wpdb;
        return 'yc_' . $kind . '_' . md5(DB_NAME . ':' . $wpdb->prefix . ':' . $id);
    }

    // Serialize the pending check and insert. A running job must not swallow a later edit.
    private function enqueue($id, int $delay): bool
    {
        global $wpdb;
        $lock = $this->lock_name($id, 'queue');
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 3)', $lock)) !== '1') {
            $this->issue($id, __('Очередь недоступна.', 'wss-wcb-yandex-calendar'));
            $this->log_sync_result($id, new WP_Error('yc_busy', __('Очередь недоступна. Повторите синхронизацию.', 'wss-wcb-yandex-calendar')));
            return false;
        }
        try {
            $args = [$id];
            if (wp_next_scheduled(self::HOOK, $args)) {
                return true;
            }
            if (function_exists('as_get_scheduled_actions') && function_exists('as_schedule_single_action')
                && function_exists('as_enqueue_async_action') && did_action('action_scheduler_init')) {
                $pending = as_get_scheduled_actions([
                    'hook' => self::HOOK, 'group' => self::GROUP, 'args' => $args,
                    'status' => 'pending', 'per_page' => 1,
                ], 'ids');
                if ($pending) {
                    return true;
                }
                $job = $delay ? as_schedule_single_action(time() + $delay, self::HOOK, $args, self::GROUP)
                    : as_enqueue_async_action(self::HOOK, $args, self::GROUP);
                if ($job) {
                    return true;
                }
            }
            $scheduled = wp_schedule_single_event(time() + max(15, $delay), self::HOOK, $args);
            if (!$scheduled) {
                $this->issue($id, __('Очередь недоступна.', 'wss-wcb-yandex-calendar'));
                $this->log_sync_result($id, new WP_Error('yc_schedule', __('Не удалось назначить задачу. Проверьте очередь.', 'wss-wcb-yandex-calendar')));
            }
            return (bool) $scheduled;
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    public function sync_booking($booking_id)
    {
        global $wpdb;
        $id = $this->normalize_booking_id($booking_id);
        if (!$id || !$this->is_enabled()) {
            return new WP_Error('wss_wcb_yc_disabled', __('Синхронизация выключена.', 'wss-wcb-yandex-calendar'));
        }
        $lock = $this->lock_name($id, 'write');
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== '1') {
            // One follow-up rereads any changes made while another process was sending.
            update_option('wss_yc_overlap_' . $id, time(), false);
            $this->enqueue($id, 30);
            return new WP_Error('yc_busy', __('Событие уже обрабатывается.', 'wss-wcb-yandex-calendar'));
        }
        try {
            if (!$this->is_item($id)) {
                wp_cache_delete($id, 'posts');
                wp_cache_delete($id, 'post_meta');
            }
            update_option('wss_yc_flight_' . $id, time(), false);
            $retry = $this->meta($id, '_wss_yc_retry', true);
            $remaining = (int) ($retry['due'] ?? 0) - time();
            if ($remaining > 0) {
                $this->enqueue($id, $remaining);
                return new WP_Error('yc_wait', __('Ожидается повторная отправка.', 'wss-wcb-yandex-calendar'));
            }
            try {
                $result = $this->send_booking($id);
            } catch (Throwable $e) {
                $result = new WP_Error('yc_worker', __('Задание прервано. Проверьте бронирование.', 'wss-wcb-yandex-calendar'), ['retry'=>true]);
            }
            $data = is_wp_error($result) ? $result->get_error_data() : null;
            $attempt = (int) ($retry['attempt'] ?? 0);
            $delays = [60, 300, 900, 3600, 14400];
            if (!empty($data['retry']) && isset($delays[$attempt]) && ($data['delay'] ?? 0) <= DAY_IN_SECONDS) {
                $delay = max($delays[$attempt], (int) ($data['delay'] ?? 0));
                $this->save_meta($id, '_wss_yc_retry', ['attempt' => $attempt + 1, 'due' => time() + $delay]);
                if ($this->enqueue($id, $delay)) {
                    return $result;
                }
            }
            $this->remove_meta($id, '_wss_yc_retry');
            if (is_wp_error($result) && strpos($result->get_error_code(), 'yc_') === 0) {
                $notice = __('Бронирование #', 'wss-wcb-yandex-calendar') . $id . '. ' . $result->get_error_message();
                if (!empty($data['retry'])) {
                    $notice .= __(' Автоматические повторы остановлены. Проверьте очередь и повторите вручную.', 'wss-wcb-yandex-calendar');
                }
                $this->issue($id, $notice);
                update_option('wss_yc_attention', ['id' => $id, 'message' => $notice], false);
            } elseif ($result === true && (get_option('wss_yc_attention')['id'] ?? 0) === $id) {
                delete_option('wss_yc_attention');
            }
            if ($result === true) {
                delete_option('wss_yc_issue_' . $id);
            }
            return $result;
        } finally {
            delete_option('wss_yc_flight_' . $id);
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }


    private function normalize_booking_id($booking_id)
    {
        if ($this->is_item($booking_id)) {
            return $booking_id;
        }
        if (is_object($booking_id) && method_exists($booking_id, 'get_id')) {
            return absint($booking_id->get_id());
        }
        if (is_object($booking_id) && isset($booking_id->ID)) {
            return absint($booking_id->ID);
        }
        return is_numeric($booking_id) ? absint($booking_id) : 0;
    }

    private function send_booking($booking_id)
    {
        $booking_id = $this->normalize_booking_id($booking_id);
        if (!$booking_id || !$this->is_enabled()) {
            return new WP_Error('wss_wcb_yc_disabled', __( __('Синхронизация выключена.', 'wss-wcb-yandex-calendar'), 'wss-wcb-yandex-calendar' ));
        }

        if ($this->is_item($booking_id)) {
            return $this->send_item($booking_id);
        }
        if (get_post_type($booking_id) !== 'wc_booking') {
            return new WP_Error('yc_invalid', __('Неизвестное бронирование.', 'wss-wcb-yandex-calendar'));
        }
        $booking = $this->get_booking($booking_id);
        if (!$booking) {
            return new WP_Error('wss_wcb_yc_booking_not_found', __( 'Бронирование не найдено.', 'wss-wcb-yandex-calendar' ));
        }

        foreach (['_booking_start', '_booking_end'] as $field) {
            $raw = (string) get_post_meta($booking_id, $field, true);
            if (preg_match('/^\d{14}$/D', $raw)) {
                $local = DateTimeImmutable::createFromFormat('!YmdHis', $raw, $this->event_timezone());
                if (!$local || $local->format('YmdHis') !== $raw) {
                    return new WP_Error('yc_time', __('Проверьте локальное время бронирования и часовой пояс.', 'wss-wcb-yandex-calendar'));
                }
            }
        }
        $start_ts = $this->get_booking_start_ts($booking, $booking_id);
        if (!$this->is_current_or_future($start_ts)) {
            return new WP_Error('wss_wcb_yc_past_booking', __( 'Прошедшие бронирования не синхронизируются.', 'wss-wcb-yandex-calendar' ));
        }

        $order_id = $this->get_booking_order_id($booking, $booking_id);
        $order = $order_id ? wc_get_order($order_id) : false;
        $order_status = $order ? $order->get_status() : '';
        $booking_status = $this->get_booking_status($booking, $booking_id);

        $has_existing_event = (bool) $this->meta($booking_id, '_wss_yandex_calendar_uid', true);
        $is_booking_cancelled = in_array($booking_status, ['cancelled', 'trash'], true);
        $is_order_active = $order && in_array($order_status, self::options()['active_statuses'], true);

        if (!$is_order_active && !$has_existing_event) {
            return new WP_Error('wss_wcb_yc_not_active', __( 'У бронирования нет активного заказа и ещё нет события в календаре.', 'wss-wcb-yandex-calendar' ));
        }

        $cancelled = $is_booking_cancelled || !$is_order_active;
        if ($cancelled && !$this->is_pro()) {
            return new WP_Error('wss_wcb_yc_cancel_pro_required', __( 'Пометка отменённых событий доступна в Pro-версии.', 'wss-wcb-yandex-calendar' ));
        }
        $event = $this->build_event_data($booking, $booking_id, $order, $cancelled);

        return $this->deliver($booking_id, $event);
    }

    private function deliver($booking_id, array $event)
    {
        $client = $this->client();
        if (is_wp_error($client)) {
            $this->log_sync_result($booking_id, $client);
            return $client;
        }

        $fingerprint = hash('sha256', serialize([self::options()['caldav_url'], $event]));
        if (get_option('wss_yc_overlap_' . $booking_id)) {
            delete_option('wss_yc_overlap_' . $booking_id);
            if ($this->meta($booking_id, '_wss_yandex_calendar_uid') &&
                !$this->meta($booking_id, '_wss_yandex_calendar_last_error') &&
                $this->meta($booking_id, '_wss_yc_payload') === $fingerprint) {
                return true;
            }
        }
        $result = $client->put_event(
            $event['uid'], WSS_WCB_YC_ICS_Builder::build($event),
            (string) $this->meta($booking_id, '_wss_yandex_calendar_etag', true),
            (string) $this->meta($booking_id, '_wss_yandex_calendar_event_url', true)
        );
        $this->log_sync_result($booking_id, $result);

        if (is_wp_error($result)) {
            return $result;
        }

        $this->save_meta($booking_id, '_wss_yandex_calendar_uid', $event['uid']);
        $this->save_meta($booking_id, '_wss_yandex_calendar_event_url', $result['url'] ?? '');
        $this->save_meta($booking_id, '_wss_yandex_calendar_etag', wp_slash($result['etag'] ?? ''));
        $this->save_meta($booking_id, '_wss_yandex_calendar_synced_at', current_time('mysql'));
        $this->save_meta($booking_id, '_wss_yc_payload', $fingerprint);
        $this->save_meta($booking_id, '_wss_yandex_calendar_cancelled', $event['cancelled'] ? '1' : '0');

        return true;
    }

    private function build_event_data($booking, $booking_id, $order, bool $cancelled): array
    {
        $start_ts = $this->is_item($booking_id) ? $booking['start'] : $this->get_booking_start_ts($booking, $booking_id);
        $end_ts   = $this->is_item($booking_id) ? $booking['end'] : $this->get_booking_end_ts($booking, $booking_id);
        if ($end_ts <= $start_ts) {
            $end_ts = $start_ts + HOUR_IN_SECONDS;
        }

        $product_name = $this->is_item($booking_id) ? $booking['name'] : $this->get_booking_product_name($booking, $booking_id);
        $persons = $this->is_item($booking_id) ? $booking['qty'] : $this->get_booking_persons_count($booking, $booking_id);
        $persons_label = $this->plural_ru($persons, __( 'билет', 'wss-wcb-yandex-calendar' ), __( 'билета', 'wss-wcb-yandex-calendar' ), __( 'билетов', 'wss-wcb-yandex-calendar' ));

        $order_id = $order ? $order->get_id() : $this->get_booking_order_id($booking, $booking_id);
        $customer_name = $this->get_customer_name($order);
        $customer_phone = $order ? $order->get_billing_phone() : '';
        $customer_email = $order ? $order->get_billing_email() : '';
        $order_status = $order ? wc_get_order_status_name($order->get_status()) : '';
        $booking_status = $this->is_item($booking_id) ? ($cancelled ? 'cancelled' : 'confirmed') : $this->get_booking_status($booking, $booking_id);

        $admin_order_url = $order_id ? $this->get_admin_order_url($order_id) : '';
        $admin_booking_url = $this->is_item($booking_id) ? $admin_order_url : admin_url('post.php?post=' . $booking_id . '&action=edit');

        $replacements = [
            '{booking_id}'       => (string) $booking_id,
            '{order_id}'         => (string) $order_id,
            '{product_name}'     => $product_name,
            '{persons}'          => (string) $persons,
            '{persons_label}'    => $persons_label,
            '{customer_name}'    => $customer_name,
            '{customer_phone}'   => $customer_phone,
            '{customer_email}'   => $customer_email,
            '{order_status}'     => $order_status,
            '{booking_status}'   => $booking_status,
            '{start_datetime}'   => $this->format_datetime($start_ts),
            '{end_datetime}'     => $this->format_datetime($end_ts),
            '{admin_order_url}'  => $admin_order_url,
            '{admin_booking_url}' => $admin_booking_url,
        ];

        $options = self::options();
        foreach (self::OPTIONAL as $field => $label) {
            if (!in_array($field, (array) $options['shared_fields'], true)) {
                $replacements['{' . $field . '}'] = '';
            }
        }
        $summary = strtr($options['title_template'], $replacements);
        $description = strtr($options['description_template'], $replacements);

        if ($cancelled && strpos($summary, __( '[ОТМЕНЕНО]', 'wss-wcb-yandex-calendar' )) === false) {
            $summary = __( '[ОТМЕНЕНО] ', 'wss-wcb-yandex-calendar' ) . $summary;
        }

        return [
            'uid'         => $this->event_uid($booking_id),
            'summary'     => $summary,
            'description' => $description,
            'start_ts'    => $start_ts,
            'end_ts'      => $end_ts,
            'timezone'    => $this->event_timezone_string(),
            'cancelled'   => $cancelled,
        ];
    }

    private function is_pro(): bool
    {
        return self::is_pro_available();
    }

    private function available_order_statuses(): array
    {
        if (function_exists('wc_get_order_statuses')) {
            $statuses = [];
            foreach (wc_get_order_statuses() as $key => $label) {
                $statuses[$this->normalize_order_status_key($key)] = $label;
            }
            return $statuses;
        }

        return [
            'processing' => __( 'Обработка', 'wss-wcb-yandex-calendar' ),
            'completed'  => __( 'Выполнен', 'wss-wcb-yandex-calendar' ),
        ];
    }

    private function normalize_order_status_key($status): string
    {
        $status = sanitize_key((string) $status);
        if (strpos($status, 'wc-') === 0) {
            $status = substr($status, 3);
        }
        return $status;
    }

    private function client()
    {
        $options = self::options();
        if (!$this->has_required_settings($options)) {
            return new WP_Error('wss_wcb_yc_missing_settings', __( 'Заполните Email Яндекса, пароль приложения и CalDAV URL календаря.', 'wss-wcb-yandex-calendar' ));
        }
        return new WSS_WCB_YC_CalDAV_Client($options['caldav_url'], $options['email'], $options['app_password']);
    }

    private function has_required_settings(array $options): bool
    {
        return !empty($options['email']) && !empty($options['app_password']) && !empty($options['caldav_url']);
    }

    private function is_enabled(): bool
    {
        $options = self::options();
        return $options['enabled'] === '1';
    }

    private function get_booking($booking_id)
    {
        if (class_exists('WC_Booking')) {
            try {
                return new WC_Booking($booking_id);
            } catch (Throwable $e) {
                return false;
            }
        }
        return get_post($booking_id);
    }

    private function get_booking_start_ts($booking, int $booking_id): int
    {
        // WooCommerce Bookings stores _booking_start as a local wall-clock value,
        // for example 20260604180000. WC_Booking::get_start('U') may already be
        // shifted to UTC on some installations, which caused Yandex to show +3 hours.
        // Therefore we prefer the raw booking meta and parse it in the configured timezone.
        $raw = get_post_meta($booking_id, '_booking_start', true);
        $timestamp = $this->parse_booking_datetime($raw);
        if ($timestamp > 0) {
            return $timestamp;
        }

        if (is_object($booking) && method_exists($booking, 'get_start')) {
            $value = $booking->get_start('U');
            if (is_numeric($value)) {
                return (int) $value;
            }
            $parsed = strtotime((string) $value);
            if ($parsed) {
                return $parsed;
            }
        }

        return 0;
    }

    private function get_booking_end_ts($booking, int $booking_id): int
    {
        $raw = get_post_meta($booking_id, '_booking_end', true);
        $timestamp = $this->parse_booking_datetime($raw);
        if ($timestamp > 0) {
            return $timestamp;
        }

        if (is_object($booking) && method_exists($booking, 'get_end')) {
            $value = $booking->get_end('U');
            if (is_numeric($value)) {
                return (int) $value;
            }
            $parsed = strtotime((string) $value);
            if ($parsed) {
                return $parsed;
            }
        }

        return 0;
    }

    private function parse_booking_datetime($raw): int
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return 0;
        }
        if (preg_match('/^\d{14}$/', $raw)) {
            $dt = DateTime::createFromFormat('!YmdHis', $raw, $this->event_timezone());
            return $dt ? $dt->getTimestamp() : 0;
        }
        if (preg_match('/^\d{8}$/', $raw)) {
            $dt = DateTime::createFromFormat('!Ymd', $raw, $this->event_timezone());
            return $dt ? $dt->getTimestamp() : 0;
        }
        if (is_numeric($raw)) {
            return (int) $raw;
        }
        $parsed = strtotime($raw);
        return $parsed ?: 0;
    }

    private function is_current_or_future(int $start_ts): bool
    {
        if ($start_ts <= 0) {
            return false;
        }
        $today = new DateTime('today', $this->event_timezone());
        return $start_ts >= $today->getTimestamp();
    }

    private function today_start_booking_value(): string
    {
        $today = new DateTime('today', $this->event_timezone());
        return $today->format('Ymd000000');
    }

    private function event_timezone_string(): string
    {
        $options = self::options();
        $timezone = trim((string) ($options['timezone'] ?? ''));
        if ($timezone === '') {
            $timezone = wp_timezone_string() ?: 'Europe/Moscow';
        }

        try {
            new DateTimeZone($timezone);
            return $timezone;
        } catch (Throwable $e) {
            return 'Europe/Moscow';
        }
    }

    private function event_timezone(): DateTimeZone
    {
        return new DateTimeZone($this->event_timezone_string());
    }

    private function get_booking_order_id($booking, int $booking_id): int
    {
        if (is_object($booking) && method_exists($booking, 'get_order_id')) {
            $order_id = absint($booking->get_order_id());
            if ($order_id) {
                return $order_id;
            }
        }

        $order_id = absint(get_post_meta($booking_id, '_booking_order_id', true));
        if ($order_id) {
            return $order_id;
        }

        $order_item_id = absint(get_post_meta($booking_id, '_booking_order_item_id', true));
        if ($order_item_id && function_exists('wc_get_order_id_by_order_item_id')) {
            return absint(wc_get_order_id_by_order_item_id($order_item_id));
        }

        $post = get_post($booking_id);
        if ($post && $post->post_parent) {
            $parent = absint($post->post_parent);
            if (function_exists('wc_get_order') && wc_get_order($parent)) {
                return $parent;
            }
        }

        return 0;
    }

    private function get_booking_ids_by_order_id(int $order_id): array
    {
        $ids = [];

        $query = new WP_Query([
            'post_type'      => 'wc_booking',
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_query'     => [
                'relation' => 'OR',
                [
                    'key'   => '_booking_order_id',
                    'value' => $order_id,
                ],
                [
                    'key'   => '_order_id',
                    'value' => $order_id,
                ],
            ],
        ]);
        $ids = array_merge($ids, array_map('absint', $query->posts));

        $parent_query = new WP_Query([
            'post_type'      => 'wc_booking',
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'post_parent'    => $order_id,
        ]);
        $ids = array_merge($ids, array_map('absint', $parent_query->posts));

        $order = function_exists('wc_get_order') ? wc_get_order($order_id) : false;
        if ($order) {
            foreach ($order->get_items() as $item_id => $item) {
                $booking_id = absint($item->get_meta('_booking_id', true));
                if ($booking_id) {
                    $ids[] = $booking_id;
                }

                foreach ($item->get_meta_data() as $meta) {
                    $key = is_object($meta) && method_exists($meta, 'get_data') ? ($meta->get_data()['key'] ?? '') : '';
                    $value = is_object($meta) && method_exists($meta, 'get_data') ? ($meta->get_data()['value'] ?? '') : '';
                    if (in_array($key, ['_booking_id', 'booking_id', 'Booking ID'], true) && is_numeric($value)) {
                        $ids[] = absint($value);
                    }
                }
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }

    private function get_booking_status($booking, int $booking_id): string
    {
        if (is_object($booking) && method_exists($booking, 'get_status')) {
            return sanitize_key($booking->get_status());
        }
        $post = get_post($booking_id);
        return $post ? sanitize_key($post->post_status) : '';
    }

    private function get_booking_product_name($booking, int $booking_id): string
    {
        if (is_object($booking) && method_exists($booking, 'get_product')) {
            $product = $booking->get_product();
            if ($product && is_object($product) && method_exists($product, 'get_name')) {
                return $product->get_name();
            }
        }

        $product_id = 0;
        if (is_object($booking) && method_exists($booking, 'get_product_id')) {
            $product_id = absint($booking->get_product_id());
        }
        if (!$product_id) {
            $product_id = absint(get_post_meta($booking_id, '_booking_product_id', true));
        }

        if ($product_id) {
            $product = function_exists('wc_get_product') ? wc_get_product($product_id) : false;
            if ($product && method_exists($product, 'get_name')) {
                return $product->get_name();
            }
            return get_the_title($product_id);
        }

        return __( 'Бронирование', 'wss-wcb-yandex-calendar' );
    }

    private function get_booking_persons_count($booking, int $booking_id): int
    {
        $persons = [];
        if (is_object($booking) && method_exists($booking, 'get_person_counts')) {
            $persons = $booking->get_person_counts();
        }
        if (!$persons) {
            $persons = get_post_meta($booking_id, '_booking_persons', true);
        }

        if (is_array($persons)) {
            $sum = 0;
            foreach ($persons as $count) {
                $sum += absint($count);
            }
            return max(1, $sum);
        }

        $persons = absint($persons);
        return max(1, $persons);
    }

    private function get_customer_name($order): string
    {
        if (!$order) {
            return '';
        }
        $name = trim($order->get_formatted_billing_full_name());
        if ($name === '') {
            $name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
        }
        return $name;
    }

    private function event_uid($booking_id): string
    {
        $existing = $this->meta($booking_id, '_wss_yandex_calendar_uid', true);
        if ($existing) {
            return sanitize_text_field($existing);
        }
        $host = wp_parse_url(home_url(), PHP_URL_HOST) ?: 'site';
        return 'wss-booking-' . $booking_id . '-' . substr(md5(home_url()), 0, 8) . '@' . sanitize_title($host);
    }


    private function get_admin_order_url(int $order_id): string
    {
        if (class_exists('Automattic\\WooCommerce\\Utilities\\OrderUtil')) {
            try {
                if (\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
                    return admin_url('admin.php?page=wc-orders&action=edit&id=' . $order_id);
                }
            } catch (Throwable $e) {
                // Fallback ниже.
            }
        }

        return admin_url('post.php?post=' . $order_id . '&action=edit');
    }

    private function format_datetime(int $timestamp): string
    {
        if ($timestamp <= 0) {
            return '';
        }
        return wp_date('d.m.Y H:i', $timestamp, $this->event_timezone());
    }

    private function plural_ru(int $number, string $one, string $few, string $many): string
    {
        if (strpos(determine_locale(), 'en') === 0) {
            return abs($number) === 1 ? $one : $many;
        }
        $n = abs($number) % 100;
        $n1 = $n % 10;
        if ($n > 10 && $n < 20) {
            return $many;
        }
        if ($n1 > 1 && $n1 < 5) {
            return $few;
        }
        if ($n1 === 1) {
            return $one;
        }
        return $many;
    }

    private function log_sync_result($booking_id, $result): void
    {
        if (is_wp_error($result)) {
            $this->save_meta($booking_id, '_wss_yandex_calendar_last_error', $result->get_error_message());
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error('Yandex Calendar sync error for booking #' . $booking_id . ': ' . $result->get_error_message(), ['source' => 'wss-wcb-yandex-calendar']);
            }
            return;
        }

        $this->remove_meta($booking_id, '_wss_yandex_calendar_last_error');
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->info('Yandex Calendar sync success for booking #' . $booking_id, ['source' => 'wss-wcb-yandex-calendar']);
        }
    }

    private function redirect_notice(string $type, string $message): void
    {
        $type = in_array($type, ['success', 'error', 'warning', 'info'], true) ? $type : 'info';
        $message = wp_strip_all_tags($message);

        set_transient(self::LAST_NOTICE, ['type' => $type, 'message' => $message], 60);

        $url = add_query_arg(
            [
                'page' => 'wss-wcb-yandex-calendar',
                'wss_wcb_yc_notice_type' => $type,
                'wss_wcb_yc_notice' => rawurlencode($message),
            ],
            admin_url('admin.php')
        );

        wp_safe_redirect($url);
        exit;
    }
}

