<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;
if ( ! isset( $s['storage'] ) ) : ?>
    <p class="ca-box">Этот отчёт создан без проверки файлов. Для аудита изображений запустите новую проверку.</p>
    <?php return;
endif;
$disk = $s['storage'];
$potential = $disk['copies'] + $disk['saving'];
$percent = $disk['volume'] ? round( 100 * $potential / $disk['volume'], 1 ) : 0;
?>
<section class="ca-box ca-media" id="ca-photos">
    <div class="ca-heading"><h2>Изображения · весь каталог</h2>
        <span>Проверено вложений · <?php echo esc_html( $num( $s['checked'] ) ); ?></span>
    </div>
    <div class="ca-sizes">
        <div>Локальные файлы<strong><?php echo esc_html( size_format( $disk['volume'], 2 ) ); ?></strong>
            Файлов · <?php echo esc_html( $num( $disk['files'] ) ); ?></div>
        <div>Идентичные копии<strong><?php echo esc_html( size_format( $disk['copies'], 2 ) ); ?></strong>
            Копий · <?php echo esc_html( $num( $disk['duplicates'] ) ); ?></div>
        <div>Уменьшение размера<strong><?php echo esc_html( size_format( $disk['saving'], 2 ) ); ?></strong>Цель · 500 КиБ на файл</div>
        <div>Потенциальная экономия<strong><?php echo esc_html( size_format( $potential, 2 ) ); ?></strong>
            <?php echo esc_html( str_replace( '.', ',', (string) $percent ) ); ?>% учтённого объёма</div>
    </div>
    <?php if ( $disk['unknown'] ) : ?>
        <p>Вложений вне расчёта · <?php echo (int) $disk['unknown']; ?>. Проверьте доступность файлов и внешнее хранилище.</p>
    <?php endif; ?>
    <details><summary>Как рассчитана экономия</summary>
        <p>Считаем локальные файлы, назначенные товарам и вариациям. Миниатюры, резервные оригиналы и файлы на CDN в расчёт не входят. Один путь учитывается один раз. Для отдельных файлов с одинаковым SHA-256 оставляем в расчёте один экземпляр, затем считаем превышение 500 КиБ у JPEG, PNG, WebP и AVIF.</p>
        <p>Это сценарий. Сжатие не выполнялось. Сохранение качества, возможность замены ссылок и фактическую экономию нужно проверить отдельно. При сохранении оригиналов место может не освободиться. Файлы больше 32 МиБ не сравниваем по содержимому.</p>
    </details>
    <h3><?php echo $term ? esc_html( 'Фото в категории «' . $term->name . '»' ) : 'Замечания по изображениям'; ?></h3>
    <div class="ca-photo-grid">
        <?php foreach ( $counts as $key => $value ) :
            if ( $key < Images::MISSING && 32 !== $key ) {
                continue;
            } ?>
            <a href="<?php echo esc_url( $filter( $key ) ); ?>" <?php echo $bit === $key ? 'aria-current="page"' : ''; ?>>
                <?php echo esc_html( $labels[ $key ] ); ?><b><?php echo esc_html( $num( $value ) ); ?></b>
            </a>
        <?php endforeach; ?>
    </div>
    <p>Числа показывают позиции с замечаниями. Одна позиция может включать несколько фото. Для просмотра вложений выберите замечание.</p>
</section>
