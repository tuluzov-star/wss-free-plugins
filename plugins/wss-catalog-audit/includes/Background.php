<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;

final class Background {
    public const GROUP = 'wss-catalog-audit';
    public const JOB = 'wss_ca_background_step';
    public const AUTO = 'wss_ca_automatic';
    public const TRIM = 'wss_ca_trim_history';
    public const WATCH = 'wss_ca_watch';
    public const OPTION = 'wss_ca_schedule';

    public static function register(): void {
        add_action( self::JOB, [ self::class, 'work' ], 10, 2 );
        add_action( self::AUTO, [ self::class, 'automatic' ] );
        add_action( self::TRIM, [ self::class, 'trim' ] );
        add_action( self::WATCH, [ self::class, 'recover' ] );
        add_action( 'admin_post_wss_ca_background', [ self::class, 'post' ] );
        register_deactivation_hook( FILE, [ self::class, 'deactivate' ] );
    }

    public static function trim(): void {
        load_audit();
        try {
            Audit::locked( static function () {
                History::prepare();
                Audit::atomic( static fn() => History::prune( History::settings()['days'] ) );
            } );
        } catch ( \Throwable $e ) {
            // A busy writer will prune at completion. WP-Cron also retries daily.
        }
    }

    public static function available(): bool {
        return function_exists( 'as_schedule_single_action' ) && function_exists( 'as_has_scheduled_action' )
            && class_exists( '\ActionScheduler' ) && \ActionScheduler::is_initialized();
    }

    private static function authorized( int $owner ): bool {
        return $owner && user_can( $owner, 'manage_options' ) && user_can( $owner, 'manage_woocommerce' )
            && user_can( $owner, 'edit_others_products' ) && function_exists( 'wc_get_product' );
    }

    public static function deactivate(): void {
        if ( self::available() ) {
            as_unschedule_all_actions( '', [], self::GROUP );
        }
        wp_clear_scheduled_hook( self::WATCH );
        wp_clear_scheduled_hook( self::TRIM );
        delete_option( self::OPTION );
        try {
            // The replacement package may already be Free while the loaded code is Pro.
            require_once __DIR__ . '/Audit.php';
            $s = Audit::state();
            if ( ! empty( $s['job'] ) ) {
                Audit::worker( $s['job'], '', 0, 'Проверка приостановлена при отключении плагина.' );
            }
        } catch ( \Throwable $e ) {
            // Deactivation must also work if the reporting tables are missing.
        }
    }

    private static function enqueue( array $s, int $delay = 0 ): void {
        if ( ! wp_next_scheduled( self::WATCH ) ) {
            wp_schedule_single_event( time() + 180, self::WATCH );
        }
        $id = as_schedule_single_action( time() + $delay, self::JOB, [ $s['job'], $s['token'] ], self::GROUP );
        if ( ! $id ) {
            Audit::worker( $s['job'], '', 0, 'Планировщик не принял задачу. Продолжите проверку вручную.' );
            throw new \RuntimeException( 'Планировщик не принял задачу.' );
        }
    }

    public static function begin( string $token, int $owner, bool $incremental, bool $resume = false ): void {
        if ( ! self::available() || ! self::authorized( $owner ) ) {
            throw new \RuntimeException( 'Проверьте права и доступность Action Scheduler.' );
        }
        load_audit();
        $job = wp_generate_uuid4();
        $s = $resume ? Audit::worker( $token, $job, $owner ) :
            Audit::run( 'start', $token, false, $incremental, $job, $owner );
        self::enqueue( $s );
    }

    public static function quiet(): bool {
        return 'quiet' === get_option( 'wss_ca_load_mode', 'standard' );
    }

    public static function work( string $job, string $token ): void {
        load_audit();
        $s = Audit::state();
        if ( ! $job || ( $s['job'] ?? '' ) !== $job || $s['token'] !== $token ) {
            return;
        }
        if ( ! self::authorized( $s['owner'] ) ) {
            Audit::worker( $job, '', 0, 'Проверка остановлена. Проверьте права администратора и WooCommerce.' );
            return;
        }
        $start = microtime( true );
        $quiet = self::quiet();
        $budget = $quiet ? 0.6 : max( 1, min( 4, (int) ini_get( 'max_execution_time' ) ?: 4 ) );
        try {
            for ( $i = 0; $i < ( $quiet ? 6 : 25 ); ++$i ) {
                if ( Batch::low() && $i > 0 ) {
                    break;
                }
                $s = Audit::run( 'step', $s['token'], false, false, $job );
                if ( 'done' === $s['phase'] ) {
                    wp_clear_scheduled_hook( self::WATCH );
                    return;
                }
                if ( microtime( true ) - $start >= $budget ) {
                    break;
                }
            }
        } catch ( \Throwable $e ) {
            $latest = Audit::state();
            if ( ( $latest['job'] ?? '' ) !== $job || $latest['token'] !== $s['token'] ) {
                return;
            }
            if ( ! empty( $latest['error'] ) ) {
                Audit::worker( $job, '', 0, $latest['error'] );
                return;
            }
            self::enqueue( $latest, 30 );
            return;
        }
        self::enqueue( $s, Batch::low() ? 30 : ( $quiet ? 10 : 3 ) );
    }

