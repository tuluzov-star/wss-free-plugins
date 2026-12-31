<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;

final class SeoPage {
    public const RULES = [
        1 => [ 'Нет Title', 'Проверьте шаблон заголовка и название страницы.' ],
        2 => [ 'Нет Description', 'Опишите предложение и отличия страницы.' ],
        4 => [ 'Title короче 20 знаков', 'Добавьте полезное уточнение, если заголовок непонятен.' ],
        8 => [ 'Title длиннее 65 знаков', 'Перенесите главное в начало и уберите повторы.' ],
        16 => [ 'Description короче 70 знаков', 'Добавьте условия покупки или важные характеристики.' ],
        32 => [ 'Description длиннее 170 знаков', 'Сократите второстепенные подробности.' ],
        64 => [ 'Дубли Title', 'Сравните заголовки указанных страниц.' ],
        128 => [ 'Дубли Description', 'Уточните описание для каждой страницы.' ],
        256 => [ 'Дубли названий товаров', 'Проверьте артикулы и добавьте различия моделей.' ],
        512 => [ 'Запрет индексации', 'Проверьте назначение noindex и настройки видимости сайта.' ],
        1024 => [ 'Некорректный canonical', 'Укажите абсолютный HTTP(S) URL без фрагмента и данных входа.' ],
        2048 => [ 'Canonical на другой URL', 'Проверьте, намеренно ли выбрана другая основная страница.' ],
        4096 => [ 'Проверьте адрес', 'Проверьте числовой, пустой, длинный или служебный адрес. При смене настройте редирект.' ],
        8192 => [ 'Переменная в тексте', 'Проверьте подстановку переменных шаблона на витрине.' ],
        16384 => [ 'Нет внутренних ссылок', 'Добавьте уместную ссылку на связанную страницу в описание.' ],
        32768 => [ 'Нет canonical в HTML', 'Проверьте вывод canonical в исходном коде страницы.' ],
        65536 => [ 'Нет Product в JSON-LD', 'Проверьте вывод разметки WooCommerce на странице.' ],
        131072 => [ 'Неполная разметка Product', 'Проверьте name и наличие offers, review, aggregateRating или hasVariant.' ],
        262144 => [ 'Ошибка JSON-LD', 'Проверьте синтаксис блоков application/ld+json.' ],
        524288 => [ 'Несколько метатегов', 'Оставьте один Title, Description и canonical в head.' ],
        1048576 => [ 'Страница не проверена', 'Проверьте доступность страницы, редиректы и поддержку DOM.' ],
        2097152 => [ 'Нет описания категории', 'Проверьте, нужна ли вводная информация о разделе.' ],
        4194304 => [ 'Категория без товаров', 'Проверьте прямые назначения и дочерние категории.' ],
    ];

    public static function provider(): string {
        if ( defined( 'WPSEO_VERSION' ) && defined( 'RANK_MATH_VERSION' ) ) {
            return 'conflict';
        }
        return defined( 'WPSEO_VERSION' ) ? 'Yoast SEO' : ( defined( 'RANK_MATH_VERSION' ) ? 'Rank Math' : 'WordPress' );
    }

