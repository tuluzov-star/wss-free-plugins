<?php
namespace WSS\CatalogAudit;

defined( 'ABSPATH' ) || exit;

final class Rules {
    public const DUP_SKU  = 256;
    public const DUP_TEXT = 512;
    public const FAILED   = 1024;

    public static function labels(): array {
        return [
            1    => 'Нет названия',
            2    => 'Артикул не указан',
            4    => 'Нет цены',
            8    => 'Нет описания',
            16   => 'Нет краткого описания',
            32   => 'Нет основного изображения',
            64   => 'Нет атрибутов',
            128  => 'Нет опубликованных вариаций',
            256  => 'Одинаковый артикул',
            512  => 'Одинаковое описание',
            Images::MISSING => 'Вложение отсутствует',
            Images::BROKEN => 'Не читается заголовок фото',
            Images::UNKNOWN => 'Нет доступного локального файла',
            Images::ALT => 'Пустой ALT',
            Images::SMALL => 'Короткая сторона меньше 800 px',
            Images::LARGE => 'Файл больше 500 КиБ',
            Images::FORMAT => 'Стоит проверить формат',
            Images::GALLERY => 'Нет дополнительных фото',
            Images::COLOR => 'Проверьте общий снимок для выбранного цвета',
            Images::SHARED => 'Одно фото у разных товаров',
            Images::HASH_SKIP => 'Сравнение файла пропущено',
            Images::COPY => 'Идентичные копии на диске',
            1024 => 'Не удалось прочитать',
        ];
    }

    private static function plain( string $html ): string {
        $text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        return trim( preg_replace( '/[\s\p{Z}\x{200B}\x{FEFF}]+/u', ' ', $text ) ?? $text );
    }

    private static function digest( string $value ): string {
        if ( '' === $value ) {
            return '';
        }
        $value = function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
        return hash( 'sha256', $value );
    }

    /** Returns the issue mask and two comparison keys. Never calls product setters. */
    public static function inspect( \WC_Product $product, bool $has_variations ): array {
        $sku  = trim( (string) $product->get_sku( 'edit' ) );
        // Only independent SKUs participate in duplicate matching.
        $inherited = '' === $sku && $product->is_type( 'variation' ) && '' !== trim( (string) $product->get_sku() );
        $mask = '' === $sku && ! $inherited ? 2 : 0;
        $body = '';
        if ( $product->is_type( [ 'simple', 'variation', 'external' ] )
            && '' === (string) $product->get_price( 'edit' ) ) {
            $mask |= 4;
        }
        if ( ! $product->is_type( 'variation' ) ) {
            $body = self::plain( $product->get_description( 'edit' ) );
            $mask |= '' === self::plain( $product->get_name( 'edit' ) ) ? 1 : 0;
            $mask |= '' === $body ? 8 : 0;
            $mask |= '' === self::plain( $product->get_short_description( 'edit' ) ) ? 16 : 0;
            $mask |= ! $product->get_image_id( 'edit' ) ? 32 : 0;
            $mask |= ! $product->get_attributes( 'edit' ) ? 64 : 0;
            $mask |= $product->is_type( 'variable' ) && ! $has_variations ? 128 : 0;
        }
        return [ $mask, self::digest( $sku ), self::digest( $body ) ];
    }
}
