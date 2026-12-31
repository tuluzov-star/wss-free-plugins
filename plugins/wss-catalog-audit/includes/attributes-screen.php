<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;
if ( ! isset( $s['attrs'] ) ) {
    echo '<p>Чтобы получить профили категорий, запустите новую проверку.</p>';
    return;
}
$url = static fn( int $cid, int $bit = 0, int $cursor = 0, int $start = 0 ) =>
    add_query_arg( [ 'ca_cat'=>$cid, 'issue'=>$bit, 'after'=>$cursor, 'ca_offset'=>$start ], $attr_home );
$stats = $s['attrs'];
?>
<section class="wssca-panel ca-profiles">
    <h2>Стандарты заполнения <?php echo $term ? ' · ' . esc_html( $term->name ) : ''; ?></h2>
    <p>Профиль строится по товарам, напрямую привязанным к категории. Вариации проверяются отдельно. Доля показывает, у скольких товаров заполнено поле.</p>
    <?php if ( $category || $offset ) : ?><a href="<?php echo esc_url( $attr_home ); ?>">Все категории</a><?php endif; ?>
    <?php if ( ! $profiles ) : ?><p>Нет данных для расчёта.</p><?php endif; ?>
    <?php foreach ( array_slice( $profiles, 0, 6, true ) as $cid => $profile ) :
        $rule = $profile['rule'];
        $typical = [];
        $rare = [];
        $fields = $profile['fields'];
        uasort( $fields, static fn( $a, $b ) => $b['n'] <=> $a['n'] );
        foreach ( $fields as $key => $field ) {
            $line = $field['label'] . ' ' . $field['n'] . '/' . $profile['n'];
            if ( isset( $rule['ignore'][ $key ] ) ) {
                continue;
            }
            if ( Characteristics::typical( $profile, $field['n'] ) ) {
                $typical[] = $line;
            } else {
                $rare[] = $line;
            }
        }
        ?>
        <article class="ca-profile">
            <div><strong><a href="<?php echo esc_url( $url( $cid ) ); ?>"><?php echo esc_html( $profile['name'] ); ?></a></strong>
                <p><?php echo (int) $profile['n']; ?> шт. · порог <?php echo (int) $rule['share']; ?>% · минимум <?php echo (int) $rule['minimum']; ?> шт.</p>
            </div>
            <div>
                <?php foreach ( $typical as $line ) : ?><span><?php echo esc_html( $line ); ?></span><?php endforeach; ?>
                <?php if ( ! $typical ) : ?><?php echo $profile['n'] < $rule['minimum'] ? 'Недостаточно товаров для вывода' : 'Нет типовых полей'; ?><?php endif; ?>
                <?php if ( $rule['required'] ) : ?><p>Обязательные · <?php echo esc_html( implode( ', ', $rule['required'] ) ); ?></p><?php endif; ?>
                <?php if ( $rule['ignore'] ) : ?><p>Исключены · <?php echo esc_html( implode( ', ', $rule['ignore'] ) ); ?></p><?php endif; ?>
                <?php if ( $rare ) : ?><details><summary>Другие поля (<?php echo count( $rare ); ?>)</summary><?php echo esc_html( implode( ' · ', $rare ) ); ?></details><?php endif; ?>
            </div>
        </article>
    <?php endforeach; ?>
    <?php if ( count( $profiles ) > 6 ) : ?><a href="<?php echo esc_url( $url( 0, 0, 0, $offset + 6 ) ); ?>">Следующие категории →</a><?php endif; ?>
    <?php if ( current_user_can( 'manage_options' ) && $category ) :
        $config = get_option( Profiles::OPTION, [] )[ $category ] ?? Profiles::DEFAULTS;
        if ( $config !== ( $profiles[ $category ]['rule'] ?? null ) ) : ?>
            <p><strong>Правила изменены. Запустите проверку заново для пересчёта.</strong></p>
        <?php endif; ?>
        <details><summary>Настроить правила категории</summary>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'wss_ca_rules' ); ?>
                <input type="hidden" name="action" value="wss_ca_rules">
                <input type="hidden" name="cid" value="<?php echo (int) $category; ?>">
                <p><label>Минимум товаров <input type="number" min="2" max="100000" required name="minimum" value="<?php echo (int) $config['minimum']; ?>"></label>
                <label>Доля, % <input type="number" min="50" max="100" required name="share" value="<?php echo (int) $config['share']; ?>"></label></p>
                <p>Укажите названия через точку с запятой. Обязательные поля проверяются даже в малой выборке. Для сброса очистите списки и установите 10 и 90%.</p>
                <?php foreach ( [ 'required'=>'Обязательные поля', 'ignore'=>'Исключить из автостандарта' ] as $key => $text ) : ?>
                    <p><label><?php echo esc_html( $text ); ?><input class="widefat" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( implode( '; ', $config[ $key ] ) ); ?>"></label></p>
                <?php endforeach; ?>
                <button class="button">Сохранить для следующего запуска</button>
            </form>
        </details>
    <?php elseif ( current_user_can( 'manage_options' ) ) : ?><p>Выберите категорию для настройки правил.</p><?php endif; ?>
</section>
<section class="wssca-panel" id="ca-findings">
    <h2>Замечания · <?php echo (int) $stats['flagged']; ?> из <?php echo (int) $stats['checked']; ?> позиций по магазину</h2>
    <p>Счётчики по всему магазину. Категория отбирает позиции с учётом текущих связей. В строке приведены все замечания по позиции.</p>
    <div class="wssca-actions">
        <a class="button" href="<?php echo esc_url( $url( $category ) ); ?>#ca-findings">Все</a>
        <?php foreach ( Characteristics::LABELS as $bit => $label ) :
            if ( ! $stats['counts'][ $bit ] ) { continue; } ?>
            <a class="button <?php echo $attr_bit === $bit ? 'button-primary' : ''; ?>" href="<?php echo esc_url( $url( $category, $bit ) ); ?>#ca-findings"><?php echo esc_html( $label ); ?> · <?php echo (int) $stats['counts'][ $bit ]; ?></a>
        <?php endforeach; ?>
    </div>
    <?php if ( ! $attr_rows ) : ?><p>В этой выборке замечаний нет.</p>
    <?php else : ?>
    <div class="wssca-scroll"><table class="widefat striped"><thead><tr><th>Товар или вариация</th><th>Что проверить</th></tr></thead><tbody>
    <?php foreach ( array_slice( $attr_rows, 0, 50 ) as $row ) :
        $edit = get_edit_post_link( $row->parent_id ?: $row->pid, 'raw' ); ?>
        <tr><td><?php if ( $edit ) : ?><a href="<?php echo esc_url( $edit ); ?>"><?php endif; ?>
            #<?php echo (int) $row->pid; ?> · <?php echo esc_html( get_the_title( $row->pid ) ); ?>
            <?php if ( $edit ) : ?></a><?php endif; ?></td><td><?php echo esc_html( $row->details ); ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php if ( count( $attr_rows ) > 50 ) : ?><a href="<?php echo esc_url( $url( $category, $attr_bit, $attr_rows[49]->pid ) ); ?>#ca-findings">Следующие 50 →</a><?php endif; ?>
    <?php endif; ?>
</section>
