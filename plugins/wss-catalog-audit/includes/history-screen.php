<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;
$ids = array_keys( $reports );
$admin = current_user_can( 'manage_options' );
$options = History::settings();
$from = (int) filter_var( $_GET['from'] ?? ( $ids[1] ?? 0 ), FILTER_VALIDATE_INT );
$to = (int) filter_var( $_GET['to'] ?? ( $ids[0] ?? 0 ), FILTER_VALIDATE_INT );
$filter = in_array( $_GET['change'] ?? '', array_keys( Changes::TYPES ), true ) ? $_GET['change'] : 'all';
$offset = max( 0, (int) filter_var( $_GET['skip'] ?? 0, FILTER_VALIDATE_INT ) );
$base = [ 'from'=>$from, 'to'=>$to ];
$date = static fn( $r ) => wp_date( 'd.m.Y H:i:s', $r['finished'] );
$number = static fn( $n ) => number_format_i18n( $n );
$percentage = static fn( $n ) => null === $n ? '—' : number_format_i18n( $n, 1 ) . '%';
$post = admin_url( 'admin-post.php' );
$nonce = static function ( $op ) {
    echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'wss_ca_history' ) ) . '">';
    echo '<input type="hidden" name="action" value="wss_ca_history"><input type="hidden" name="operation" value="' . esc_attr( $op ) . '">';
};
$diff = null;
$error = '';
if ( count( $reports ) >= 2 ) {
    try {
        $diff = Changes::compare( $reports, $from, $to, $filter, $offset );
    } catch ( \RuntimeException $e ) {
        $error = $e->getMessage();
    }
}
?>
<div class="wrap wssca ca-history">
<h1>Аудит каталога <small>WSS · <?php echo esc_html( VERSION ); ?></small></h1>
<nav class="ca-tabs">
    <?php foreach ( [ ''=>'Товары','ca_seo'=>'SEO','ca_attrs'=>'Характеристики','ca_content'=>'Контент' ] as $key => $title ) : ?>
        <a href="<?php echo esc_url( $key ? add_query_arg( $key, 1, self::link() ) : self::link() ); ?>"><?php echo esc_html( $title ); ?></a>
    <?php endforeach; ?>
    <b>История</b>
    <?php if ( Commerce::allowed() ) : ?><a href="<?php echo esc_url( add_query_arg( 'ca_sales', 1, self::link() ) ); ?>">Приоритеты</a><?php endif; ?>
    <?php if ( $admin ) : ?><a href="<?php echo esc_url( add_query_arg( 'ca_library', 1, self::link() ) ); ?>">Медиатека</a><?php endif; ?>
</nav>
<?php if ( isset( $_GET['saved'] ) ) : ?><p role="status">Изменения сохранены.</p><?php endif; ?>
<div class="ca-heading"><h2>Динамика качества</h2><a href="#ca-archive">Все проверки · <?php echo count( $reports ); ?></a></div>
<?php if ( count( $reports ) < 2 ) : ?>
    <section class="ca-box"><strong><?php echo $reports ? 'Первый снимок сохранён' : 'История пока пуста'; ?></strong>
    <p>Для сравнения нужны две завершённые проверки версии 0.90.0 или новее. <a href="<?php echo esc_url( self::link() ); ?>">Открыть аудит</a></p></section>
<?php else : ?>
    <form class="wssca-panel" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
        <input type="hidden" name="page" value="wss-catalog-audit"><input type="hidden" name="ca_history" value="1">
        <?php foreach ( [ 'from'=>'Было', 'to'=>'Стало' ] as $field => $caption ) : ?>
            <label><?php echo esc_html( $caption ); ?>
            <select name="<?php echo esc_attr( $field ); ?>">
                <?php foreach ( $reports as $id => $r ) : ?>
                    <option value="<?php echo (int) $id; ?>" <?php selected( $base[ $field ], $id ); ?>><?php echo esc_html( $date( $r ) . ' · ' . ( $r['label'] ?: $number( $r['seen'] ) . ' поз.' ) ); ?></option>
                <?php endforeach; ?>
            </select></label>
        <?php endforeach; ?>
        <button class="button button-primary">Сравнить</button>
    </form>
    <?php if ( $error ) : ?><p role="alert"><?php echo esc_html( $error ); ?></p><?php endif; ?>
