<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;


/** Check the public Free manifest only after explicit administrator consent. */
final class Updates {
    private const FREE = 'https://raw.githubusercontent.com/tuluzov-star/wss-free-plugins/main/';
    private const OPTION = 'wss_ca_update_channel';
    public const PRODUCT = 'wss_catalog_audit_free';

    public static function register(): void {
        add_filter( 'site_transient_update_plugins', [ self::class, 'clean' ] );
        add_filter( 'pre_set_site_transient_update_plugins', [ self::class, 'clean' ] );
        add_action( 'upgrader_process_complete', [ self::class, 'completed' ], 20, 2 );
        add_action( 'admin_post_wss_ca_channel', [ self::class, 'post' ] );
        add_filter( 'update_plugins_website-support.ru', [ self::class, 'offer' ], 10, 3 );
        add_filter( 'upgrader_pre_download', [ self::class, 'download' ], 10, 4 );
    }

    public static function clean( $updates ) {
        $file = plugin_basename( FILE );
        $row = $updates->response[ $file ] ?? null;
        if ( null === $row ) {
            return $updates;
        }
        $entry = (array) $row;
        $version = $entry['new_version'] ?? '';
        // Both editions use one basename. Never install a stale offer from the previous edition.
        if ( ! is_string( $version ) || ! preg_match( '/^\d+\.\d+\.\d+$/D', $version )
            || version_compare( VERSION, $version, '>=' ) || ! self::enabled()
            || self::marker( $version ) !== ( $entry['package'] ?? '' ) ) {
            unset( $updates->response[ $file ] );
        }
        return $updates;
    }

    public static function completed( $runner, $context ): void {
        if ( 'plugin' !== ( $context['type'] ?? '' ) || 'update' !== ( $context['action'] ?? '' ) ) {
            return;
        }
        $files = (array) ( $context['plugins'] ?? [] );
        $files[] = $context['plugin'] ?? '';
        if ( in_array( plugin_basename( FILE ), $files, true ) ) {
            delete_site_transient( 'update_plugins' );
        }
    }

    private static function binding(): string {
        return wp_hash( self::PRODUCT . '|' . home_url() . '|' );
    }

    public static function enabled(): bool {
        return ! is_multisite() && self::binding() === get_option( self::OPTION );
    }

    private static function manifest(): array {
        $r = wp_safe_remote_get( self::FREE . 'manifest.json', [
            'timeout'=>8, 'redirection'=>0, 'limit_response_size'=>524288,
        ] );
        if ( is_wp_error( $r ) || 200 !== wp_remote_retrieve_response_code( $r ) ) {
            return [];
        }
        $data = json_decode( wp_remote_retrieve_body( $r ), true, 16 );
        $item = $data['plugins'][ self::PRODUCT ] ?? null;
        $version = $item['version'] ?? null;
        if ( ! is_array( $item ) || 1 !== ( $data['schema_version'] ?? null )
            || 'public_free_plugins' !== ( $data['type'] ?? '' )
            || 'tuluzov-star/wss-free-plugins' !== ( $data['repository'] ?? '' )
            || 'main' !== ( $data['branch'] ?? '' ) || 'free' !== ( $item['type'] ?? '' )
            || 'wss-catalog-audit' !== ( $item['package_dir'] ?? '' )
            || ! is_string( $version ) || ! preg_match( '/^\d+\.\d+\.\d+$/D', $version )
            || "releases/catalog-audit/free/wss-catalog-audit-free-{$version}.zip" !== ( $item['zip_path'] ?? '' ) ) {
            return [];
        }
        return [ 'version'=>$version, 'url'=>self::FREE . $item['zip_path'] ];
    }

