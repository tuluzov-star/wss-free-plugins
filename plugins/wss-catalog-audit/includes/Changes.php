<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;

final class Changes {
    public const TYPES = [ 'new'=>'Новые', 'back'=>'Повторные', 'fixed'=>'Исправленные',
        'added'=>'Вошли в проверку', 'gone'=>'Выбыли из проверки' ];
    public const PAGE = 40;

    private static function order( array $a, array $b ): int {
        return ( $a[1] <=> $b[1] ) ?: ( $a[0] <=> $b[0] );
    }

    /** Earlier iterators advance only if a finding needs classification. */
    private static function prior( array &$older, array $target, int $column ): int {
        $mask = 0;
        foreach ( $older as $stream ) {
            while ( $stream->valid() && self::order( $stream->current(), $target ) < 0 ) {
                $stream->next();
            }
            if ( $stream->valid() && 0 === self::order( $stream->current(), $target ) ) {
                $mask |= $stream->current()[ $column ];
            }
        }
        return $mask;
    }

    public static function compare( array $reports, int $from, int $to, string $filter = 'all', int $offset = 0, bool $alerts = false ): array {
        if ( $from >= $to || ! isset( $reports[ $from ], $reports[ $to ] ) ) {
            throw new \RuntimeException( 'Выберите две проверки в хронологическом порядке.' );
        }
        $left = History::records( $from, $reports[ $from ] );
        $right = History::records( $to, $reports[ $to ] );
        $older = [];
        foreach ( $reports as $id => $report ) {
            if ( $id < $from ) {
                $older[] = History::records( $id, $report );
            }
        }
        $counts = array_fill_keys( array_keys( self::TYPES ), 0 );
        $rows = [];
        $matched = $critical = 0;
        $urgent = 0;
        foreach ( Dashboard::ACTIONS as $bit => [ $priority ] ) {
            if ( 0 === $priority ) {
                $urgent |= $bit;
            }
        }
        $record = static function ( $row, $type, $message ) use ( &$counts, &$matched, &$rows, $offset, $filter ) {
            ++$counts[ $type ];
            if ( ( 'all' === $filter || $type === $filter ) && ++$matched > $offset && count( $rows ) < self::PAGE ) {
                $rows[] = [ $row[0], $row[1], $type, $message ];
            }
        };
        $domains = [
            2=>[ 'Карточка', Rules::labels(), Rules::FAILED ],
            3=>[ 'SEO', array_map( static fn( $rule ) => $rule[0], SeoPage::RULES ), 1048576 ],
            4=>[ 'Характеристики', Characteristics::LABELS, 512 ],
            5=>[ 'Контент', Content::LABELS, 0 ],
        ];
        while ( $left->valid() || $right->valid() ) {
            $a = $left->current();
            $b = $right->current();
            $order = ! $a ? 1 : ( ! $b ? -1 : self::order( $a, $b ) );
            if ( $order <= 0 ) {
                $left->next();
            }
            if ( $order >= 0 ) {
                $right->next();
                if ( $urgent & $b[2] & ~( $order ? 0 : $a[2] ) ) {
                    ++$critical;
                }
            }
            if ( $alerts || $a === $b ) {
                continue;
            }
            if ( $order ) {
                $record( $order < 0 ? $a : $b, $order < 0 ? 'gone' : 'added', 'Изменился состав каталога' );
                continue;
            }
            foreach ( $domains as $col => [ $name, $labels, $unavailable ] ) {
                $changed = $a[ $col ] ^ $b[ $col ];
                if ( ! $changed ) {
                    continue;
                }
                if ( $unavailable & ( $a[ $col ] | $b[ $col ] ) ) {
                    $changed &= $unavailable;
                }
                $prior = ( $changed & $b[ $col ] ) ? self::prior( $older, $b, $col ) : 0;
                foreach ( $labels as $bit => $label ) {
                    if ( $changed & $bit ) {
                        $type = ( $bit & $a[ $col ] ) ? 'fixed' : ( ( $bit & $prior ) ? 'back' : 'new' );
                        $record( $b, $type, $name . ' · ' . $label );
                    }
                }
            }
        }
        return compact( 'counts', 'critical', 'matched', 'rows' );
    }
}