    private static function plain( string $value ): string {
        return trim( preg_replace( '/[\s\p{Z}\x{200B}]+/u', ' ', html_entity_decode(
            wp_strip_all_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ?? '' );
    }

    public static function length( string $value ): int {
        return function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : (int) preg_match_all( '/./us', $value );
    }

    private static function key( string $value ): string {
        return '' === $value ? '' : hash( 'sha256', function_exists( 'mb_strtolower' ) ? mb_strtolower( $value ) : strtolower( $value ) );
    }

    private static function meta( $object, bool $term, string $provider, string $name ): array {
        $title = $name;
        $desc = $canonical = '';
        $noindex = false;
        $id = $term ? $object->term_id : $object->ID;
        if ( 'Yoast SEO' === $provider ) {
            $config = get_option( 'wpseo_titles', [] );
            $suffix = $term ? 'tax-product_cat' : 'product';
            $values = $term ? ( get_option( 'wpseo_taxonomy_meta', [] )['product_cat'][ $id ] ?? [] ) : [];
            $read = static fn( $key ) => $term ? ( $values[ 'wpseo_' . $key ] ?? '' )
                : get_post_meta( $id, '_yoast_wpseo_' . $key, true );
            $title = $read( 'title' ) ?: ( $config[ 'title-' . $suffix ] ?? $name );
            $desc = $read( $term ? 'desc' : 'metadesc' ) ?: ( $config[ 'metadesc-' . $suffix ] ?? '' );
            $canonical = $read( 'canonical' );
            $robots = (string) $read( $term ? 'noindex' : 'meta-robots-noindex' );
            $noindex = in_array( $robots, [ '1', 'noindex' ], true ) ||
                ( ! in_array( $robots, [ '2', 'index' ], true ) && ! empty( $config[ 'noindex-' . $suffix ] ) );
            if ( function_exists( 'wpseo_replace_vars' ) ) {
                $title = wpseo_replace_vars( $title, $object );
                $desc = wpseo_replace_vars( $desc, $object );
            }
        } elseif ( 'Rank Math' === $provider ) {
            $prefix = $term ? 'tax_product_cat_' : 'pt_product_';
            $read = static fn( $key ) => get_metadata( $term ? 'term' : 'post', $id, 'rank_math_' . $key, true );
            $opt = static fn( $key ) => \RankMath\Helper::get_settings( 'titles.' . $key );
            $title = $read( 'title' ) ?: ( $opt( $prefix . 'title' ) ?: $name );
            $desc = $read( 'description' ) ?: ( $term ? '' : $object->post_excerpt );
            $desc = $desc ?: ( $opt( $prefix . 'description' ) ?: '' );
            $canonical = $read( 'canonical_url' );
            $robots = $read( 'robots' ) ?: $opt( $opt( $prefix . 'custom_robots' ) ? $prefix . 'robots' : 'robots_global' );
            $noindex = in_array( 'noindex', (array) $robots, true );
            // Rank Math's variable manager is not always initialized in admin AJAX.
            $sep = $opt( 'title_separator' ) ?: '-';
            $excerpt = $term ? $object->description : ( $object->post_excerpt ?: $object->post_content );
            $vars = [
                '%title%' => $name, '%term%' => $name, '%sitename%' => get_bloginfo( 'name' ),
                '%sitedesc%' => get_bloginfo( 'description' ), '%sep%' => $sep, '%separator%' => $sep,
                '%term_description%' => $term ? $object->description : '',
                '%excerpt%' => wp_html_excerpt( strip_shortcodes( $excerpt ), 160 ),
                '%excerpt_only%' => $term ? '' : $object->post_excerpt, '%page%' => '',
            ];
            $title = strtr( (string) $title, $vars );
            $desc = strtr( (string) $desc, $vars );
        }
        return [ (string) $title, (string) $desc, (string) $canonical, $noindex ];
    }

    private static function links( string $body, string $url ): int {
        $tags = new \WP_HTML_Tag_Processor( $body );
        $links = [];
        while ( $tags->next_tag( 'a' ) ) {
            $href = $tags->get_attribute( 'href' );
            if ( ! is_string( $href ) || ! trim( $href ) || str_starts_with( trim( $href ), '#' )
                || preg_match( '~^(?!https?:)[a-z][a-z0-9+.-]*:~i', trim( $href ) ) ) {
                continue;
            }
            $dest = \WP_Http::make_absolute_url( trim( $href ), $url );
            if ( in_array( wp_parse_url( $dest, PHP_URL_SCHEME ), [ 'http','https' ], true )
                && strtolower( (string) wp_parse_url( $dest, PHP_URL_HOST ) ) === strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) )
                && self::normalize( $dest ) !== self::normalize( $url ) ) {
                $links[ self::normalize( $dest ) ] = true;
            }
        }
        return count( $links );
    }

