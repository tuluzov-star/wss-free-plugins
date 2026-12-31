<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;

final class Characteristics {
    public const LABELS = [
        1 => 'По стандарту категории', 2 => 'По правилу магазина', 4 => 'Дубли характеристик',
        8 => 'Значения', 16 => 'Единицы', 32 => 'Профиль категории', 64 => 'Вес и габариты',
        128 => 'Неполные вариации', 256 => 'Дубли вариаций', 512 => 'Не проверено',
    ];
    private const UNITS = [
        'мм'=>'мм','mm'=>'мм','см'=>'см','cm'=>'см','м'=>'м','m'=>'м','кг'=>'кг','kg'=>'кг',
        'г'=>'г','g'=>'г','мл'=>'мл','ml'=>'мл','л'=>'л','l'=>'л','мг'=>'мг','mg'=>'мг',
    ];

    public static function clean( string $value ): string {
        $value = trim( preg_replace( '/[\s\p{Z}]+/u', ' ', wp_strip_all_tags( $value ) ) );
        return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) :
            strtolower( strtr( $value, array_combine( preg_split( '//u', 'АБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ', -1, PREG_SPLIT_NO_EMPTY ),
                preg_split( '//u', 'абвгдеёжзийклмнопрстуфхцчшщъыьэюя', -1, PREG_SPLIT_NO_EMPTY ) ) ) );
    }

    public static function field( string $name ): array {
        $key = self::clean( $name );
        $unit = '';
        if ( preg_match( '/^(.+?)[ ,(\/]+([а-яa-z]+)\)?$/u', $key, $m ) && isset( self::UNITS[ $m[2] ] ) ) {
            $unit = self::UNITS[ $m[2] ];
            $key = rtrim( $m[1], ', ' );
        }
        return [ $key, $unit ];
    }

    public static function capture( \WC_Product $product, array &$content_values = [] ): array {
        $variant = $product->is_type( 'variation' );
        $data = [
            'cats' => $variant ? [] : array_unique( array_map( 'intval', $product->get_category_ids( 'edit' ) ) ),
            'fields' => [], 'axes' => [], 'choice' => [], 'issues' => [],
        ];
        if ( ! $product->is_virtual() && ( $variant || $product->is_type( 'simple' ) ) ) {
            foreach ( [ 'weight'=>'вес', 'length'=>'длина', 'width'=>'ширина', 'height'=>'высота' ] as $prop => $label ) {
                $v = $product->{"get_$prop"}();
                if ( ! is_numeric( $v ) || (float) $v <= 0 ) {
                    $data['issues'][64][] = $label;
                }
            }
        }
        $seen = [];
        foreach ( $product->get_attributes( 'edit' ) as $code => $attr ) {
            if ( $variant ) {
                $data['choice'][ $code ] = (string) $attr;
                continue;
            }
            if ( ! $attr instanceof \WC_Product_Attribute ) {
                $data['issues'][512][] = $code;
                continue;
            }
            $name = $attr->get_name();
            $global = $attr->is_taxonomy();
            $label = $global ? wc_attribute_label( $name ) : $name;
            [ $key, $unit ] = self::field( $label );
            if ( isset( $seen[ $key ] ) ) {
                $data['issues'][4][] = $label;
            }
            $seen[ $key ] = true;
            $values = [];
            $options = [];
            foreach ( $attr->get_options() as $option ) {
                if ( $global ) {
                    $term = is_numeric( $option ) ? get_term( (int) $option, $name ) : get_term_by( 'name', $option, $name );
                    if ( ! ( $term instanceof \WP_Term ) ) {
                        $data['issues'][8][] = "$label — термин не найден";
                        continue;
                    }
                    $options[] = $term->slug;
                    $option = $term->name;
                } else {
                    $options[] = (string) $option;
                }
                $value = self::clean( (string) $option );
                if ( in_array( $value, [ '', '-', '—', '–', '?', 'n/a', 'null', 'не указано', 'нет данных' ], true ) ) {
                    $data['issues'][8][] = "$label — пусто или заглушка";
                    continue;
                }
                if ( isset( $values[ $value ] ) ) {
                    $data['issues'][4][] = "$label — $value";
                }
                $values[ $value ] = true;
                $content_values[ $key ][ $value ] = true;
                $suffix = preg_match( '/\d\s*([a-zа-я]+)$/u', $value, $m ) ? ( self::UNITS[ $m[1] ] ?? '' ) : '';
                if ( $unit && $suffix && $suffix !== $unit ) {
                    $data['issues'][16][] = "$label — $value";
                }
                $data['fields'][ $key ]['label'] = $unit ? $key : $label;
                $data['fields'][ $key ]['units'][ $suffix ?: $unit ] = true;
            }
            if ( ! $values && ! $attr->get_options() ) {
                $data['issues'][8][] = "$label — нет значений";
            }
            if ( $product->is_type( 'variable' ) && $attr->get_variation() ) {
                $data['axes'][ $code ] = array_values( array_unique( $options ) );
            }
        }
        ksort( $data['choice'] );
        return $data;
    }

    public static function compare( array $data, array $profiles ): array {
        $issues = $data['issues'];
        foreach ( $data['cats'] as $cid ) {
            $p = $profiles[ $cid ];
            $prefix = $p['name'] . ' · ';
            $common = [];
            foreach ( $p['rule']['required'] as $key => $label ) {
                if ( ! isset( $data['fields'][ $key ] ) ) {
                    $issues[2][] = $prefix . $label;
                }
            }
            foreach ( $p['relevant'] as $key => $field ) {
                if ( isset( $p['rule']['ignore'][ $key ] ) ) {
                    continue;
                }
                $actual = $data['fields'][ $key ] ?? null;
                if ( self::typical( $p, $field['n'] ) ) {
                    $common[ $key ] = true;
                    if ( ! $actual && ! isset( $p['rule']['required'][ $key ] ) ) {
                        $issues[1][] = $prefix . $field['label'] . " ({$field['n']}/{$p['n']})";
                    }
                }
                if ( $actual ) {
                    $units = array_filter( array_keys( $field['units'] ), 'strlen' );
                    if ( count( $units ) > 1 && array_filter( array_keys( $actual['units'] ), 'strlen' ) ) {
                        $issues[16][] = $prefix . $field['label'] . ' — ' . implode( ' / ', $units );
                    }
                }
            }
            if ( count( $common ) >= 3 && $data['fields'] && ! array_intersect_key( $common, $data['fields'] ) ) {
                $issues[32][] = $prefix . 'нет совпадений с типовыми полями, проверьте категорию';
            }
        }
        return $issues;
    }

    public static function typical( array $p, int $hits ): bool {
        return $p['n'] >= $p['rule']['minimum'] && $hits * 100 >= $p['rule']['share'] * $p['n'];
    }

    public static function coverage( array $axes, array $children ): array {
        $grid = [ [] ];
        foreach ( $axes as $key => $options ) {
            if ( ! $options || count( $grid ) * count( $options ) > 512 || count( $children ) > 512 ) {
                return [ 512 => [ 'Пустая ось или превышен лимит 512 комбинаций / вариаций' ] ];
            }
            $next = [];
            foreach ( $grid as $row ) {
                foreach ( $options as $option ) {
                    $next[] = $row + [ $key => $option ];
                }
            }
            $grid = $next;
        }
        $total = count( $grid );
        foreach ( $children as $child ) {
            if ( array_diff_key( $axes, $child ) || array_diff_key( $child, $axes ) ) {
                continue;
            }
            $fixed = array_filter( $child, 'strlen' );
            foreach ( $grid as $i => $row ) {
                if ( ! array_diff_assoc( $fixed, $row ) ) {
                    unset( $grid[ $i ] );
                }
            }
        }
        $missing = count( $grid );
        return $missing ? [ 128 => [ "Нет $missing из $total сочетаний, например " . implode( ' × ', reset( $grid ) ) ] ] : [];
    }
}
