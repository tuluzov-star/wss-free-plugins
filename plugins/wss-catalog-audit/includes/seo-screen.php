<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;
if ( ! $seo ) : ?>
    <p class="ca-box">Для этого отчёта SEO ещё не проверялось. Запустите проверку заново.</p>
    <?php return;
endif;
$checked = $seo['total'] - $seo['unknown'];
$live = $s['seo']['live'];
$seo_url = static fn( int $type, int $problem = 0, int $cursor = 0 ) =>
    add_query_arg( [ 'ca_kind' => $type, 'issue' => $problem, 'after' => $cursor, 'ca_cat' => $category ], $seo_home );
$score = $checked ? str_replace( '.', ',', (string) round( 100 * $seo['clean'] / $checked, 1 ) ) : '—';
?>
<div class="ca-heading">
    <h2><?php echo esc_html( $term ? 'SEO · ' . $term->name : 'SEO всего каталога' ); ?></h2>
    <?php if ( $term ) : ?><a href="<?php echo esc_url( $seo_home ); ?>">Снять фильтр категории ×</a><?php endif; ?>
    <span><?php echo esc_html( wp_date( 'd.m.Y H:i', $s['finished'] ) ); ?></span>
</div>
<nav class="ca-views">
    <?php foreach ( [ -1 => 'Все страницы', 0 => 'Товары', 1 => 'Категории' ] as $type => $label ) : ?>
        <a href="<?php echo esc_url( $seo_url( $type ) ); ?>" <?php echo $kind === $type ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
    <?php endforeach; ?>
</nav>
<section class="ca-box ca-media">
    <div class="ca-heading"><h2><?php echo $live ? 'HTML витрины' : 'Поля и шаблоны'; ?></h2>
        <span><?php echo esc_html( 'conflict' === $s['seo']['provider'] ? 'Одновременно активны два SEO-плагина' : $s['seo']['provider'] ); ?></span></div>
    <div class="ca-sizes">
        <div>Проверено страниц<strong><?php echo (int) $checked; ?></strong>Из <?php echo (int) $seo['total']; ?> в выборке</div>
        <div>С замечаниями<strong><?php echo (int) ( $checked - $seo['clean'] ); ?></strong>Без повторного счёта</div>
        <div>Не проверено<strong><?php echo (int) $seo['unknown']; ?></strong>Исключены из оценки</div>
        <div>Оценка SEO<strong><?php echo esc_html( $score ); ?> / 100</strong>Без замечаний · <?php echo (int) $seo['clean']; ?></div>
    </div>
    <?php if ( 'Rank Math' === $s['seo']['provider'] && function_exists( 'rank_math' ) && ! empty( rank_math()->registration->invalid ) ) : ?>
        <p><strong>Проверьте Rank Math.</strong> Плагин сообщает о проблеме регистрации. Сохранённые поля могут отсутствовать в HTML витрины.</p>
    <?php endif; ?>
    <?php if ( $live ) : ?>
        <p>Проверены исходный HTML, заголовок X-Robots-Tag и базовая структура JSON-LD. Разметка Product проверяется только на товарах. JavaScript не выполняется.</p>
    <?php else : ?>
        <p>Оценка по доступным данным. «Нет Description» означает, что описание не найдено в полях и поддерживаемых шаблонах. Для проверки реальных тегов, canonical и Product включите HTML при следующем запуске.</p>
    <?php endif; ?>
    <p>Длина Title 20–65 и Description 70–170 знаков — ориентиры. Внутренние ссылки считаются только в описаниях. Дубли ищутся по всему каталогу. Запрет индексации и другой canonical могут быть намеренными.</p>
    <?php if ( $s['seo']['seen'] !== $s['seo']['total'] ) : ?><p>Состав каталога изменился во время проверки.</p><?php endif; ?>
    <div class="ca-photo-grid">
        <?php foreach ( $seo['counts'] as $key => $n ) :
            if ( ! $n ) { continue; } ?>
            <a href="<?php echo esc_url( $seo_url( $kind, $key ) . '#ca-seo-list' ); ?>" <?php echo $key === $seo_bit ? 'aria-current="page"' : ''; ?>>
                <?php echo esc_html( SeoPage::RULES[ $key ][0] ); ?><b><?php echo (int) $n; ?></b>
            </a>
        <?php endforeach; ?>
    </div>
