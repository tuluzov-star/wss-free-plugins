<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;
if ( ! isset( $s['content'] ) ) {
    echo '<p>Чтобы сравнить контент, запустите новую проверку каталога.</p>';
    return;
}
$stats = $s['content'];
$link = static fn( int $bit = 0, int $cursor = 0, string $group = '' ) =>
    add_query_arg( [ 'issue'=>$bit, 'after'=>$cursor, 'family'=>$group ], $content_home ) . '#ca-content';
$edit = static function ( int $id, string $label ) {
    $target = get_edit_post_link( $id, 'raw' );
    if ( $target ) {
        echo '<a href="' . esc_url( $target ) . '">' . esc_html( $label ) . '</a>';
    } else {
        echo esc_html( $label );
    }
};
?>
<section id="ca-content">
    <h2>Контент и дубли товаров</h2>
    <p>Проверено карточек — <?php echo (int) $stats['checked']; ?> · С замечаниями — <?php echo (int) $stats['flagged']; ?> · Без дочерних вариаций · <?php echo esc_html( wp_date( 'd.m.Y H:i', $s['finished'] ) ); ?></p>
    <div class="ca-metrics">
        <?php foreach ( [ 1=>'Возможные дубли', 4=>'Частично похожие тексты', 16=>'Мало информации', 128=>'Кандидаты в вариации' ] as $bit => $label ) : ?>
            <a class="ca-box ca-metric" href="<?php echo esc_url( $link( $bit ) ); ?>">
                <b><?php echo esc_html( $label ); ?></b>
                <strong><?php echo (int) $stats['counts'][ $bit ]; ?> <small>из <?php echo (int) $stats['checked']; ?></small></strong>
                <progress aria-label="<?php echo esc_attr( $label ); ?>" max="<?php echo max( 1, (int) $stats['checked'] ); ?>" value="<?php echo (int) $stats['counts'][ $bit ]; ?>"></progress>
            </a>
        <?php endforeach; ?>
    </div>
    <div class="ca-box">
        <div class="wssca-actions">
            <a class="button <?php echo ! $content_bit ? 'button-primary' : ''; ?>" href="<?php echo esc_url( $link() ); ?>">Все замечания</a>
            <?php foreach ( Content::LABELS as $bit => $label ) :
                if ( ! $stats['counts'][ $bit ] ) { continue; } ?>
                <a class="button <?php echo $content_bit === $bit && ! $family ? 'button-primary' : ''; ?>" href="<?php echo esc_url( $link( $bit ) ); ?>"><?php echo esc_html( $label ); ?> · <?php echo (int) $stats['counts'][ $bit ]; ?></a>
            <?php endforeach; ?>
        </div>
        <?php if ( $family ) : ?><h2>Группа возможных вариаций</h2><a href="<?php echo esc_url( $link( 128 ) ); ?>">← Все кандидаты</a><?php endif; ?>
        <p>Счётчики показывают число карточек по магазину. Для каждого совпадения приведён один пример. Проверьте модель и комплектацию перед объединением.</p>
        <details><summary>Как читать результаты</summary>
            <p>Для дубля нужны похожие названия и дополнительное совпадение по описанию, фото или полям. Проверяем числовые коды и различия общих характеристик. Отдельно ищем простые товары одной категории, отличающиеся цветом или размером.</p>
            <p>Сходство текста считаем по тройкам соседних слов, порог 65%. Для длинных текстов берём первые 256 слов. Полное совпадение проверяем по всему нормализованному описанию. Проценты отражают сходство текста, а не вероятность дубля.</p>
        </details>
        <?php if ( ! $content_rows ) : ?><p>В этой выборке замечаний нет.</p><?php endif; ?>
        <?php foreach ( array_slice( $content_rows, 0, 50 ) as $item ) : ?>
            <article class="ca-review">
                <div><strong><?php $edit( (int) $item->pid, $item->name ?: 'Без названия' ); ?></strong>
                    <p>#<?php echo (int) $item->pid; ?> <?php echo esc_html( $item->sku ); ?></p></div>
                <div>
                <?php foreach ( $item->details as $bit => $finding ) :
                    if ( $content_bit && $content_bit !== $bit ) { continue; } ?>
                    <div class="ca-finding">
                        <b><?php echo esc_html( Content::LABELS[ $bit ] ); ?></b>
                        <span><?php echo esc_html( $finding['message'] ); ?>
                        <?php if ( $finding['id'] ) :
                            $peer = $finding['id'];
                            $name = $content_peers[ $peer ] ?? null;
                            echo ' · ';
                            $edit( $peer, "#$peer " . ( $name ? trim( $name->name . ' ' . $name->sku ) : '' ) );
                        endif; ?>
                        <?php if ( 128 === $bit && ! $family ) : ?>
                            <a class="ca-family" href="<?php echo esc_url( $link( 128, 0, $item->family ) ); ?>">Открыть группу →</a>
                        <?php endif; ?></span>
                    </div>
                <?php endforeach; ?>
                </div>
            </article>
        <?php endforeach; ?>
        <?php if ( count( $content_rows ) > 50 ) : ?>
            <a href="<?php echo esc_url( $link( $content_bit, $content_rows[49]->pid, $family ) ); ?>">Следующие 50 →</a>
        <?php endif; ?>
    </div>
</section>
