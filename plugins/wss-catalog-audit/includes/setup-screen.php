<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;
$setup_url = static fn( $page ) => add_query_arg( 'ca_setup', $page, self::link() );
$background = Background::available() && current_user_can( 'manage_options' );
?>
<div class="wrap wssca">
    <h1>Быстрый старт <small>WSS Catalog Audit · <?php echo esc_html( 'Free ' . VERSION ); ?></small></h1>
    <nav class="ca-tabs" aria-label="Этапы настройки">
        <?php foreach ( [ 'check'=>'1. Совместимость','demo'=>'2. Пример отчёта','mode'=>'3. Запуск' ] as $key => $title ) : ?>
            <a href="<?php echo esc_url( $setup_url( $key ) ); ?>" <?php if ( $step === $key ) : ?>aria-current="page"<?php endif; ?>><?php echo esc_html( $title ); ?></a>
        <?php endforeach; ?>
        <a href="<?php echo esc_url( self::link() ); ?>">К каталогу</a>
    </nav>
    <?php if ( 'check' === $step ) :
        $checks = [
            'Платформа'=>'WordPress ' . get_bloginfo( 'version' ) . ' · WooCommerce ' . WC_VERSION . ' · PHP ' . PHP_VERSION,
            'Память PHP'=>ini_get( 'memory_limit' ) === '-1' ? 'Без ограничения' : ini_get( 'memory_limit' ),
            'Заказы'=>\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'HPOS' : 'Записи WordPress',
            'SEO'=>SeoPage::provider() === 'conflict' ? 'Активны два SEO-плагина. Проверьте конфигурацию.' : SeoPage::provider(),
            'Пробное сжатие'=>Trial::supported() ? 'GD и WebP доступны' : 'Недоступно. Анализ размеров работает.',
            'Кеш объектов'=>wp_using_ext_object_cache() ? 'Внешний' : 'Стандартный',
            'Фоновая очередь'=> $background ? 'Action Scheduler доступен' : 'Используйте ручную проверку',
            'WP-Cron'=>defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'Отключён. Для очереди проверьте внешний запуск.' : 'Включён. Проверьте выполнение задач.',
        ]; ?>
        <section class="wssca-panel">
            <h2>Что доступно в магазине</h2>
            <table class="widefat striped"><tbody>
                <?php foreach ( $checks as $key => $value ) : ?>
                <tr><th scope="row"><?php echo esc_html( $key ); ?></th><td><?php echo esc_html( $value ); ?></td></tr>
                <?php endforeach; ?>
            </tbody></table>
            <p>Проверка каталога читает данные магазина и сохраняет отчёты в его базе. Для первого запуска оставьте запросы к витрине выключенными.</p>
            <a class="button button-primary" href="<?php echo esc_url( $setup_url( 'demo' ) ); ?>">Посмотреть пример</a>
        </section>
        <?php if ( ! is_multisite() && current_user_can( 'manage_options' ) && current_user_can( 'update_plugins' ) ) : ?>
            <section class="wssca-panel" id="ca-updates">
                <h2>Обновления · <?php echo Updates::enabled() ? 'подключены' : 'отключены'; ?></h2>
                <?php if ( 'saved' === ( $_GET['channel'] ?? '' ) ) : ?><p role="status">Настройки канала сохранены.</p><?php endif; ?>
                <p>После подключения WordPress проверяет публичный список версий WSS на GitHub. Данные каталога не передаются.</p>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wssca-actions">
                    <?php wp_nonce_field( 'wss_ca_channel' ); ?>
                    <input type="hidden" name="action" value="wss_ca_channel">
                    <?php if ( Updates::enabled() ) : ?>
                        <button class="button" name="operation" value="check">Проверить подключение</button>
                        <button class="button" name="operation" value="disable">Отключить на этом сайте</button>
                    <?php else : ?>
                        <button class="button button-primary" name="operation" value="activate">Подключить обновления</button>
                    <?php endif; ?>
                </form>
            </section>
        <?php endif; ?>
    <?php elseif ( 'demo' === $step ) :
        $scores = Dashboard::scores( [
            [ 'mask'=>0, 'n'=>61 ], [ 'mask'=>32, 'n'=>23 ],
            [ 'mask'=>8, 'n'=>12 ], [ 'mask'=>2, 'n'=>4 ],
        ], [ 'total'=>105, 'unknown'=>0, 'clean'=>84 ], true ); ?>
        <p>Демонстрационные данные · 100 вымышленных товаров и 5 категорий. Ваш отчёт не изменяется.</p>
        <div class="ca-metrics">
        <?php foreach ( $scores as [ $label, $clean, $total, $score ] ) : ?>
            <div class="ca-box ca-metric"><h2><?php echo esc_html( $label ); ?></h2>
                <strong><?php echo (int) $score; ?><small> / 100</small></strong>
                <meter min="0" max="100" value="<?php echo (int) $score; ?>"><?php echo (int) $score; ?>%</meter>
                <p><?php echo (int) $clean; ?> из <?php echo (int) $total; ?> без замечаний</p>
            </div>
        <?php endforeach; ?>
        </div>
        <section class="wssca-panel"><h2>С чего начать</h2>
            <p>У 23 товаров нет основной фотографии. Откройте список замечаний, выгрузите CSV и передайте его контент-менеджеру. После исправлений повторите аудит и сравните результаты в истории.</p>
            <a class="button button-primary" href="<?php echo esc_url( $setup_url( 'mode' ) ); ?>">Выбрать способ запуска</a>
        </section>
    <?php else : ?>
        <section class="wssca-panel">
            <h2>Первая проверка</h2>
            <p>Выберите время вне импорта и резервного копирования. Ссылки ниже только откроют нужный раздел. Запуск подтверждается на странице каталога.</p>
            <p><a class="button button-primary" href="<?php echo esc_url( self::link() . '#ca-go' ); ?>">В открытой вкладке</a> Оставьте страницу открытой до завершения проверки.</p>
            <?php if ( $background ) : ?>
            <p><a class="button" href="<?php echo esc_url( self::link() . '#ca-background' ); ?>">В фоне</a> Для крупных каталогов. Убедитесь, что планировщик выполняет задачи.</p>
            <?php endif; ?>
            <h2>Возможности Free</h2>
            <p>Доступны аудит, отчёты, фоновые проверки и история. Предпросмотр, запись и откат исправлений входят в Pro.</p>
            <p>Удаление плагина стирает историю и журнал, сохраняя изменения товаров. Для временного отключения используйте деактивацию.</p>
        </section>
    <?php endif; ?>
</div>
