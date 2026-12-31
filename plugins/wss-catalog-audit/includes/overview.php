<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;
$total = $summary['total'];

$levels = $summary['levels'];
$counts = $summary['counts'];
$num = static fn( $n ) => number_format( $n, 0, ',', ' ' );
?>
<div class="ca-heading" id="ca-overview">
    <h2><?php echo $term ? esc_html( $term->name ) : 'Весь каталог'; ?></h2>
    <?php if ( $term ) : ?><a href="<?php echo esc_url( self::link() ); ?>">Снять фильтр категории ×</a><?php endif; ?>
</div>
<section class="ca-over">
    <div class="ca-score">
        <div><h2>Без ошибок и предупреждений</h2>
            <?php foreach ( $segments as $title => $part ) : ?>
                <p><strong><?php echo esc_html( $title ); ?> · <?php echo $part['total'] ? esc_html( number_format_i18n( $part['score'], 1 ) . '%' ) : 'нет данных'; ?></strong><br>
                <?php if ( $part['total'] ) : ?>
                    <?php echo (int) $part['ready']; ?> из <?php echo (int) $part['total']; ?> · ошибки <?php echo (int) $part['levels'][0]; ?> · предупреждения <?php echo (int) $part['levels'][1]; ?>
                <?php endif; ?></p>
            <?php endforeach; ?>
            <p>Рекомендации не снижают эти две оценки. SEO показано отдельно.</p>
        </div>
    </div>
    <div class="ca-box">
        <div class="ca-heading"><h2>Приоритеты</h2><a href="<?php echo esc_url( $filter( 0 ) ); ?>">Все замечания · <?php echo esc_html( $num( $summary['flagged'] ) ); ?> ↓</a></div>
        <div class="ca-stack" aria-hidden="true">
        <?php foreach ( $levels as $i => $value ) : ?>
            <span class="ca-l<?php echo (int) $i; ?>" style="flex:<?php echo (int) $value; ?>"></span>
        <?php endforeach; ?>
        </div>
        <div class="ca-legend">
        <?php foreach ( Dashboard::LEVELS as $i => $label ) : ?>
            <div><i class="ca-l<?php echo (int) $i; ?>"></i><?php echo esc_html( $label ); ?><b><?php echo esc_html( $num( $levels[ $i ] ) ); ?></b></div>
        <?php endforeach; ?>
        </div>
        <p>Учитывается самое серьёзное замечание по каждой позиции. Отсутствие артикула и общий снимок цвета — рекомендации.</p>
    </div>
</section>
<?php if ( $summary['next'] ) : ?>
    <h2>С чего начать</h2>
    <div class="ca-next">
    <?php foreach ( $summary['next'] as $key ) :
        [ $priority, $tip ] = Dashboard::ACTIONS[ $key ]; ?>
        <a class="ca-box" href="<?php echo esc_url( $filter( $key ) ); ?>">
            <span><i class="ca-l<?php echo (int) $priority; ?>"></i><?php echo esc_html( Dashboard::LEVELS[ $priority ] ); ?></span>
            <strong><?php echo esc_html( $labels[ $key ] ); ?> · <?php echo esc_html( $num( $counts[ $key ] ) ); ?> →</strong>
            <p><?php echo esc_html( $tip ); ?></p>
        </a>
    <?php endforeach; ?>
    </div>
<?php elseif ( $total ) : ?><p class="ca-box">Все позиции в выборке прошли проверку без замечаний.</p><?php endif; ?>
<div class="ca-metrics">
    <?php foreach ( $scores as $i => [ $name, $good, $den, $value ] ) :
        $dest = [ '#ca-rules', '#ca-photos', add_query_arg( 'ca_cat', $category, $seo_home ), '#ca-rules' ][ $i ]; ?>
        <a class="ca-box ca-metric" href="<?php echo esc_url( $dest ); ?>">
            <h2><?php echo esc_html( $name ); ?></h2>
            <strong><?php echo null === $value ? '—' : esc_html( str_replace( '.', ',', (string) $value ) ); ?><small> / 100</small></strong>
            <span class="ca-scale"><span style="width:<?php echo esc_attr( (string) ( $value ?? 0 ) ); ?>%"></span></span>
            <span><?php echo $den ? esc_html( $num( $good ) . ' из ' . $num( $den ) . ' прошли проверки раздела' ) : 'Нет данных'; ?></span>
        </a>
    <?php endforeach; ?>
