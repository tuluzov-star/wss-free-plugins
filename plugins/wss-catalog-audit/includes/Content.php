<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;

final class Content {
    public const LABELS = [
        1=>'Возможный дубль', 2=>'Совпадение текста', 4=>'Похожий текст', 8=>'Шаблон',
        16=>'Мало информации', 32=>'Название и поля', 64=>'Описание и поля',
        128=>'Возможные вариации', 256=>'Ограничения проверки',
    ];
    private const COLORS = [
        'черный','белый','красный','синий','зеленый','серый','желтый','розовый','бежевый',
        'голубой','фиолетовый','оранжевый','коричневый','black','white','red','blue','green','grey','gray',
    ];

    private static function plain( string $html ): string {
        $text = wp_strip_all_tags( preg_replace( '~</?(?:p|br|div|li|h[1-6]|td)\b[^>]*>~i', ' ', $html ) );
        return str_replace( 'ё', 'е', Characteristics::clean( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
    }

    private static function words( string $text ): array {
        return preg_split( '/[^\p{L}\p{N}]+/u', $text, 0, PREG_SPLIT_NO_EMPTY );
    }

    private static function color( string $token ): string {
        $token = preg_replace( '/(ая|ое|ые)$/u', 'ый', $token );
        return preg_replace( '/^син(яя|ее|ие)$/u', 'синий', $token );
    }

    private static function shingles( array $words ): array {
        $set = [];
        for ( $i = 2; $i < count( $words ); $i++ ) {
            $set[ crc32( $words[ $i-2 ] . ' ' . $words[ $i-1 ] . ' ' . $words[ $i ] ) ] = true;
        }
        return $set;
    }

    private static function conflicts( array $attrs, string $title, string $text ): array {
        $issues = [];
        foreach ( $attrs as $key => $values ) {
            if ( 1 !== count( $values ) || ! in_array( $key, [ 'цвет','color','размер','size','материал','модель','бренд' ], true ) ) {
                continue;
            }
            $expected = $values[0];
            foreach ( [ 32=>$title, 64=>$text ] as $bit => $source ) {
                $actual = '';
                if ( preg_match( '/(?<![\pL\pN])' . $key . '\s*[:=]\s*([\pL\pN_-]+)/u', $source, $m )
                    && preg_match( '/^[\pL\pN_-]+$/u', $expected ) ) {
                    $actual = $m[1];
                }
                if ( in_array( $key, [ 'цвет','color' ], true ) ) {
                    $expected = self::color( $expected );
                    if ( 32 === $bit && '' === $actual ) {
                        $found = array_unique( array_intersect( array_map( [ self::class, 'color' ], self::words( $source ) ), self::COLORS ) );
                        $actual = count( $found ) === 1 ? reset( $found ) : '';
                    }
                    $actual = self::color( $actual );
                    if ( ! in_array( $expected, self::COLORS, true ) || ! in_array( $actual, self::COLORS, true ) ) {
                        continue;
                    }
                }
                if ( '' !== $actual && $actual !== $expected ) {
                    $issues[ $bit ][] = "$key «{$actual}», в характеристиках «{$expected}»";
                }
            }
        }
        return $issues;
    }

    public static function capture( \WC_Product $product, array $attrs ): array {
        $name = $product->get_name( 'edit' );
        $title = self::plain( $name );
        $text = self::plain( $product->get_description( 'edit' ) );
        $short = self::plain( $product->get_short_description( 'edit' ) );
        $words = self::words( $text );
        $n = count( $words );
        $title_words = self::words( $title );
        $axis = [];
        foreach ( $attrs as $key => $values ) {
            $values = array_map( [ self::class, 'plain' ], array_keys( $values ) );
            sort( $values );
            $attrs[ $key ] = $values;
            if ( in_array( $key, [ 'цвет','color','размер','size' ], true ) && count( $values ) === 1 ) {
                $axis[ $key ] = self::color( $values[0] );
            }
        }
        $issues = self::conflicts( $attrs, $title, $text . ' ' . $short );
        $colors = array_values( array_unique( array_intersect( array_map( [ self::class, 'color' ], $title_words ), self::COLORS ) ) );
        sort( $colors );
        $core = array_values( array_diff( array_map( [ self::class, 'color' ], $title_words ), $axis, [ 'размер','цвет','size','color' ] ) );
        $family = count( $core ) >= 2 && $axis && $product->is_type( 'simple' ) ? implode( ' ', $core ) : '';
        $unique = count( array_unique( $words ) );
        if ( $n < 12 || $unique < 8 || $title === $text || $text === $short ) {
            $issues[16][] = $n === 0 ? 'Нет полного описания' : ( $text === $short ? 'Полный и краткий тексты совпадают' :
                ( $title === $text ? 'Описание повторяет название' : "Слов в описании — $n, разных — $unique" ) );
        }
        if ( preg_match( '/\{\{[^}]{1,60}\}\}|%%[\w-]+%%|\[(?:название|артикул|product_name|sku)\]/u', $text, $m ) ) {
            $issues[8][] = 'Незаполненный шаблон ' . $m[0];
        }
        if ( $n >= 20 && $unique / $n < 0.3 ) {
            $issues[8][] = 'Много повторяющихся слов';
        }
        $keys = [];
        if ( $n > 256 ) {
            $issues[256][] = 'Частичное сходство по первым 256 словам';
        }
        $grams = $n >= 12 ? self::shingles( array_slice( $words, 0, 256 ) ) : [];
        foreach ( $grams as $hash => $unused ) {
            $slot = 'band' . ( $hash & 3 );
            $keys[ $slot ] = min( $hash, $keys[ $slot ] ?? PHP_INT_MAX );
        }
        $models = array_values( preg_grep( '/\d/u', $core ) );
        sort( $models );
        sort( $title_words );
        $data = [
            'colors'=>$colors, 'title'=>$title_words, 'models'=>$models, 'grams'=>array_keys( $grams ), 'axis'=>$axis,
            'fields'=>$attrs, 'cats'=>$product->get_category_ids( 'edit' ), 'issues'=>$issues,
            'photo'=>(int) $product->get_image_id( 'edit' ), 'n'=>$n,
        ];
        $digest = static fn( $v ) => '' === $v ? '' : hash( 'sha256', $v );
        return $keys + [
            'name'=>$name, 'sku'=>$product->get_sku( 'edit' ), 'family'=>$digest( $family ),
            'heading'=>$digest( implode( ' ', $title_words ) ), 'body'=>$digest( implode( ' ', $words ) ),
            'payload'=>json_encode( $data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ),
        ];
    }

    private static function dice( array $a, array $b ): int {
        $sum = count( $a ) + count( $b );
        return $sum ? (int) floor( 200 * count( array_intersect_key( $a, $b ) ) / $sum ) : 0;
    }

    public static function compare( object $row, array $peers, bool $limited ): array {
        $a = $row->decoded ??= json_decode( $row->payload, true, 16, JSON_THROW_ON_ERROR );
        $issues = $a['issues'];
        if ( $limited ) {
            $issues[256][] = 'Показана выборка из большой группы совпадений';
        }
        $hits = [];
        $grams = array_flip( $a['grams'] );
        $copies = 0;
        foreach ( $peers as $peer ) {
            $b = $peer->decoded ??= json_decode( $peer->payload, true, 16, JSON_THROW_ON_ERROR );
            $same = '' !== $row->body && $row->body === $peer->body;
            $score = $same ? 100 : self::dice( $grams, array_flip( $b['grams'] ) );
            $title = self::dice( array_flip( $a['title'] ), array_flip( $b['title'] ) );
            $photo = $a['photo'] && $a['photo'] === $b['photo'];
            $diff = [];
            foreach ( array_intersect_key( $a['fields'], $b['fields'] ) as $key => $values ) {
                if ( $values !== $b['fields'][ $key ] ) {
                    $diff[ $key ] = true;
                }
            }
            $axes = array_intersect_key( $diff, $a['axis'], $b['axis'] );
            $variant = $axes && ! array_diff_key( $diff, $axes ) && $row->family && $row->family === $peer->family
                && array_intersect( $a['cats'], $b['cats'] );
            $duplicate = ! $diff && $a['colors'] === $b['colors'] && $a['models'] === $b['models'] && $title >= 80 &&
                ( ( $score >= 80 && min( $a['n'], $b['n'] ) >= 12 ) || $photo ||
                    ( $row->heading === $peer->heading && count( $a['title'] ) >= 2 && count( array_intersect_key( $a['fields'], $b['fields'] ) ) >= 2 ) );
            $matches = [];
            if ( $variant ) {
                $matches[128] = 'Общая модель, различаются ' . implode( ', ', array_keys( $axes ) );
            } elseif ( $duplicate ) {
                $matches[1] = "Название $title%, текст $score%" . ( $photo ? ', общее фото' : '' );
            }
            if ( $same ) {
                ++$copies;
                $matches[2] = 'Тексты совпадают после нормализации';
            } elseif ( $score >= 65 && count( $grams ) >= 8 && count( $b['grams'] ) >= 8 ) {
                $matches[4] = "Сходство по тройкам слов $score%";
            }
            foreach ( $matches as $bit => $message ) {
                $rank = 1 === $bit ? $score + $title : $score;
                if ( ! isset( $hits[ $bit ] ) || $rank > $hits[ $bit ]['rank'] ) {
                    $hits[ $bit ] = [ 'rank'=>$rank, 'id'=>(int) $peer->pid, 'message'=>$message ];
                }
            }
        }
        if ( $copies >= 2 ) {
            $issues[8][] = 'Один текст минимум у трёх товаров';
        }
        return [ $issues, $hits ];
    }
}
