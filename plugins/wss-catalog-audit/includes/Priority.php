<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;

final class Priority {
    public const LEVELS = [ 1=>'Сначала', 2=>'В план', 3=>'Позже', 4=>'Нет в наличии', 5=>'Без задач' ];
    public const STOCK = [ 'instock'=>'В наличии', 'onbackorder'=>'Под заказ', 'outofstock'=>'Нет в наличии', 'unknown'=>'Уточнить остаток' ];

    /** Group repeated findings by task rather than charging for each flag. */
    public static function assess( object $row, array $state ): array {
        $base = (int) $row->base;
        $tasks = [];
        $add = static function ( int $severity, int $minutes, string $label ) use ( &$tasks ) {
            $tasks[] = compact( 'severity', 'minutes', 'label' );
        };
        $critical = 1 | 4 | 128 | Rules::FAILED | Images::MISSING | Images::BROKEN;
        foreach ( [ $critical, 2 | 256, 8 | 16 | 512, 64, 32 | ( 8388607 ^ 2047 ) ] as $group ) {
            foreach ( Dashboard::ACTIONS as $bit => [ $level, $action ] ) {
                if ( $base & $group & $bit ) {
                    $add( [ 55, 30, 12 ][ $level ], in_array( $bit, [8,16,512], true ) ? 15 : 5, $action );
                    $base &= ~$group;
                    break;
                }
            }
        }
        if ( $row->child_mask & ~( 2 | Images::COLOR ) ) {
            $add( ( $row->child_mask & $critical ) ? 55 : 20, 10, 'Проверьте вариации в отчёте «Товары», включая #' . $row->example . '.' );
        }
        if ( $row->attrs & 511 ) {
            $add( ( $row->attrs & ( 2 | 128 | 256 ) ) ? 30 : 12, 10, 'Сверьте поля и варианты в отчёте «Характеристики».' );
        }
        if ( $row->copy_mask & ( 1 | 32 | 64 | 128 ) ) {
            $add( 30, 10, 'Сверьте модели, варианты и противоречия во вкладке «Контент».' );
        }
        if ( ( $row->copy_mask & 30 ) && ! ( $row->base & ( 8 | 16 | 512 ) ) ) {
            $add( 12, 15, 'Уточните описание и отличия модели.' );
        }
        if ( $row->seo ) {
            foreach ( [ 512, 1024, 2048, 8192, 1, 2, ...array_keys( SeoPage::RULES ) ] as $bit ) {
                if ( $row->seo & $bit ) {
                    $add( ( $row->seo & 15872 ) ? 30 : 12, 5, SeoPage::RULES[ $bit ][1] );
                    break;
                }
            }
        }
        usort( $tasks, static fn( $a, $b ) => $b['severity'] <=> $a['severity'] );
        $severity = $tasks[0]['severity'] ?? 0;
        $money = $state['max_money'] > 0 ? (int) round( 30 * sqrt( $row->amount / $state['max_money'] ) ) : 0;
        $demand = $state['max_units'] > 0 ? (int) round( 15 * sqrt( $row->units / $state['max_units'] ) ) : 0;
        $score = $tasks ? $severity + $money + $demand : 0;
        $level = match ( true ) {
            ! $tasks => 5,
            'outofstock' === $row->stock => 4,
            $score >= 55 => 1,
            $score >= 30 => 2,
            default => 3,
        };
        return [
            'tier'=>$level, 'score'=>$score, 'minutes'=>array_sum( array_column( $tasks, 'minutes' ) ),
            'actions'=>implode( ' | ', array_column( $tasks, 'label' ) ),
            'reason'=>"Срочность $severity · выручка $money · спрос $demand",
        ];
    }
}