<?php endif; ?>
<?php if ( $diff ) :
    $a = $reports[ $from ];
    $b = $reports[ $to ];
    if ( $a['live'] !== $b['live'] || $a['provider'] !== $b['provider'] || $a['rules'] !== $b['rules'] ) : ?>
        <p role="alert">Изменились настройки SEO или правила характеристик. Это могло повлиять на результат.</p>
    <?php endif; ?>
    <div class="ca-metrics">
    <?php foreach ( $b['scores'] as $i => [ $title, $clean, $total, $score ] ) :
        $old = $a['scores'][ $i ][3];
        $changed = 3 === $i && ( $a['rating_method'] ?? 1 ) !== ( $b['rating_method'] ?? 1 );
        $delta = $changed || null === $old || null === $score ? null : round( $score - $old, 1 ); ?>
        <div class="ca-box ca-metric">
            <b><?php echo esc_html( $title ); ?></b>
            <strong><?php echo esc_html( $percentage( $score ) ); ?></strong>
            <span class="ca-scale"><span style="width:<?php echo (float) $score; ?>%"></span></span>
            <span>Было <?php echo esc_html( $percentage( $old ) ); ?>
            <?php if ( $changed ) : ?>Методика изменилась, разница не рассчитана.<?php endif; ?>
            <?php if ( null !== $delta ) : ?><b class="<?php echo $delta < 0 ? 'ca-down' : 'ca-up'; ?>"><?php echo esc_html( ( $delta > 0 ? '+' : '' ) . number_format_i18n( $delta, 1 ) . ' п. п.' ); ?></b><?php endif; ?></span>
        </div>
    <?php endforeach; ?>
    </div>
    <div class="ca-heading" id="ca-changes"><h2>Изменения по объектам</h2>
    <b class="<?php echo $diff['critical'] ? 'ca-down' : 'ca-up'; ?>">Позиций с новыми критическими замечаниями · <?php echo (int) $diff['critical']; ?></b></div>
    <nav class="ca-choices">
    <?php foreach ( [ 'all'=>'Все' ] + Changes::TYPES as $key => $title ) : ?>
        <a <?php if ( $filter === $key ) : ?>aria-current="page"<?php endif; ?> href="<?php echo esc_url( HistoryControl::link( $base + [ 'change'=>$key ] ) . '#ca-changes' ); ?>"><?php echo esc_html( $title . ' · ' . $number( $diff['counts'][ $key ] ?? array_sum( $diff['counts'] ) ) ); ?></a>
    <?php endforeach; ?>
    </nav>
    <p>Считаем замечания по коду и ID. Повторные встречались до первой выбранной проверки. Вход и выход из проверки считаем отдельно по объектам. Названия берём из текущего каталога.</p>
    <?php if ( $diff['rows'] ) : ?>
    <div class="wssca-scroll"><table class="widefat striped"><thead><tr><th>Объект</th><th>Изменение</th><th>Причина</th></tr></thead><tbody>
    <?php foreach ( $diff['rows'] as [ $id, $term, $type, $message ] ) :
        $obj = $term ? get_term( $id, 'product_cat' ) : get_post( $id );
        $name = $term ? ( $obj instanceof \WP_Term ? $obj->name : '' ) :
            ( $obj && in_array( $obj->post_type, [ 'product','product_variation' ], true ) && current_user_can( 'read_post', $id ) ? $obj->post_title : '' );
        $edit = $name ? ( $term ? get_edit_term_link( $id, 'product_cat' ) : get_edit_post_link( $id, 'raw' ) ) : '';
        $caption = ( $term ? 'Категория ' : '' ) . "#$id " . $name; ?>
        <tr><td><?php if ( $edit ) : ?><a href="<?php echo esc_url( $edit ); ?>"><?php echo esc_html( $caption ); ?></a><?php else : echo esc_html( $caption ); endif; ?></td>
            <td><b class="ca-<?php echo esc_attr( $type ); ?>"><?php echo esc_html( Changes::TYPES[ $type ] ); ?></b></td><td><?php echo esc_html( $message ); ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php else : ?><p>В выбранной группе нет изменений.</p><?php endif; ?>
    <nav class="ca-heading">
        <?php foreach ( [ -1=>'← Назад', 1=>'Далее →' ] as $dir => $text ) :
            $pos = $offset + $dir * Changes::PAGE;
            if ( $pos >= 0 && $pos < $diff['matched'] ) : ?>
                <a href="<?php echo esc_url( HistoryControl::link( $base + [ 'change'=>$filter, 'skip'=>$pos ] ) . '#ca-changes' ); ?>"><?php echo esc_html( $text ); ?></a>
            <?php endif; endforeach; ?>
    </nav>
