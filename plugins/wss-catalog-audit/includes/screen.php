<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;
$running = ! empty( $s['job'] );
$done   = 'done' === $s['phase'];
$active = in_array( $s['phase'], [ 'scan', 'images', 'match', 'seo', 'seo_match', 'attributes', 'content', 'history' ], true );
$content_home = add_query_arg( 'ca_content', 1, self::link() );
$attr_home = add_query_arg( 'ca_attrs', 1, self::link() );
$seo_home = add_query_arg( 'ca_seo', 1, self::link() );
[ $home, $export, $caption ] = match ( true ) {
    $content_tab => [ $content_home, ! empty( $s['content']['flagged'] ), 'Скачать отчёт по контенту CSV' ],
    $attr_tab => [ $attr_home, ! empty( $s['attrs']['flagged'] ), 'Скачать замечания по характеристикам CSV' ],
    $seo_tab => [ $seo_home, ! empty( $seo ), 'Скачать весь SEO-отчёт CSV' ],
    default => [ self::link(), ! empty( $s['flagged'] ), 'Скачать все замечания CSV' ],
};
?>
<div class="wrap wssca" id="wssca" data-state="<?php echo esc_attr( wp_json_encode( $s ) ); ?>"
    data-nonce="<?php echo esc_attr( wp_create_nonce( self::SLUG ) ); ?>" data-home="<?php echo esc_url( $home ); ?>">
    <h1>Аудит каталога <small>WSS · <?php echo esc_html( VERSION ); ?></small></h1>
    <nav class="ca-tabs">
        <a href="<?php echo esc_url( add_query_arg( 'ca_setup', 'check', self::link() ) ); ?>">Быстрый старт</a>
        <?php foreach ( [ self::link()=>'Товары', $seo_home=>'SEO', $attr_home=>'Характеристики', $content_home=>'Контент' ] as $href => $label ) : ?>
            <?php if ( $home === $href ) : ?><b><?php echo esc_html( $label ); ?></b>
            <?php else : ?><a href="<?php echo esc_url( $href ); ?>"><?php echo esc_html( $label ); ?></a><?php endif; ?>
        <?php endforeach; ?>
        <a href="<?php echo esc_url( HistoryControl::link() ); ?>">История</a>
    <?php if ( Commerce::allowed() ) : ?><a href="<?php echo esc_url( add_query_arg( 'ca_sales', 1, self::link() ) ); ?>">Приоритеты</a><?php endif; ?>
        <?php if ( current_user_can( 'manage_options' ) ) : ?>
            <a href="<?php echo esc_url( add_query_arg( 'ca_library', 1, self::link() ) ); ?>">Медиатека</a>
        <?php endif; ?>
    </nav>
    <?php $report_first = $done && ! $running && ! $seo_tab && ! $attr_tab && ! $content_tab; ?>
    <?php if ( $report_first ) : ?>
        <p><a href="#ca-settings">Повторная проверка, экспорт и настройки ↓</a></p>
    <?php else : ?>
        <?php require __DIR__ . '/background-screen.php'; ?>
    <?php endif; ?>
    <?php if ( ! $running ) : ?>
    <?php if ( ! $report_first ) { require __DIR__ . '/controls.php'; } ?>
    <?php endif; ?>
    <?php if ( $content_tab && $done ) : ?>
        <?php require __DIR__ . '/content-screen.php'; ?>
    <?php elseif ( $attr_tab && $done ) : ?>
        <?php require __DIR__ . '/attributes-screen.php'; ?>
    <?php elseif ( $seo_tab && $done ) : ?>
        <?php require __DIR__ . '/seo-screen.php'; ?>
    <?php elseif ( $done ) : ?>
        <p class="ca-meta">Весь каталог · <?php echo esc_html( wp_date( 'd.m.Y H:i', $s['finished'] ) ); ?> · Товаров: <?php echo (int) ( $s['seen'] - $s['variations'] ); ?>
          · Вариаций: <?php echo (int) $s['variations']; ?></p>
        <?php if ( $s['seen'] !== $s['total'] ) : ?>
            <p>Количество позиций изменилось в ходе проверки. Для актуального результата повторите аудит.</p>
        <?php endif; ?>
        <?php if ( empty( $s['rating_method'] ) ) : ?><p>Отчёт собран по прежним правилам. Повторите полную проверку для учёта наследования.</p><?php endif; ?>
        <?php require __DIR__ . '/overview.php'; ?>
        <?php if ( isset( $s['content'] ) ) : ?>
            <p><a href="<?php echo esc_url( $content_home ); ?>">Контент · возможные дубли по магазину — <?php echo (int) $s['content']['counts'][1]; ?> карточек</a></p>
        <?php endif; ?>
        <?php if ( isset( $s['attrs'] ) ) : ?>
            <a href="<?php echo esc_url( $attr_home ); ?>">Характеристики · позиций с замечаниями по магазину — <?php echo (int) $s['attrs']['flagged']; ?></a>
        <?php endif; ?>

        <div class="wssca-scroll" tabindex="0" role="region" aria-label="Результаты проверки">
            <table class="widefat striped"><thead><tr><th>ID</th><th>Товар</th><th>Артикул</th><th>Замечания</th></tr></thead><tbody>
            <?php foreach ( array_slice( $rows, 0, 50 ) as $row ) :
                [ $name, $sku, $url ] = self::details( $row ); ?>
                <tr><td><?php echo (int) $row['pid']; ?></td><td>
                    <?php if ( $url ) : ?><a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $name ); ?></a>
                    <?php else : echo esc_html( $name ); endif; ?>
                    <?php if ( $row['parent_id'] ) : ?><br>Вариация товара #<?php echo (int) $row['parent_id']; endif; ?>
                </td><td><?php echo esc_html( $sku ); ?></td><td><?php echo esc_html( implode( ' · ', self::messages( $row ) ) ); ?>
                <?php if ( ! empty( $images[ $row['pid'] ] ) ) : ?>
                    <details class="ca-files" <?php echo $bit >= Images::MISSING ? 'open' : ''; ?>>
                        <summary>Фото · <?php echo count( $images[ $row['pid'] ] ); ?></summary>
                        <?php foreach ( $images[ $row['pid'] ] as $image ) :
                            $aid = (int) $image['aid'];
                            $edit = 'attachment' === get_post_type( $aid ) && current_user_can( 'edit_post', $aid )
                                ? get_edit_post_link( $aid, 'raw' ) : null; ?>
                            <p><?php echo esc_html( self::description( $image ) ); ?>
                            <?php if ( $edit ) : ?><a href="<?php echo esc_url( $edit ); ?>">В медиатеку →</a><?php endif; ?></p>
                        <?php endforeach; ?>
                    </details>
                <?php endif; ?></td></tr>
            <?php endforeach; ?>
            <?php if ( ! $rows ) : ?><tr><td colspan="4">Нет позиций с выбранными замечаниями.</td></tr><?php endif; ?>
            </tbody></table>
        </div>
        <p>
            <?php if ( $after ) : ?><a class="button" href="<?php echo esc_url( $filter( $bit ) ); ?>">К началу</a><?php endif; ?>
            <?php if ( count( $rows ) > 50 ) : ?><a class="button" href="<?php echo esc_url( $filter( $bit, (int) $rows[49]['pid'] ) ); ?>">Следующие 50 →</a><?php endif; ?>
        </p>
    <?php endif; ?>
    <?php if ( $report_first ) : ?>
        <section id="ca-settings">
            <?php require __DIR__ . '/controls.php'; ?>
            <?php require __DIR__ . '/background-screen.php'; ?>
        </section>
    <?php endif; ?>
</div>
