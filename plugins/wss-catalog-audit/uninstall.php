<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
global $wpdb;
delete_option( 'wss_ca_update_channel' );
delete_option( 'wss_ca_license_box' );
delete_option( 'wss_ca_license_status' );
delete_option( 'wss_ca_license_until' );
delete_option( 'wss_ca_photo_snapshot' );
if ( defined( 'WSS_CA_KEEP_DATA' ) && true === WSS_CA_KEEP_DATA ) {
    return;
}
// Only the current site's private scan data. No product or order data.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'wss_catalog_audit' ) );
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'wss_catalog_images' ) );
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'wss_ca_library' ) );
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'wss_ca_seo' ) );
foreach ( [ 'wss_ca_repairs', 'wss_ca_history', 'wss_ca_cache', 'wss_ca_sales', 'wss_ca_content', 'wss_ca_profiles', 'wss_ca_facts' ] as $table ) {
    $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) );
}
delete_option( 'wss_ca_history_options' );
delete_option( 'wss_ca_rules' );
delete_option( 'wss_ca_schedule' );
delete_option( 'wss_ca_load_mode' );
wp_clear_scheduled_hook( 'wss_ca_watch' );
wp_clear_scheduled_hook( 'wss_ca_trim_history' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
    as_unschedule_all_actions( '', [], 'wss-catalog-audit' );
}