    public static function post(): void {
        if ( is_multisite() || ! current_user_can( 'manage_options' ) || ! current_user_can( 'update_plugins' )
            || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
            wp_die( 'Недостаточно прав.', '', [ 'response'=>403 ] );
        }
        check_admin_referer( 'wss_ca_channel' );
        $op = $_POST['operation'] ?? null;
        if ( ! in_array( $op, [ 'activate','check','disable' ], true ) ) {
            wp_die( 'Неизвестная команда.', '', [ 'response'=>400 ] );
        }
        if ( 'disable' === $op ) {
            delete_option( self::OPTION );
        } else {
            if ( ! self::manifest() ) {
                wp_die( 'Не удалось прочитать список версий Free. Проверьте подключение к GitHub.', '', [ 'response'=>503 ] );
            }
            update_option( self::OPTION, self::binding(), false );
            if ( ! self::enabled() ) {
                wp_die( 'Не удалось сохранить настройку.', '', [ 'response'=>500 ] );
            }
        }
        delete_site_transient( 'update_plugins' );
        wp_safe_redirect( admin_url( 'admin.php?page=wss-catalog-audit&ca_setup=check&channel=saved' ) );
        exit;
    }

    private static function latest(): array {
        $info = self::manifest();
        return $info && version_compare( $info['version'], VERSION, '>' ) ? $info : [];
    }

    public static function offer( $prior, $headers, $file ) {
        if ( plugin_basename( FILE ) !== $file || $prior || ! self::enabled() ) {
            return $prior;
        }
        $info = self::latest();
        if ( ! $info ) {
            return false;
        }
        return [ 'slug'=>'wss-catalog-audit', 'version'=>$info['version'],
            'url'=>'https://website-support.ru/plugins/wss-catalog-audit/',
            'package'=>self::marker( $info['version'] ) ];
    }

    private static function marker( string $version ): string {
        return 'wss-ca://' . self::PRODUCT . '/' . $version;
    }

    public static function download( $prior, $package, $upgrader, $extra = [] ) {
        if ( false !== $prior || ! is_string( $package ) || ! str_starts_with( $package, 'wss-ca://' ) ) {
            return $prior;
        }
        if ( ( $extra['plugin'] ?? '' ) !== plugin_basename( FILE ) || ! self::enabled() ) {
            return new \WP_Error( 'wss_ca_channel', 'Канал обновлений отключён или редакция изменилась.' );
        }
        $info = self::latest();
        if ( ! $info || $package !== self::marker( $info['version'] ) ) {
            return new \WP_Error( 'wss_ca_version', 'Версия не подтверждена. Обновите список плагинов.' );
        }
        $tmp = wp_tempnam( 'wss-catalog-audit.zip' );
        if ( ! $tmp ) {
            return new \WP_Error( 'wss_ca_tmp', 'Нет доступа к временному каталогу.' );
        }
        $r = wp_safe_remote_get( $info['url'], [ 'stream'=>true, 'filename'=>$tmp, 'redirection'=>0,
            'timeout'=>45, 'limit_response_size'=>32 * MB_IN_BYTES ] );
        $ok = ! is_wp_error( $r ) && 200 === wp_remote_retrieve_response_code( $r );
        if ( ! $ok || "PK\x03\x04" !== file_get_contents( $tmp, false, null, 0, 4 ) ) {
            if ( is_string( $tmp ) && is_file( $tmp ) ) {
                wp_delete_file( $tmp );
            }
            return new \WP_Error( 'wss_ca_zip', 'Сервер не вернул ZIP обновления.' );
        }
        // Validate the unpacked source before WordPress replaces the installed folder.
        add_filter( 'upgrader_source_selection', static function ( $source, $remote, $runner, $context ) use ( $info, $upgrader ) {
            global $wp_filesystem;
            if ( $runner !== $upgrader || ( $context['plugin'] ?? '' ) !== plugin_basename( FILE ) || is_wp_error( $source ) ) {
                return $source;
            }
            $main = trailingslashit( $source ) . 'wss-catalog-audit.php';
            $text = $wp_filesystem->is_file( $main ) ? $wp_filesystem->get_contents( $main ) : false;
            if ( 'wss-catalog-audit' !== basename( $source ) || ! is_string( $text )
                || ! preg_match( '/^ \* Version: ([0-9.]+)\s*$/m', $text, $match )
                || $info['version'] !== $match[1]
                || ! str_contains( $text, 'const PRO = false;' ) ) {
                return new \WP_Error( 'wss_ca_source', 'Версия или редакция ZIP не совпадает с предложением обновления.' );
            }
            return $source;
        }, 20, 4 );
        return $tmp;
    }
}