    private static function normalize( string $url ): string {
        $parts = wp_parse_url( $url );
        return strtolower( ( $parts['scheme'] ?? '' ) . '://' . ( $parts['host'] ?? '' ) ) .
            ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) .
            untrailingslashit( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
    }

    public static function inspect( int $id, bool $term, array $state ): array {
        $row = [ 'rid' => 2 * $id + (int) $term, 'oid' => $id, 'kind' => (int) $term ];
        $obj = $term ? get_term( $id, 'product_cat' ) : get_post( $id );
        if ( ! $obj || is_wp_error( $obj ) ) {
            return $row + [ 'flags' => 1048576, 'source' => 'Недоступно' ];
        }
        $name = self::plain( $term ? $obj->name : $obj->post_title );
        $body = $term ? $obj->description : $obj->post_content . ' ' . $obj->post_excerpt;
        $url = $term ? get_term_link( $obj ) : get_permalink( $id );
        if ( ! $url || is_wp_error( $url ) || ( ! $term && '' !== $obj->post_password ) ) {
            return $row + [ 'flags' => 1048576, 'source' => 'Нет адреса или установлен пароль' ];
        }
        $row += [ 'name' => $name, 'url' => $url, 'name_key' => $term ? '' : self::key( $name ) ];
        $source = $state['provider'];
        $flags = 0;
        if ( $state['live'] ) {
            $html = Storefront::read( $url, $term );
            if ( isset( $html['error'] ) ) {
                return $row + [ 'flags' => 1048576, 'source' => $html['error'] ];
            }
            [ $title, $desc, $canonical, $noindex, $flags ] = $html;
            $source = 'HTML';
        } else {
            if ( 'conflict' === $source || $source !== self::provider() ) {
                return $row + [ 'flags' => 1048576, 'source' => 'Конфликт SEO-плагинов' ];
            }
            [ $title, $desc, $canonical, $noindex ] = self::meta( $obj, $term, $source, $name );
            $noindex = $noindex || ! (int) get_option( 'blog_public' );
        }
        $title = self::plain( $title );
        $desc = self::plain( $desc );
        $canonical = trim( html_entity_decode( $canonical, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        $tl = self::length( $title );
        $dl = self::length( $desc );
        $flags |= ! $tl ? 1 : ( $tl < 20 ? 4 : ( $tl > 65 ? 8 : 0 ) );
        $flags |= ! $dl ? 2 : ( $dl < 70 ? 16 : ( $dl > 170 ? 32 : 0 ) );
        $flags |= $noindex ? 512 : 0;
        if ( '' !== $canonical ) {
            $parts = wp_parse_url( $canonical );
            if ( empty( $parts['host'] ) || ! in_array( $parts['scheme'] ?? '', [ 'http', 'https' ], true ) ||
                isset( $parts['user'] ) || isset( $parts['fragment'] ) || preg_match( '/[\s<>]/u', $canonical ) ) {
                $flags |= 1024;
            } elseif ( self::normalize( $canonical ) !== self::normalize( $url ) ) {
                $flags |= 2048;
            }
        } elseif ( $state['live'] ) {
            $flags |= 32768;
        }
        $slug = rawurldecode( $term ? $obj->slug : $obj->post_name );
        if ( ! $slug || self::length( $slug ) > 80 || preg_match( '/^\d+$|[_\s]|--/u', $slug ) ||
            preg_match( '/[?&](p|product|product_cat|post_type)=/', $url ) ) {
            $flags |= 4096;
        }
        $flags |= preg_match( '/%{1,2}[a-z_][a-z0-9_() -]*%{1,2}/i', $title . ' ' . $desc ) ? 8192 : 0;
        $links = self::links( $body, $url );
        $flags |= ! $links ? 16384 : 0;
        $flags |= $term && ! self::plain( $body ) ? 2097152 : 0;
        $flags |= $term && ! $obj->count ? 4194304 : 0;
        return $row + [
            'title' => $title, 'descr' => $desc, 'canonical' => $canonical, 'flags' => $flags,
            'source' => $source, 'links' => $links, 'title_key' => self::key( $title ), 'descr_key' => self::key( $desc ),
        ];
    }
}
