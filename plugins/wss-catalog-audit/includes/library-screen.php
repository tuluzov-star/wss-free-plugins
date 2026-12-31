<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;
$done = 'done' === $s['phase'];
$active = in_array( $s['phase'], [ 'library', 'links' ], true );
$params = $s['settings'] ?? Library::DEFAULTS;
$home = add_query_arg( 'ca_library', 1, self::link() );
$link = static fn( $key, $start = 0 ) => add_query_arg( [ 'ca_view' => $key, 'ca_from' => $start ], $home ) . '#ca-files';
$size = static fn( $n ) => size_format( (int) $n, 2 ) ?: '0 Б';
$kinds = [ 'Основной файл', 'Резервный файл', 'Миниатюра', 'Старый размер' ];
?>
<div class="wrap wssca" id="wssca" data-mode="library" data-state="<?php echo esc_attr( wp_json_encode( $s ) ); ?>"
    data-nonce="<?php echo esc_attr( wp_create_nonce( self::SLUG ) ); ?>" data-home="<?php echo esc_url( $home ); ?>">
    <h1>Аудит каталога <small>WSS · <?php echo esc_html( VERSION ); ?></small></h1>
    <nav class="ca-tabs"><a href="<?php echo esc_url( self::link() ); ?>">Товары</a><a href="<?php echo esc_url( add_query_arg( 'ca_seo', 1, self::link() ) ); ?>">SEO</a><a href="<?php echo esc_url( add_query_arg( 'ca_attrs', 1, self::link() ) ); ?>">Характеристики</a><a href="<?php echo esc_url( add_query_arg( 'ca_content', 1, self::link() ) ); ?>">Контент</a><?php if ( Commerce::allowed() ) : ?><a href="<?php echo esc_url( add_query_arg( 'ca_sales', 1, self::link() ) ); ?>">Приоритеты</a><?php endif; ?><b>Медиатека</b></nav>
    <section class="wssca-panel">
        <h2>Проверка медиатеки</h2>
        <div class="wssca-actions">
            <button type="button" class="button button-primary" id="ca-go"><?php echo $active ? 'Продолжить' : ( $done ? 'Проверить заново' : 'Начать проверку' ); ?></button>
            <button type="button" class="button" id="ca-pause" hidden>Пауза</button>
            <?php if ( 'idle' !== $s['phase'] ) : ?><button type="button" class="button" id="ca-clear">Удалить отчёт</button><?php endif; ?>
        </div>
        <form id="ca-settings">
            <fieldset id="ca-params" <?php disabled( $active ); ?>>
                <label><input id="ca-trial" type="checkbox" <?php checked( $params['trial'] ); ?>> Пробное сжатие в WebP</label>
                <?php foreach ( [ 'kib' => [ 'Проба от, КиБ', 1, 12288 ], 'quality' => [ 'Качество WebP', 40, 95 ], 'pixels' => [ 'Мин. сторона, px', 100, 8000 ] ] as $key => [ $label, $min, $max ] ) : ?>
                    <label><?php echo esc_html( $label ); ?>
                        <input id="ca-<?php echo esc_attr( $key ); ?>" type="number" required min="<?php echo (int) $min; ?>" max="<?php echo (int) $max; ?>" value="<?php echo (int) $params[ $key ]; ?>">
                    </label>
                <?php endforeach; ?>
            </fieldset>
        </form>
        <p>Параметры применяются при следующем запуске. JPEG и PNG обрабатываются в памяти. Оригиналы и записи WordPress сохраняются. Оставьте вкладку открытой или продолжите позже.</p>
        <?php if ( ! Trial::supported() ) : ?><p>На сервере недоступна GD с поддержкой WebP. Инвентаризация возможна без проб и поиска сходства.</p><?php endif; ?>
        <progress id="ca-progress" aria-label="Ход проверки" hidden></progress>
        <p role="status" id="ca-status"></p><p role="alert" id="ca-error"></p>
        <noscript>Для запуска проверки включите JavaScript.</noscript>
    </section>
    <?php if ( $done ) :
        $d = $s['summary'];
        $pct = $d['source'] ? round( 100 * $d['saving'] / $d['source'], 1 ) : 0;
        $parts = [ 'active' => 'Основные', 'thumbs' => 'Миниатюры', 'backup' => 'Резервные', 'obsolete' => 'Старые размеры' ];
        ?>
        <p><?php echo esc_html( wp_date( 'd.m.Y H:i', $s['finished'] ) ); ?> · Вложений проверено <?php echo (int) $s['seen']; ?> · Локальных файлов <?php echo (int) $d['files']; ?></p>
        <section class="ca-box ca-media">
            <div class="ca-heading"><h2>Распределение места</h2><strong><?php echo esc_html( $size( $d['volume'] ) ); ?></strong></div>
            <div class="ca-stack" aria-hidden="true">
                <?php foreach ( array_keys( $parts ) as $i => $key ) : ?>
                    <span class="ca-l<?php echo 3 - $i; ?>" style="flex:<?php echo (int) $d[ $key ]; ?>"></span>
                <?php endforeach; ?>
            </div>
            <div class="ca-legend">
                <?php $i = 3; foreach ( $parts as $key => $label ) : ?>
                    <div><i class="ca-l<?php echo (int) $i--; ?>"></i><?php echo esc_html( $label ); ?><b><?php echo esc_html( $size( $d[ $key ] ) ); ?></b></div>
                <?php endforeach; ?>
            </div>
            <p>По данным вложений WordPress. Повторные ссылки на один файл учтены один раз. Внешние хранилища и файлы вне метаданных не включены.</p>
        </section>
        <section class="ca-box ca-media">
            <div class="ca-heading"><h2>Результаты пробного сжатия</h2>
                <span><?php echo $params['trial'] ? 'WebP · качество ' . (int) $params['quality'] . ' · от ' . (int) $params['kib'] . ' КиБ' : 'Отключено'; ?></span></div>
            <?php if ( $d['tested'] ) : ?>
                <div class="ca-sizes">
                    <div>Проверено файлов<strong><?php echo (int) $d['tested']; ?></strong>Уменьшились · <?php echo (int) $d['smaller']; ?></div>
                    <div>Исходный объём<strong><?php echo esc_html( $size( $d['source'] ) ); ?></strong>Только участники пробы</div>
                    <div>После отбора<strong><?php echo esc_html( $size( $d['source'] - $d['saving'] ) ); ?></strong>Выбран меньший файл</div>
                    <div>Возможная экономия<strong><?php echo esc_html( $size( $d['saving'] ) ); ?></strong><?php echo esc_html( str_replace( '.', ',', (string) $pct ) ); ?>% объёма пробы</div>
                </div>
                <p>Объём всех проб WebP — <?php echo esc_html( $size( $d['output_bytes'] ) ); ?>. Для расчёта выбрана меньшая версия каждого файла. На диске освобождено 0 байт. Качество и цветопередачу нужно оценивать отдельно.</p>
            <?php else : ?><p>Замеров нет. Причины указаны в фильтре «Без пробы».</p><?php endif; ?>
            <details><summary>Что проверялось</summary><p>До 12 МиБ, 8 мегапикселей и 10 000 px на сторону при достаточной памяти. Порог короткой стороны — <?php echo (int) $params['pixels']; ?> px. Сравнение градиентов, пропорций и цвета даёт кандидатов на сходство. Указан один из ранее найденных примеров. Точные совпадения исключены из поиска похожих пар.</p></details>
        </section>
        <div id="ca-files" class="ca-heading"><h2>Файлы по убыванию размера</h2><span><?php echo esc_html( Library::FILTERS[ $view ] ); ?></span></div>
        <nav class="ca-views">
            <?php foreach ( Library::FILTERS as $key => $label ) : ?>
                <a href="<?php echo esc_url( $link( $key ) ); ?>" <?php echo $view === $key ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
            <?php endforeach; ?>
        </nav>
        <?php if ( ! empty( $s['long_posts'] ) ) : ?><p>Встречены длинные записи. Для каждой проверены первые 262 144 символа.</p><?php endif; ?>
        <p>Проверьте кандидатов вручную. Учитываются родитель вложения, обложки, стандартные галереи WooCommerce, изображения категорий и ссылки в содержимом записей. Тема, конструктор или внешний сайт могут использовать другие связи. Старые размеры могут по-прежнему отображаться на сайте.</p>
        <div class="wssca-scroll" tabindex="0" role="region" aria-label="Файлы медиатеки">
            <table class="widefat striped"><thead><tr><th>Вложение</th><th>Файл</th><th>Размер</th><th>Проба WebP</th><th>Результат</th></tr></thead><tbody>
            <?php foreach ( array_slice( $rows, 0, 50 ) as $row ) :
                $aid = (int) $row['aid'];
                $edit = current_user_can( 'edit_post', $aid ) ? get_edit_post_link( $aid, 'raw' ) : null;
                $diff = (int) $row['bytes'] - (int) $row['encoded']; ?>
                <tr><td><?php if ( $edit ) : ?><a href="<?php echo esc_url( $edit ); ?>">#<?php echo $aid; ?></a><?php else : ?>#<?php echo $aid; endif; ?>
                    <br><?php echo esc_html( $kinds[ $row['kind'] ] ); ?></td>
                    <td><?php echo esc_html( $row['filename'] ?: '—' ); ?>
                        <?php if ( $row['w'] ) : ?><br><?php echo (int) $row['w']; ?> × <?php echo (int) $row['h']; ?> px<?php endif; ?></td>
                    <td><?php echo 'missing' === $row['reason'] ? '—' : esc_html( $size( $row['bytes'] ) ); ?></td>
                    <td><?php echo $row['encoded'] ? esc_html( $size( $row['encoded'] ) ) : '—'; ?></td>
                    <td><?php echo esc_html( $row['encoded'] ? ( $diff > 0 ? 'Экономия ' . $size( $diff ) : 'Оставить исходник' ) : Trial::REASONS[ $row['reason'] ] ); ?>
                    <?php if ( $row['peer'] ) :
                        $peer = (int) $row['peer'];
                        $url = current_user_can( 'edit_post', $peer ) ? get_edit_post_link( $peer, 'raw' ) : null; ?>
                        <br>Похоже на <?php if ( $url ) : ?><a href="<?php echo esc_url( $url ); ?>">#<?php echo $peer; ?></a><?php else : ?>#<?php echo $peer; endif; ?>
                    <?php endif; ?></td></tr>
            <?php endforeach; ?>
            <?php if ( ! $rows ) : ?><tr><td colspan="5">Нет файлов для выбранного фильтра.</td></tr><?php endif; ?>
            </tbody></table>
        </div>
        <p><?php if ( $offset ) : ?><a class="button" href="<?php echo esc_url( $link( $view, max( 0, $offset - 50 ) ) ); ?>">← Назад</a><?php endif; ?>
        <?php if ( count( $rows ) > 50 ) : ?><a class="button" href="<?php echo esc_url( $link( $view, $offset + 50 ) ); ?>">Следующие 50 →</a><?php endif; ?></p>
    <?php endif; ?>
</div>
