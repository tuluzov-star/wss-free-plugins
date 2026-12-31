<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;

final class HistoryControl {
    public static function link( array $args = [] ): string {
        return add_query_arg( [ 'page'=>'wss-catalog-audit', 'ca_history'=>1 ] + $args, admin_url( 'admin.php' ) );
    }

    public static function post(): void {
        if ( 'POST' !== $_SERVER['REQUEST_METHOD'] || ! current_user_can( 'manage_options' )
            || ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_others_products' ) ) {
            wp_die( 'Недостаточно прав.', '', [ 'response'=>403 ] );
        }
        check_admin_referer( 'wss_ca_history' );
        try {
            Audit::locked( static function () {
                global $wpdb;
                $op = $_POST['operation'] ?? '';
                $id = (int) filter_var( $_POST['run'] ?? 0, FILTER_VALIDATE_INT );
                $reports = History::reports();
                if ( 'label' === $op && isset( $reports[ $id ] ) && is_string( $_POST['label'] ?? null ) ) {
                    $label = sanitize_text_field( wp_unslash( $_POST['label'] ) );
                    if ( SeoPage::length( $label ) > 96 ) {
                        throw new \RuntimeException();
                    }
                    $wpdb->update( $wpdb->prefix . 'wss_ca_history', [ 'label'=>$label ], [ 'run_id'=>$id, 'part'=>0 ] );
                    Audit::check();
                } elseif ( 'settings' === $op ) {
                    $days = filter_var( $_POST['days'] ?? null, FILTER_VALIDATE_INT );
                    $drop = filter_var( $_POST['drop'] ?? null, FILTER_VALIDATE_INT );
                    if ( ! in_array( $days, [ 7,30,90,180,365 ], true ) || $drop < 1 || $drop > 100 ) {
                        throw new \RuntimeException();
                    }
                    update_option( History::OPTION, [ 'days'=>$days, 'drop'=>$drop, 'alerts'=>'1' === ( $_POST['alerts'] ?? '' ) ], false );
                    Audit::atomic( static fn() => History::prune( $days ) );
                } elseif ( 'purge' === $op && 'yes' === ( $_POST['confirm'] ?? '' ) ) {
                    Audit::atomic( static function () use ( $reports ) {
                        foreach ( $reports as $run => $report ) {
                            History::remove( $run );
                        }
                    } );
                } else {
                    throw new \RuntimeException();
                }
            } );
        } catch ( \Throwable $e ) {
            wp_die( 'Изменения не сохранены. Обновите страницу и проверьте параметры.', '', [ 'response'=>409 ] );
        }
        wp_safe_redirect( self::link( [ 'saved'=>1 ] ) );
        exit;
    }

    public static function notify( int $id ): void {
        if ( ! wp_next_scheduled( Background::TRIM ) ) {
            wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', Background::TRIM );
        }
        $options = History::settings();
        if ( ! $options['alerts'] ) {
            return;
        }
        $reports = History::reports();
        $previous = array_key_first( array_filter( $reports, static fn( $key ) => $key < $id, ARRAY_FILTER_USE_KEY ) );
        if ( ! isset( $reports[ $id ], $reports[ $previous ] ) ) {
            return;
        }
        $now = $reports[ $id ];
        $before = $reports[ $previous ];
        $lines = [];
        foreach ( $now['scores'] as $i => [ $name, , , $value ] ) {
            $old = $before['scores'][ $i ][3];
            if ( null !== $old && null !== $value && round( $old - $value, 1 ) >= $options['drop'] ) {
                $lines[] = "$name $old% → $value%";
            }
        }
        $critical = Changes::compare( $reports, $previous, $id, 'all', 0, true )['critical'];
        if ( $critical ) {
            $lines[] = "Позиций с новыми критическими замечаниями — $critical";
        }
        if ( ! $lines ) {
            return;
        }
        $lines[] = self::link( [ 'from'=>$previous, 'to'=>$id ] );
        if ( ! wp_mail( get_option( 'admin_email' ), 'WSS · Снижение качества каталога', implode( "\n", $lines ) ) ) {
            error_log( 'WSS Catalog Audit: wp_mail failed.' );
        }
    }
}
