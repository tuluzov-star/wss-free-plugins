<?php
namespace WSS\CatalogAudit;

defined( 'ABSPATH' ) || exit;

final class Dashboard {
    public const LEVELS = [ 'Критические ошибки', 'Предупреждения', 'Рекомендации', 'Без замечаний' ];
    // Each rule has one priority, followed by its suggested action.
    public const ACTIONS = [
        Images::MISSING => [ 0, 'Восстановите удалённое вложение или замените ссылку в карточке.' ],
        Images::BROKEN => [ 0, 'Откройте оригинал и проверьте, не повреждён ли файл.' ],
        Images::UNKNOWN => [ 1, 'Проверьте uploads, права, формат и внешнее хранилище. Отсутствие локальной копии допустимо для CDN.' ],
        Images::ALT => [ 2, 'Добавьте краткое описание фото в медиатеке, если оно информативно.' ],
        Images::SMALL => [ 2, 'Проверьте детализацию при увеличении и подберите более крупный исходник.' ],
        Images::LARGE => [ 2, 'Сравните качество и размер оптимизированной копии с исходником.' ],
        Images::FORMAT => [ 2, 'Сравните WebP или AVIF с текущим файлом. Сохраните прозрачность и анимацию.' ],
        Images::GALLERY => [ 2, 'Покажите товар с других ракурсов, если это поможет покупателю.' ],
        Images::COLOR => [ 2, 'Проверьте, соответствует ли общий снимок выбранному цвету.' ],
        Images::SHARED => [ 2, 'Сравните товары по ID. Повторное использование фото может быть намеренным.' ],
        Images::HASH_SKIP => [ 2, 'Для файлов свыше 32 МиБ и при ошибке чтения совпадения содержимого не проверяются.' ],
        Images::COPY => [ 2, 'Перед объединением проверьте все ссылки на вложения и сделайте резервную копию.' ],
        1024 => [ 0, 'Проверьте доступность товара по ID и повторите аудит.' ],
        4    => [ 0, 'Сверьте цену с прайсом. Для вариации задайте её отдельно.' ],
        128  => [ 0, 'Проверьте комбинации атрибутов и включите доступные варианты.' ],
        1    => [ 0, 'Укажите тип товара, модель и отличительную характеристику.' ],
        256  => [ 1, 'Сравните пары по ID и сверьте артикулы с учётной системой.' ],
        32   => [ 1, 'Выберите основное фото для показа в каталоге.' ],
        8    => [ 1, 'Опишите назначение, комплектацию и особенности товара.' ],
        2    => [ 2, 'Заполните артикул, если он нужен для учёта. Общий артикул товара наследуется вариациями.' ],
        512  => [ 2, 'Проверьте совпадение и добавьте отличия конкретной модели.' ],
        64   => [ 2, 'Добавьте характеристики, по которым покупатель выбирает товар.' ],
        16   => [ 2, 'Кратко укажите ключевые преимущества рядом с ценой.' ],
    ];

    public static function scores( array $groups, ?array $seo, bool $photos ): array {
        $totals = $clean = [ 0, 0, 0, 0 ];
        $masks = [ 1 | 8 | 16 | 64 | 512, 32 | ( 8388607 ^ 2047 ), 0, 4 | 128 | 256 | Rules::FAILED ];
        foreach ( $groups as $group ) {
            $mask = (int) $group['mask'];
            foreach ( [ 0, 1, 3 ] as $i ) {
                if ( ( 3 !== $i && ( $mask & Rules::FAILED ) ) || ( 0 === $i && ! empty( $group['variant'] ) )
                    || ( 1 === $i && ( ! $photos || ! empty( $group['variant'] ) ) ) ) {
                    continue;
                }
                $totals[ $i ] += $group['n'];
                if ( ! ( $mask & $masks[ $i ] ) ) {
                    $clean[ $i ] += $group['n'];
                }
            }
        }
        if ( $seo ) {
            $totals[2] = $seo['total'] - $seo['unknown'];
            $clean[2] = $seo['clean'];
        }
        $result = [];
        foreach ( [ 'Контент', 'Изображения', 'SEO', 'Техническое состояние' ] as $i => $label ) {
            $result[] = [ $label, $clean[ $i ], $totals[ $i ], $totals[ $i ] ? round( 100 * $clean[ $i ] / $totals[ $i ], 1 ) : null ];
        }
        return $result;
    }

    public static function summarize( array $groups ): array {
        $levels = [ 0, 0, 0, 0 ];
        $counts = array_fill_keys( array_keys( self::ACTIONS ), 0 );
        foreach ( $groups as $group ) {
            $level = 3;
            foreach ( self::ACTIONS as $bit => [ $priority ] ) {
                if ( (int) $group['mask'] & $bit ) {
                    $counts[ $bit ] += (int) $group['n'];
                    $level = min( $level, $priority );
                }
            }
            $levels[ $level ] += (int) $group['n'];
        }
        $total = array_sum( $levels );
        $ready = $levels[2] + $levels[3];
        $flagged = $total - $levels[3];
        $score = $total ? round( 100 * $ready / $total, 1 ) : null;
        $order = array_keys( $counts );
        usort( $order, static fn( $a, $b ) =>
            ( self::ACTIONS[ $a ][0] <=> self::ACTIONS[ $b ][0] ) ?: ( (int) ( 2 === $a ) <=> (int) ( 2 === $b ) ) ?: ( $counts[ $b ] <=> $counts[ $a ] ) );
        $next = array_slice( array_values( array_filter( $order, static fn( $key ) => $counts[ $key ] ) ), 0, 3 );
        arsort( $counts );
        return compact( 'ready', 'levels', 'counts', 'total', 'flagged', 'score', 'next' );
    }
}
