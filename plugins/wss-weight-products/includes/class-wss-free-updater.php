<?php
/**
 * Free update adapter for the public WSS manifest. No licensing dependency.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class WSS_WEIGHT_PRODUCTS_Updater {
    private const PRODUCT = 'wss_weight_products_free';
    private const SLUG = 'wss-weight-products';
    private const HOMEPAGE = 'https://website-support.ru/plugins/wss-weight-products/';
    private const ROOT = 'https://raw.githubusercontent.com/tuluzov-star/wss-free-plugins/main/';
    private const ZIP_PREFIX = 'releases/wss-weight-products/free/wss-weight-products-';

    public static function register(): void {
        add_filter( 'update_plugins_website-support.ru', array( __CLASS__, 'check' ), 10, 3 );
    }

    public static function check( $update, array $plugin_data, string $plugin_file ) {
        if ( plugin_basename( WSS_WEIGHT_PRODUCTS_FILE ) !== $plugin_file || false !== $update ) {
            return $update;
        }
        $current = $plugin_data['Version'] ?? WSS_WEIGHT_PRODUCTS_VERSION;
        if ( ! is_string( $current ) || '' === $current ) {
            return false;
        }
        // WordPress owns update scheduling. No site URL, key, or secondary cache.
        $response = wp_safe_remote_get(
            self::ROOT . 'manifest.json',
            array( 'timeout' => 10, 'redirection' => 0, 'limit_response_size' => 262144 )
        );
        if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
            return false;
        }
        $manifest = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $manifest ) || 1 !== ( $manifest['schema_version'] ?? null )
            || 'tuluzov-star/wss-free-plugins' !== ( $manifest['repository'] ?? null )
            || 'tuluzov-star/wss-plugins' !== ( $manifest['source_repository'] ?? null )
            || 'public_free_plugins' !== ( $manifest['type'] ?? null )
            || 'main' !== ( $manifest['branch'] ?? null )
            || ! is_array( $manifest['plugins'] ?? null ) ) {
            return false;
        }
        $product = $manifest['plugins'][ self::PRODUCT ] ?? null;
        if ( ! is_array( $product ) || 'free' !== ( $product['type'] ?? null )
            || self::SLUG !== ( $product['package_dir'] ?? null )
            || 'plugins/' . self::SLUG !== ( $product['source_path'] ?? null ) ) {
            return false;
        }
        $version = $product['version'] ?? null;
        if ( ! is_string( $version ) || ! preg_match( '/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $version )
            || ! version_compare( $version, $current, '>' ) ) {
            return false;
        }
        $path = self::ZIP_PREFIX . $version . '.zip';
        if ( $path !== ( $product['zip_path'] ?? null ) ) {
            return false;
        }
        return array(
            'id'      => self::HOMEPAGE,
            'slug'    => self::SLUG,
            'version' => $version,
            'url'     => self::HOMEPAGE,
            'package' => self::ROOT . $path,
        );
    }
}