<?php endif; ?>
<h2 id="ca-archive">Завершённые проверки</h2>
<p>До <?php echo History::LIMIT; ?> снимков за <?php echo (int) $options['days']; ?> дн. Для контроля обмена отметьте проверки до и после импорта. Метка не подтверждает причину изменений.</p>
<?php if ( $reports ) : ?>
<div class="wssca-scroll"><table class="widefat striped"><thead><tr>
<th>Проверка</th><th>Метка</th><th>Позиций</th><th>Критичные</th><th>Контент</th><th>Фото</th><th>SEO</th><th>Техника</th>
</tr></thead><tbody>
<?php foreach ( $reports as $id => $r ) : ?>
<tr><td><b><?php echo esc_html( $date( $r ) ); ?></b><br><?php echo $r['incremental'] ? 'С учётом изменений' : 'Полная'; ?><?php echo $r['live'] ? ' · HTML' : ''; ?></td>
<td><?php if ( $admin ) : ?>
<form action="<?php echo esc_url( $post ); ?>" method="post">
    <?php $nonce( 'label' ); ?><input type="hidden" name="run" value="<?php echo (int) $id; ?>">
    <input name="label" aria-label="Метка проверки" maxlength="96" placeholder="После обмена 1С" value="<?php echo esc_attr( $r['label'] ); ?>"><button class="button">ОК</button>
</form>
<?php else : echo esc_html( $r['label'] ); endif; ?></td>
<td><?php echo esc_html( $number( $r['seen'] ) ); ?></td><td><?php echo esc_html( $number( $r['critical'] ) ); ?></td>
<?php foreach ( $r['scores'] as $score ) : ?><td><?php echo esc_html( $percentage( $score[3] ) ); ?></td><?php endforeach; ?>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
<?php if ( $admin ) : ?>
<h2>Хранение и уведомления</h2>
<form class="wssca-panel" action="<?php echo esc_url( $post ); ?>" method="post">
    <?php $nonce( 'settings' ); ?>
    <label>Срок хранения <select name="days"><?php foreach ( [ 7,30,90,180,365 ] as $days ) : ?>
        <option value="<?php echo $days; ?>" <?php selected( $options['days'], $days ); ?>><?php echo $days; ?> дн.</option><?php endforeach; ?></select></label>
    <label><input type="checkbox" name="alerts" value="1" <?php checked( $options['alerts'] ); ?>> Письмо администратору сайта</label>
    <label>Снижение от <input type="number" class="small-text" name="drop" min="1" max="100" required value="<?php echo (int) $options['drop']; ?>"> п. п.</label>
    <button class="button button-primary">Сохранить</button>
    <p>Письмо отправляется при новых критических замечаниях или снижении любого индекса относительно предыдущей проверки. При сокращении срока старые снимки удаляются сразу.</p>
</form>
<details class="ca-explain"><summary>Очистить историю</summary>
<form class="wssca-panel" action="<?php echo esc_url( $post ); ?>" method="post">
    <?php $nonce( 'purge' ); ?><label><input type="checkbox" name="confirm" required value="yes"> Удалить все завершённые снимки без возможности восстановления. Текущий отчёт сохранится.</label>
    <button class="button">Удалить снимки</button>
</form></details>
<?php endif; ?>
</div>
