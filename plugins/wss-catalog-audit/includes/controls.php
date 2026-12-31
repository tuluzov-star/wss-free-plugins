<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;
?>
    <div class="wssca-panel">
        <h2><?php echo $done ? 'Проверка завершена' : 'Проверка в открытой вкладке'; ?></h2>
        <?php if ( $active ) : ?>
        <p>Проверка приостановлена. Кнопка «Продолжить» запустит её с последнего сохранённого шага.</p>
        <?php elseif ( ! $done ) : ?>
        <p>Проверяем опубликованные товары и их включённые вариации. Каталог остаётся без изменений.</p>
        <p>Оставьте вкладку открытой или нажмите «Пауза». Отчёт общий для всех менеджеров магазина.</p>
        <?php endif; ?>
        <?php if ( ! $active && current_user_can( 'manage_options' ) ) : ?>
            <label><input type="checkbox" id="ca-live"> Проверять HTML витрины при запуске</label>
        <?php endif; ?>
        <div class="wssca-actions">
            <button type="button" class="button button-primary" id="ca-go"><?php echo $active ? 'Продолжить' : ( $done ? 'Проверить заново' : 'Начать проверку' ); ?></button>
            <button type="button" class="button" id="ca-pause" hidden>Пауза</button>
            <?php if ( 'idle' !== $s['phase'] ) : ?>
                <button type="button" class="button" id="ca-clear">Удалить отчёт</button>
            <?php endif; ?>
            <?php if ( $done && $export ) : ?>
                <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
                    <input type="hidden" name="action" value="wss_catalog_csv">
                    <input type="hidden" name="token" value="<?php echo esc_attr( $s['token'] ); ?>">
                    <?php wp_nonce_field( 'wss_catalog_csv' ); ?>
                    <?php if ( $seo_tab ) : ?><input type="hidden" name="seo" value="1"><?php endif; ?>
                    <?php if ( $attr_tab ) : ?><input type="hidden" name="attrs" value="1"><?php endif; ?>
                    <?php if ( $content_tab ) : ?><input type="hidden" name="content" value="1"><?php endif; ?>
                    <button class="button"><?php echo esc_html( $caption ); ?></button>
                </form>
            <?php endif; ?>
        </div>
        <p>Один запуск обновляет отчёты «Товары», «SEO», «Характеристики» и «Контент». Проверка HTML добавляет по одному запросу к каждой странице. На больших каталогах сначала проверьте данные без обхода.</p>
        <progress id="ca-progress" aria-label="Ход проверки" hidden></progress>
        <p role="status" aria-atomic="true" id="ca-status"></p>
        <p role="alert" id="ca-error"><?php echo esc_html( $s['error'] ?? '' ); ?></p>
        <noscript>Для запуска проверки включите JavaScript.</noscript>
    </div>
