<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;

final class Trial {
    public const REASONS = [
        'ok' => 'Проба выполнена', 'small' => 'Ниже порога веса', 'codec' => 'Нет GD или WebP',
        'type' => 'Формат вне пробы', 'limit' => 'Ограничение ресурсов', 'animated' => 'Возможная анимация',
        'error' => 'Ошибка чтения или кодирования', 'missing' => 'Недоступно локально',
        'off' => 'Проба отключена', 'child' => 'Дополнительный файл',
    ];

    public static function supported(): bool {
        return function_exists( 'imagewebp' ) && function_exists( 'imagecreatefromstring' )
            && function_exists( 'imagetypes' ) && (bool) ( imagetypes() & IMG_WEBP );
    }

    /** Decode a bounded local image and compare a temporary in-memory WebP with the source. */
    public static function measure( string $file, array $settings ): array {
        $info = @getimagesize( $file );
        if ( ! $info || ! $info[0] || ! $info[1] ) {
            return [ 'reason' => 'error' ];
        }
        [ $width, $height, $type ] = $info;
        $size = filesize( $file );
        $result = [
            'w' => $width, 'h' => $height, 'fmt' => substr( $info['mime'] ?? '', 6, 20 ),
            'low_res' => (int) ( min( $width, $height ) < $settings['pixels'] ),
        ];
        if ( ! in_array( $type, [ IMAGETYPE_PNG, IMAGETYPE_JPEG ], true ) ) {
            return $result + [ 'reason' => 'type' ];
        }
        if ( ! self::supported() ) {
            return $result + [ 'reason' => 'codec' ];
        }
        $limit = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
        $need = $width * $height * 16 + $size * 3 + 16 * MB_IN_BYTES;
        if ( $size > 12 * MB_IN_BYTES || $width * $height > 8000000 || max( $width, $height ) > 10000 ||
            ( $limit > 0 && memory_get_usage( true ) + $need > $limit ) ) {
            return $result + [ 'reason' => 'limit' ];
        }
        $stream = null;
        try {
            $data = @file_get_contents( $file, false, null, 0, 12 * MB_IN_BYTES + 1 );
            if ( ! $data || strlen( $data ) !== $size ) {
                return $result + [ 'reason' => 'error' ];
            }
            if ( IMAGETYPE_PNG === $type && str_contains( $data, 'acTL' ) ) {
                return $result + [ 'reason' => 'animated' ];
            }
            $image = @imagecreatefromstring( $data );
            if ( ! $image || imagesx( $image ) !== $width || imagesy( $image ) !== $height ) {
                return $result + [ 'reason' => 'error' ];
            }
            $result['digest'] = hash( 'sha256', $data );
            unset( $data );
            $result += self::signature( $image );
            if ( ! $settings['trial'] || $size < $settings['kib'] * 1024 ) {
                return $result + [ 'reason' => $settings['trial'] ? 'small' : 'off' ];
            }
            if ( ! imageistruecolor( $image ) ) {
                imagepalettetotruecolor( $image );
            }
            imagealphablending( $image, false );
            imagesavealpha( $image, true );
            $stream = fopen( 'php://memory', 'w+b' );
            if ( ! $stream || ! @imagewebp( $image, $stream, $settings['quality'] ) ) {
                return $result + [ 'reason' => 'error' ];
            }
            unset( $image );
            rewind( $stream );
            $encoded = stream_get_contents( $stream );
            $check = $encoded ? @imagecreatefromstring( $encoded ) : false;
            if ( ! $check || imagesx( $check ) !== $width || imagesy( $check ) !== $height ) {
                return $result + [ 'reason' => 'error' ];
            }
            return $result + [ 'reason' => 'ok', 'encoded' => strlen( $encoded ) ];
        } catch ( \Throwable $e ) {
            return $result + [ 'reason' => 'error' ];
        } finally {
            if ( is_resource( $stream ) ) {
                fclose( $stream );
            }
        }
    }

    /** Horizontal gradient fingerprint, four 16-bit bands and mean RGB. */
    private static function signature( \GdImage $image ): array {
        $mini = imagecreatetruecolor( 9, 8 );
        imagefill( $mini, 0, 0, 0xffffff );
        imagecopyresampled( $mini, $image, 0, 0, 0, 0, 9, 8, imagesx( $image ), imagesy( $image ) );
        $bands = [ 0, 0, 0, 0 ];
        $r = $g = $b = 0;
        for ( $y = 0; $y < 8; $y++ ) {
            $index = intdiv( $y, 2 );
            for ( $x = 0; $x < 9; $x++ ) {
                $rgb = imagecolorat( $mini, $x, $y );
                $r += $red = ( $rgb >> 16 ) & 255;
                $g += $green = ( $rgb >> 8 ) & 255;
                $b += $blue = $rgb & 255;
                $light = 3 * $red + 6 * $green + $blue;
                if ( $x ) {
                    $bands[ $index ] = ( $bands[ $index ] << 1 ) | (int) ( $previous > $light );
                }
                $previous = $light;
            }
        }
        return [
            'band0' => $bands[0], 'band1' => $bands[1], 'band2' => $bands[2], 'band3' => $bands[3],
            'red' => intdiv( $r, 72 ), 'green' => intdiv( $g, 72 ), 'blue' => intdiv( $b, 72 ),
        ];
    }
}
