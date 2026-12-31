<?php
defined( 'ABSPATH' ) || exit;

function ydzs_zone_revision( array $zones ): string {
	return hash( 'sha256', serialize( $zones ) );
}

/** Serialize form submissions until the single Options API write has completed. */
function ydzs_lock_zone_form(): void {
	global $wpdb;
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'Недостаточно прав.', 'ydzs' ), '', array( 'response' => 403 ) );
	}
	$action = substr( current_action(), strlen( 'admin_post_' ) );
	check_admin_referer( $action );
	$input = 'ydzs_delete_zone' === $action ? $_GET : $_POST;
	$revision = $input['ydzs_revision'] ?? '';
	$name = 'ydzs_' . md5( DB_NAME . ':' . $wpdb->options );
	if ( ! is_string( $revision ) || ! preg_match( '/^[a-f0-9]{64}$/D', $revision ) ||
		'1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 3)', $name ) ) ) {
		ydzs_revision_conflict();
	}
	register_shutdown_function( static function () use ( $wpdb, $name ): void {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	} );
	// The request may have loaded a stale option before waiting for the other writer.
	wp_cache_delete( YDZS_OPTION_ZONES, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	$current = ydzs_get_zones();
	if ( $wpdb->last_error || ! hash_equals( ydzs_zone_revision( $current ), $revision ) ) {
		ydzs_revision_conflict();
	}
}

function ydzs_revision_conflict(): void {
	wp_die( esc_html__( 'Список зон изменился или занят. Обновите страницу и проверьте изменения.', 'ydzs' ), '', array( 'response' => 409, 'back_link' => true ) );
}

foreach ( array( 'ydzs_save_zone', 'ydzs_delete_zone', 'ydzs_import_zones' ) as $ydzs_write_action ) {
	add_action( 'admin_post_' . $ydzs_write_action, 'ydzs_lock_zone_form', 2 );
}
unset( $ydzs_write_action );
