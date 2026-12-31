<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;
$phases = [
    'scan'=>'Чтение карточек', 'images'=>'Изображения', 'match'=>'Дубли товаров', 'seo'=>'Страницы SEO',
    'seo_match'=>'Дубли SEO', 'attributes'=>'Характеристики', 'content'=>'Контент', 'history'=>'Сохранение истории',
];
$available = Background::available();
$schedule = get_option( Background::OPTION, [] );
$next_run = $available ? as_next_scheduled_action( Background::AUTO, [], Background::GROUP ) : false;
$admin = current_user_can( 'manage_options' );
?>
<section class="wssca-panel ca-background">
    <h2>Фоновая проверка</h2>
    <?php if ( $admin ) : ?>
        <form class="wssca-actions" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="ca-background">
            <?php wp_nonce_field( 'wss_ca_background' ); ?>
            <input type="hidden" name="action" value="wss_ca_background">
            <input type="hidden" name="token" value="<?php echo esc_attr( $running ? $s['job'] : $s['token'] ); ?>">
            <?php if ( $running ) : ?>
                <button class="button" name="operation" value="pause">Приостановить</button>
            <?php elseif ( $available && $active && empty( $s['seo']['live'] ) ) : ?>
                <button class="button button-primary" name="operation" value="resume">Продолжить в фоне</button>
            <?php elseif ( $available && ! $active ) : ?>
                <button class="button button-primary" name="operation" value="full">Полная в фоне</button>
                <button class="button" name="operation" value="repeat">С учётом изменений</button>
            <?php endif; ?>
        </form>
    <?php endif; ?>
    <?php if ( $admin && $available ) : ?>
        <form class="wssca-actions" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            
            <input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'wss_ca_background' ) ); ?>">
            <input type="hidden" name="action" value="wss_ca_background">
            <input type="hidden" name="operation" value="load_mode">
            <label>Нагрузка на магазин
                <select name="load_mode">
                    <option value="standard" <?php selected( ! Background::quiet() ); ?>>Обычная</option>
                    <option value="quiet" <?php selected( Background::quiet() ); ?>>Щадящая</option>
                </select>
            </label>
            <button type="submit" class="button">Сохранить режим</button>
        </form>
        <p>Щадящий режим сокращает время работы за один запуск и увеличивает паузу с 3 до 10 секунд.
        Он действует со следующего фонового задания. Во время импорта приостановите аудит.</p>
    <?php endif; ?>
    <?php if ( $running ) :
        [ $position, $total ] = match ( $s['phase'] ) {
            'images'=>[ $s['checked'], $s['attachments'] ],
            'match'=>[ $s['matched'], $s['seen'] ],
            'seo'=>[ $s['seo']['seen'], $s['seo']['total'] ],
            'seo_match'=>[ $s['seo']['matched'], $s['seo']['seen'] ],
            'attributes'=>[ $s['attrs']['checked'], $s['seen'] ],
            'history'=>[ $s['history']['saved'], $s['history']['total'] ],
            'content'=>[ $s['content']['checked'], $s['seen'] - $s['variations'] ],
            default=>[ $s['seen'], $s['total'] ],
        };
        ?>
        <p><b><?php echo esc_html( $phases[ $s['phase'] ] ); ?></b> · <?php echo (int) $position; ?> из <?php echo (int) $total; ?> · Последний шаг <?php echo esc_html( wp_date( 'H:i:s', $s['updated'] ?? $s['started'] ) ); ?></p>
        <progress value="<?php echo (int) $position; ?>" max="<?php echo max( 1, (int) $total ); ?>" aria-label="Прогресс этапа"></progress>
        <p>Вкладку можно закрыть. <a href="<?php echo esc_url( $home ); ?>">Обновить статус</a></p>
        <?php if ( time() - ( $s['updated'] ?? $s['started'] ) > 300 ) : ?>
            <p><strong>Более пяти минут без изменений.</strong> Проверьте запуск WP-Cron и задания группы wss-catalog-audit. Можно приостановить и продолжить вручную.</p>
        <?php endif; ?>
    <?php elseif ( ! $available ) : ?>
        <p>Action Scheduler недоступен. Используйте обычную проверку.</p>
    <?php elseif ( $active && ! empty( $s['seo']['live'] ) ) : ?>
        <p>Проверка HTML витрины выполняется только при открытой вкладке.</p>
    <?php else : ?>
        <p>Фоновый запуск проверяет товары, SEO, характеристики и контент без обхода HTML. Режим «С учётом изменений» повторно использует данные неизменённых простых товаров. Общие проверки выполняются заново. При начале нового аудита текущий отчёт заменяется.</p>
    <?php endif; ?>
    <?php if ( $admin && $available ) : ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ca-schedule">
            <input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'wss_ca_background' ) ); ?>">
            <input type="hidden" name="action" value="wss_ca_background">
            <input type="hidden" name="operation" value="schedule">
            <label>Автозапуск <select name="interval">
                <?php foreach ( [ 0=>'Отключён', DAY_IN_SECONDS=>'Каждые сутки', WEEK_IN_SECONDS=>'Каждую неделю' ] as $value => $title ) : ?>
                    <option value="<?php echo (int) $value; ?>" <?php selected( $schedule['interval'] ?? 0, $value ); ?>><?php echo esc_html( $title ); ?></option>
                <?php endforeach; ?>
            </select></label>
            <button class="button">Сохранить расписание</button>
            <?php if ( is_int( $next_run ) ) : ?><span>Следующий запуск · <?php echo esc_html( wp_date( 'd.m.Y H:i', $next_run ) ); ?></span><?php endif; ?>
        </form>
        <p>Расписание заменяет предыдущий отчёт с учётом изменений. Для выполнения нужен работающий WP-Cron или системный запуск очереди WooCommerce.</p>
    <?php endif; ?>
    <?php if ( ! empty( $s['timing'] ) ) : ?>
        <details class="ca-speed">
            <summary>Производительность · <?php echo esc_html( number_format_i18n( array_sum( array_column( $s['timing'], 'ms' ) ) / 1000, 2 ) ); ?> с работы · пик PHP <?php echo esc_html( size_format( $s['peak'] ) ); ?> · повторно использовано <?php echo (int) ( $s['reused'] ?? 0 ); ?></summary>
            <div class="wssca-scroll"><table class="widefat striped"><thead><tr><th>Этап</th><th>Пакеты</th><th>Работа, с</th><th>Макс., мс</th><th>SQL внутри этапа</th></tr></thead><tbody>
            <?php foreach ( $s['timing'] as $phase => $metric ) : ?>
                <tr><td><?php echo esc_html( $phases[ $phase ] ); ?></td><td><?php echo (int) $metric['steps']; ?></td>
                <td><?php echo esc_html( number_format_i18n( $metric['ms'] / 1000, 3 ) ); ?></td><td><?php echo (int) $metric['max']; ?></td><td><?php echo (int) $metric['sql']; ?></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
            <p>Без ожидания в очереди, подготовки таблиц и записи контрольной точки. Пик памяти включает WordPress и другие плагины.</p>
        </details>
    <?php endif; ?>
</section>
