<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;
$ready = 'done' === $catalog['phase'] && isset( $catalog['content'] );
$done = 'done' === $s['phase'];
$stale = isset( $s['source'] ) && $s['source'] !== $catalog['token'];
$active = ! $stale && in_array( $s['phase'], [ 'sales', 'priorities' ], true );
$home = add_query_arg( 'ca_sales', 1, self::link() );
$link = static fn( int $level, int $from = 0 ) => add_query_arg( [ 'tier'=>$level, 'ca_from'=>$from ], $home ) . '#ca-queue';
$money = static function ( $value, $snapshot ) {
    $scale = 10 ** $snapshot['digits'];
    return number_format( $value / $scale, $value % $scale ? $snapshot['digits'] : 0, ',', ' ' )
        . ' ' . ( 'RUB' === $snapshot['currency'] ? '₽' : $snapshot['currency'] );
};
$hours = static fn( $min ) => intdiv( $min, 60 ) . ' ч ' . ( $min % 60 ) . ' мин';
$client = array_intersect_key( $s, array_flip( [ 'phase','token','checked','total','order_total','seen' ] ) );
if ( $stale && ! $done ) {
    $client['phase'] = 'idle';
}
?>
<div class="wrap wssca" id="wssca" data-mode="commerce" data-state="<?php echo esc_attr( wp_json_encode( $client ) ); ?>"
    data-nonce="<?php echo esc_attr( wp_create_nonce( self::SLUG ) ); ?>" data-home="<?php echo esc_url( $home ); ?>">
    <h1>Аудит каталога <small>WSS · <?php echo esc_html( VERSION ); ?></small></h1>
    <nav class="ca-tabs">
        <a href="<?php echo esc_url( self::link() ); ?>">Товары</a>
        <?php foreach ( [ 'ca_seo'=>'SEO', 'ca_attrs'=>'Характеристики', 'ca_content'=>'Контент' ] as $key => $label ) : ?>
            <a href="<?php echo esc_url( add_query_arg( $key, 1, self::link() ) ); ?>"><?php echo esc_html( $label ); ?></a>
        <?php endforeach; ?>
        <b>Приоритеты</b>
        <?php if ( current_user_can( 'manage_options' ) ) : ?>
            <a href="<?php echo esc_url( add_query_arg( 'ca_library', 1, self::link() ) ); ?>">Медиатека</a>
        <?php endif; ?>
    </nav>
    <section class="wssca-panel">
        <h2>Коммерческий аудит</h2>
        <div class="wssca-actions">
            <label>Период <select id="ca-days">
                <?php foreach ( [30,90,365] as $days ) : ?>
                    <option value="<?php echo (int) $days; ?>" <?php selected( $s['days'] ?? 90, $days ); ?>><?php echo (int) $days; ?> дней</option>
                <?php endforeach; ?>
            </select></label>
            <button type="button" class="button button-primary" id="ca-go" <?php echo $ready ? '' : 'hidden'; ?>><?php echo $active ? 'Продолжить' : 'Рассчитать приоритеты'; ?></button>
            <button type="button" class="button" id="ca-pause" hidden>Пауза</button>
            <?php if ( $done ) : ?>
                <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
                    <input type="hidden" name="action" value="wss_catalog_csv">
                    <input type="hidden" name="sales" value="1">
                    <input type="hidden" name="token" value="<?php echo esc_attr( $s['token'] ); ?>">
                    <?php wp_nonce_field( 'wss_catalog_csv' ); ?>
                    <button class="button">Скачать все позиции CSV</button>
                </form>
            <?php endif; ?>
            <?php if ( 'idle' !== $s['phase'] ) : ?><button type="button" class="button" id="ca-clear">Удалить отчёт и историю</button><?php endif; ?>
        </div>
        <?php if ( $stale ) : ?><p><strong>Исходный аудит изменился. Для актуальной очереди выполните новый расчёт.</strong></p><?php endif; ?>
        <?php if ( ! $ready ) : ?>
            <p>Сначала завершите <a href="<?php echo esc_url( self::link() ); ?>">проверку каталога</a> версии 0.60.0 или новее.</p>
        <?php else : ?>
            <p>Аудит каталога от <?php echo esc_html( wp_date( 'd.m.Y H:i', $catalog['finished'] ) ); ?>. Оставьте вкладку открытой до завершения расчёта. Изменения в товары и заказы не вносятся.</p>
        <?php endif; ?>
        <progress id="ca-progress" aria-label="Ход расчёта" hidden></progress>
        <p role="status" id="ca-status"></p><p role="alert" id="ca-error"></p>
    </section>
    <?php if ( $done ) :
        $counts = $s['counts'];
        $queued = $counts[1] + $counts[2] + $counts[3];
        $share = $s['money'] ? number_format_i18n( 100 * $s['urgent_money'] / $s['money'], 1 ) . '%' : 'нет продаж';
        ?>
        <h2>Продажи за <?php echo (int) $s['days']; ?> дней · <?php echo esc_html( wp_date( 'd.m.Y H:i', $s['from'] ) . ' — ' . wp_date( 'd.m.Y H:i', $s['to'] ) ); ?></h2>
        <div class="ca-metrics">
            <?php foreach ( [
                [ 'Выручка карточек', $money( $s['money'], $s ), 'Продано единиц — ' . $s['units'] ],
                [ 'В первую очередь', $counts[1], 'Карточек в очереди — ' . $queued ],
                [ 'Доля первой очереди', $share, 'Выручка — ' . $money( $s['urgent_money'], $s ) ],
                [ 'Оценка работы', $hours( $s['minutes'] ), 'По доступным товарам' ],
            ] as [ $label, $value, $hint ] ) : ?>
                <div class="ca-metric ca-box"><b><?php echo esc_html( $label ); ?></b><strong><?php echo esc_html( $value ); ?></strong><small><?php echo esc_html( $hint ); ?></small></div>
            <?php endforeach; ?>
        </div>
        <p>Учтено заказов магазина — <?php echo (int) $s['orders']; ?>. В сумме только строки проверенных товаров после скидок и построчных возвратов, без налогов и доставки. Доля отражает прошлые продажи.</p>
        <?php if ( $s['foreign'] ) : ?><p>Пропущено заказов в других валютах — <?php echo (int) $s['foreign']; ?>.</p><?php endif; ?>
        <?php if ( $s['unallocated'] ) : ?><p><strong>Есть возвраты без разбивки по строкам — <?php echo (int) $s['unallocated']; ?>. Выручка может быть завышена.</strong></p><?php endif; ?>
        <section class="ca-box" id="ca-queue">
            <h2>Очередь исправлений</h2>
            <div class="wssca-actions">
                <?php foreach ( [ 0=>'В работе' ] + Priority::LEVELS as $key => $label ) : ?>
                    <a class="button <?php echo $key === $tier ? 'button-primary' : ''; ?>" href="<?php echo esc_url( $link( $key ) ); ?>"><?php echo esc_html( $label ); ?> · <?php echo (int) ( $counts[ $key ] ?? $queued ); ?></a>
                <?php endforeach; ?>
            </div>
            <details><summary>Как рассчитаны баллы и время</summary>
                <p>Срочность самой важной задачи даёт 55, 30 или 12 баллов. Добавляем до 30 за выручку и до 15 за количество. Каждый показатель делим на максимум в каталоге и извлекаем квадратный корень. От 55 баллов — сначала, от 30 — в план. Товары без остатка отложены, доступные под заказ участвуют.</p>
                <p>В расчёте заказы, созданные за период и сейчас в статусе «Обработка» или «Выполнен». Продажи вариаций относятся к родителю. Время ориентировочное — 5 минут на базовую проверку или SEO, 10 на сверку полей или вариантов, 15 на текст. При нескольких замечаниях одного типа показываем первое действие.</p>
            </details>
            <?php if ( ! $rows ) : ?><p>В этом списке карточек нет.</p><?php endif; ?>
            <?php foreach ( array_slice( $rows, 0, 50 ) as $row ) :
                $target = get_edit_post_link( $row->pid, 'raw' );
                $tasks = explode( ' | ', $row->actions );
                ?>
                <article class="ca-job">
                    <div><b class="ca-grade ca-grade-<?php echo (int) $row->tier; ?>"><?php echo (int) $row->score; ?> · <?php echo esc_html( Priority::LEVELS[ $row->tier ] ); ?></b></div>
                    <div><?php if ( $target ) : ?><a href="<?php echo esc_url( $target ); ?>"><?php endif; ?>
                        <strong><?php echo esc_html( $row->name ?: 'Без названия' ); ?></strong>
                        <?php if ( $target ) : ?></a><?php endif; ?>
                        <p>#<?php echo (int) $row->pid; ?> · <?php echo esc_html( $row->sku ); ?></p>
                        <p><?php echo esc_html( Priority::STOCK[ $row->stock ] ?? $row->stock ); ?><?php echo null !== $row->quantity ? ' · ' . esc_html( $row->quantity ) : ''; ?></p>
                    </div>
                    <div><strong><?php echo esc_html( $money( $row->amount, $s ) ); ?></strong><p>Продано · <?php echo esc_html( (float) $row->units ); ?></p></div>
                    <div><?php echo esc_html( array_shift( $tasks ) ); ?>
                        <?php if ( $tasks ) : ?><details><summary>Другие действия · <?php echo count( $tasks ); ?></summary>
                            <ul><?php foreach ( $tasks as $task ) : ?><li><?php echo esc_html( $task ); ?></li><?php endforeach; ?></ul></details><?php endif; ?>
                        <?php if ( $row->score ) : ?><p><?php echo esc_html( $row->reason ); ?></p><?php endif; ?>
                    </div>
                    <strong>≈ <?php echo (int) $row->minutes; ?> мин</strong>
                </article>
            <?php endforeach; ?>
            <?php if ( $offset ) : ?><a href="<?php echo esc_url( $link( $tier, max( 0, $offset-50 ) ) ); ?>">← Назад</a><?php endif; ?>
            <?php if ( count( $rows ) > 50 ) : ?><a href="<?php echo esc_url( $link( $tier, $offset+50 ) ); ?>">Следующие 50 →</a><?php endif; ?>
        </section>
    <?php endif; ?>
    <?php if ( $s['history'] ) : ?>
        <h2>История расчётов</h2>
        <div class="wssca-scroll"><table class="widefat striped"><thead><tr><th>Расчёт</th><th>Аудит каталога</th><th>Дней</th><th>Карточки</th><th>Выручка</th><th>Сначала</th><th>В очереди</th><th>Время</th></tr></thead><tbody>
            <?php foreach ( $s['history'] as $entry ) : ?>
            <tr><td><?php echo esc_html( wp_date( 'd.m.Y H:i', $entry['finished'] ) ); ?></td><td><?php echo esc_html( wp_date( 'd.m.Y H:i', $entry['audit_date'] ) ); ?></td>
            <td><?php echo (int) $entry['days']; ?></td><td><?php echo (int) $entry['checked']; ?></td><td><?php echo esc_html( $money( $entry['money'], $entry ) ); ?></td>
            <td><?php echo (int) $entry['counts'][1]; ?></td><td><?php echo (int) array_sum( array_slice( $entry['counts'], 0, 3 ) ); ?></td><td><?php echo esc_html( $hours( $entry['minutes'] ) ); ?></td></tr>
            <?php endforeach; ?>
        </tbody></table></div>
    <?php endif; ?>
</div>