</section>
<div class="ca-heading" id="ca-seo-list">
    <h2><?php echo esc_html( $seo_bit ? SeoPage::RULES[ $seo_bit ][0] : 'Страницы каталога' ); ?></h2>
    <?php if ( $seo_bit ) : ?><a href="<?php echo esc_url( $seo_url( $kind ) . '#ca-seo-list' ); ?>">Сбросить замечание ×</a><?php endif; ?>
</div>
<?php if ( $seo_bit ) : ?><p><?php echo esc_html( SeoPage::RULES[ $seo_bit ][1] ); ?></p><?php endif; ?>
<div class="wssca-scroll" tabindex="0" role="region" aria-label="SEO-отчёт">
<table class="widefat striped ca-seo-table"><thead><tr><th>Страница</th><th>Title и Description</th><th>Индексация и ссылки</th><th>Замечания</th></tr></thead><tbody>
<?php foreach ( array_slice( $seo_rows, 0, 50 ) as $item ) :
    $id = (int) $item['oid'];
    $is_cat = (bool) $item['kind'];
    $edit = $is_cat ? get_edit_term_link( $id, 'product_cat', 'product' ) : get_edit_post_link( $id, 'raw' );
    $failed = (bool) ( $item['flags'] & 1048576 );
    $notes = Seo::messages( $item ); ?>
    <tr>
        <td><?php echo $is_cat ? 'Категория' : 'Товар'; ?> #<?php echo $id; ?>
            <p><strong><?php echo esc_html( $item['name'] ?: 'Без названия' ); ?></strong></p>
            <?php if ( $edit ) : ?><a href="<?php echo esc_url( $edit ); ?>">Изменить</a><?php endif; ?>
            <?php if ( $item['url'] ) : ?><p><a href="<?php echo esc_url( $item['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $item['url'] ); ?></a></p><?php endif; ?>
        </td>
        <?php if ( $failed ) : ?><td colspan="2"><?php echo esc_html( $item['source'] ); ?></td>
        <?php else : ?>
            <td><?php foreach ( [ 'title' => 'Title', 'descr' => 'Description' ] as $column => $text ) : ?>
                <p><b><?php echo esc_html( $text ); ?> · <?php echo (int) SeoPage::length( (string) $item[ $column ] ); ?></b><br><?php echo esc_html( $item[ $column ] ?: '—' ); ?></p>
            <?php endforeach; ?></td>
            <td><?php echo ( $item['flags'] & 512 ) ? 'Noindex' : 'Запрет не найден'; ?>
                <p>Canonical<br><?php echo esc_html( $item['canonical'] ?: ( $live ? 'Не найден' : 'Не переопределён' ) ); ?></p>
                <p>Внутренних ссылок · <?php echo (int) $item['links']; ?></p>
                <?php if ( $live && ! $is_cat ) : ?><p>Product · <?php echo ( $item['flags'] & 65536 ) ? 'не найден' : ( ( $item['flags'] & 131072 ) ? 'неполный' : 'найден' ); ?></p><?php endif; ?>
            </td>
        <?php endif; ?>
        <td><?php foreach ( $notes as $note ) : ?><p><?php echo esc_html( $note ); ?></p><?php endforeach; ?>
            <?php if ( ! $notes ) : ?>Без замечаний<?php endif; ?>
        </td>
    </tr>
<?php endforeach; ?>
<?php if ( ! $seo_rows ) : ?><tr><td colspan="4">Нет страниц для выбранного фильтра.</td></tr><?php endif; ?>
</tbody></table>
</div>
<p><?php if ( $after ) : ?><a class="button" href="<?php echo esc_url( $seo_url( $kind, $seo_bit ) . '#ca-seo-list' ); ?>">К началу</a><?php endif; ?>
<?php if ( count( $seo_rows ) > 50 ) : ?><a class="button" href="<?php echo esc_url( $seo_url( $kind, $seo_bit, (int) $seo_rows[49]['rid'] ) . '#ca-seo-list' ); ?>">Следующие 50 →</a><?php endif; ?></p>