</div>
<details class="ca-explain"><summary>Как рассчитаны показатели</summary>
    <p>Верхние оценки показывают долю позиций без критических ошибок и предупреждений. Ниже приведена доля прошедших все проверки соответствующего раздела, включая рекомендации по контенту и фото. Контент охватывает названия, описания и атрибуты товаров. Изображения оцениваются по карточкам товаров. В техническую проверку входят дубли собственных артикулов, цены, наличие вариаций и ошибки чтения товаров и вариаций.</p>
    <p>SEO учитывает проверенные страницы товаров и категорий. Непроверенные страницы исключены. В режиме без HTML результат предварительный. Вариации не имеют отдельной оценки SEO.</p>
</details>
<?php if ( ! $seo ) : ?><p>Чтобы получить SEO-оценку, запустите аудит заново.</p>
<?php elseif ( $seo['unknown'] ) : ?><p>Не удалось проверить страниц SEO · <?php echo (int) $seo['unknown']; ?>. Подробнее на вкладке SEO.</p><?php endif; ?>
<?php require __DIR__ . '/media.php'; ?>
<div class="ca-columns">
    <section class="ca-box" id="ca-rules">
        <h2>Замечания по типам</h2>
        <p>Число позиций в выборке. У одной позиции может быть несколько замечаний.</p>
        <?php foreach ( $counts as $key => $value ) : if ( $key >= Images::MISSING ) { continue; } ?>
            <a class="ca-rule" href="<?php echo esc_url( $filter( $key ) ); ?>" <?php echo $key === $bit ? 'aria-current="page"' : ''; ?>>
                <span><?php echo esc_html( $labels[ $key ] ); ?></span>
                <meter min="0" max="<?php echo max( 1, (int) $total ); ?>" value="<?php echo (int) $value; ?>" aria-label="<?php echo esc_attr( $labels[ $key ] ); ?>"></meter>
                <b><?php echo esc_html( $num( $value ) ); ?></b>
            </a>
        <?php endforeach; ?>
    </section>
    <section class="ca-box" id="ca-categories">
        <h2>Категории всего каталога</h2>
        <p>С замечаниями / всего. Выберите категорию для пересчёта сводки.</p>
        <?php foreach ( array_slice( $categories, 0, 6 ) as $item ) :
            $id = (int) $item['term_id']; ?>
            <a class="ca-term" href="<?php echo esc_url( self::link( 0, 0, $id, $offset ) . '#ca-overview' ); ?>" <?php echo $id === $category ? 'aria-current="page"' : ''; ?>>
                <span><?php echo esc_html( $item['name'] ); ?></span>
                <b><?php echo esc_html( $num( $item['flagged'] ) . ' / ' . $num( $item['n'] ) ); ?></b>
                <meter min="0" max="<?php echo (int) $item['n']; ?>" value="<?php echo (int) $item['flagged']; ?>" aria-label="<?php echo esc_attr( $item['name'] ); ?>"></meter>
            </a>
        <?php endforeach; ?>
        <?php if ( ! $categories ) : ?><p>На этой странице нет категорий.</p><?php endif; ?>
        <div class="ca-heading">
            <?php if ( $offset ) : ?><a href="<?php echo esc_url( self::link( $bit, $after, $category, max( 0, $offset - 6 ) ) . '#ca-categories' ); ?>">← Назад</a><?php endif; ?>
            <?php if ( count( $categories ) > 6 ) : ?><a href="<?php echo esc_url( self::link( $bit, $after, $category, $offset + 6 ) . '#ca-categories' ); ?>">Ещё категории →</a><?php endif; ?>
        </div>
        <p>Учитываем текущие прямые связи. Вариации наследуют категории товара. Позиция может входить в несколько категорий.</p>
    </section>
</div>
<div class="ca-heading" id="ca-results">
    <h2><?php echo esc_html( ( $term ? $term->name . ' · ' : '' ) . ( $labels[ $bit ] ?? 'Все позиции с замечаниями' ) . ' · ' . $num( $counts[ $bit ] ?? $summary['flagged'] ) ); ?></h2>
    <?php if ( $bit ) : ?><a href="<?php echo esc_url( $filter( 0 ) ); ?>">Все замечания ×</a><?php endif; ?>
    <a href="#ca-overview">К сводке ↑</a>
</div>
<?php if ( $bit ) : ?><p><?php echo esc_html( Dashboard::ACTIONS[ $bit ][1] ); ?></p><?php endif; ?>
<p>Названия и артикулы показаны на момент просмотра. CSV включает весь отчёт независимо от фильтров.</p>