    /** Recover the last committed packet if a PHP request died before enqueue. */
    public static function recover(): void {
        load_audit();
        $s = Audit::state();
        if ( empty( $s['job'] ) || ! self::available() ) {
            return;
        }
        if ( ! as_has_scheduled_action( self::JOB, [ $s['job'], $s['token'] ], self::GROUP ) ) {
            if ( time() - ( $s['updated'] ?? $s['started'] ) > 900 ) {
                Audit::worker( $s['job'], '', 0, 'Нет прогресса более 15 минут. Проверьте очередь и продолжите с сохранённого шага.', $s );
                return;
            }
            self::enqueue( $s, 5 );
        } elseif ( ! wp_next_scheduled( self::WATCH ) ) {
            wp_schedule_single_event( time() + 180, self::WATCH );
        }
    }

    public static function schedule( int $interval, int $owner ): void {
        if ( ! self::authorized( $owner ) || ! self::available() || ! in_array( $interval, [ 0, DAY_IN_SECONDS, WEEK_IN_SECONDS ], true ) ) {
            throw new \RuntimeException( 'Недоступный интервал или недостаточно прав.' );
        }
        as_unschedule_all_actions( self::AUTO, [], self::GROUP );
        delete_option( self::OPTION );
        if ( $interval ) {
            if ( ! as_schedule_recurring_action( time() + $interval, $interval, self::AUTO, [], self::GROUP ) ) {
                throw new \RuntimeException( 'Не удалось создать расписание.' );
            }
            update_option( self::OPTION, compact( 'interval', 'owner' ), false );
        }
    }

    public static function automatic(): void {
        load_audit();
        $settings = get_option( self::OPTION, [] );
        if ( ! $settings || ! self::authorized( $settings['owner'] ) ) {
            return;
        }
        $s = Audit::state();
        if ( ! in_array( $s['phase'], [ 'idle','done' ], true ) ) {
            return;
        }
        $trade = Commerce::state();
        if ( in_array( $trade['phase'], [ 'sales','priorities' ], true ) ) {
            return;
        }
        self::begin( $s['token'], $settings['owner'], true );
    }

    public static function post(): void {
        $owner = get_current_user_id();
        if ( 'POST' !== $_SERVER['REQUEST_METHOD'] || ! self::authorized( $owner ) ) {
            wp_die( 'Недостаточно прав.', '', [ 'response'=>403 ] );
        }
        check_admin_referer( 'wss_ca_background' );
        $op = $_POST['operation'] ?? '';
        $token = is_string( $_POST['token'] ?? null ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
        try {
            if ( 'load_mode' === $op ) {
                $mode = $_POST['load_mode'] ?? '';
                if ( ! in_array( $mode, [ 'standard','quiet' ], true ) ) {
                    throw new \RuntimeException();
                }
                update_option( 'wss_ca_load_mode', $mode, false );
            } elseif ( 'schedule' === $op ) {
                $interval = filter_input( INPUT_POST, 'interval', FILTER_VALIDATE_INT );
                self::schedule( is_int( $interval ) ? $interval : -1, $owner );
            } elseif ( 'pause' === $op && wp_is_uuid( $token, 4 ) ) {
                Audit::worker( $token, '', 0 );
            } elseif ( in_array( $op, [ 'full','repeat','resume' ], true ) ) {
                self::begin( $token, $owner, 'repeat' === $op, 'resume' === $op );
            } else {
                throw new \RuntimeException();
            }
        } catch ( \Throwable $e ) {
            wp_die( 'Команда не выполнена. Обновите отчёт и проверьте состояние очереди.', '', [ 'response'=>409, 'back_link'=>true ] );
        }
        wp_safe_redirect( admin_url( 'admin.php?page=wss-catalog-audit' ) );
        exit;
    }
}
