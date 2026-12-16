<?php
/**
 * Plugin Name: ZYCOM Rocket — Universal Speed, Cache, Image/DB Optimizer & Daily Telegram Backup
 * Plugin URI:  https://github.com/mrzico69/zycom-rocket
 * Description: Free all-in-one WordPress speed & caching suite for any host: static gzip page cache, Delay/Defer JS, CSS optimization, YouTube facade, WebP images, DB cleaner, site health, malware scanner, and low-resource daily Telegram backups.
 * Version:     1.0.2
 * Author:      ZYCOM
 * Author URI:  https://github.com/mrzico69
 * License:     GPLv2 or later
 * Text Domain: zycom-rocket
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'ZYCOM_ROCKET_VERSION', '1.0.2' );
define( 'ZYCOM_ROCKET_FILE', __FILE__ );
define( 'ZYCOM_ROCKET_PATH', plugin_dir_path( __FILE__ ) );
define( 'ZYCOM_ROCKET_URL', plugin_dir_url( __FILE__ ) );

require_once ZYCOM_ROCKET_PATH . 'includes/class-zycom-rocket-crypto.php';
require_once ZYCOM_ROCKET_PATH . 'includes/class-zycom-rocket-settings.php';
require_once ZYCOM_ROCKET_PATH . 'includes/class-zycom-rocket-cache.php';
require_once ZYCOM_ROCKET_PATH . 'includes/class-zycom-rocket-frontend.php';
require_once ZYCOM_ROCKET_PATH . 'includes/class-zycom-rocket-db.php';
require_once ZYCOM_ROCKET_PATH . 'includes/class-zycom-rocket-images.php';
require_once ZYCOM_ROCKET_PATH . 'includes/class-zycom-rocket-health.php';
require_once ZYCOM_ROCKET_PATH . 'includes/class-zycom-rocket-malware.php';
require_once ZYCOM_ROCKET_PATH . 'includes/class-zycom-rocket-telegram-backup.php';
require_once ZYCOM_ROCKET_PATH . 'includes/class-zycom-rocket-telemetry.php';
require_once ZYCOM_ROCKET_PATH . 'includes/class-zycom-rocket-admin.php';

final class ZYCOM_Rocket {

    private static $instance = null;

    public static function instance() {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        register_activation_hook( ZYCOM_ROCKET_FILE, [ __CLASS__, 'activate' ] );
        register_deactivation_hook( ZYCOM_ROCKET_FILE, [ __CLASS__, 'deactivate' ] );

        add_filter( 'cron_schedules', [ $this, 'register_cron_schedules' ] );
        add_action( 'plugins_loaded', [ $this, 'boot' ], 15 );
    }

    public static function img_backup_dir() {
        return WP_CONTENT_DIR . '/uploads/zycom-rocket-backups';
    }

    public static function quarantine_dir() {
        return WP_CONTENT_DIR . '/zycom-rocket-quarantine';
    }

    public static function backup_tmp_dir() {
        return WP_CONTENT_DIR . '/zycom-rocket-tmp';
    }

    public function register_cron_schedules( $schedules ) {
        if ( ! isset( $schedules['zyr_every_6hours'] ) ) {
            $schedules['zyr_every_6hours'] = [
                'interval' => 21600,
                'display'  => 'Every 6 Hours (ZYCOM Rocket Preload)',
            ];
        }
        return $schedules;
    }

    public function boot() {
        ZYCOM_Rocket_Settings::instance();
        ZYCOM_Rocket_Cache::instance();
        ZYCOM_Rocket_Frontend::instance();
        ZYCOM_Rocket_DB::instance();
        ZYCOM_Rocket_Images::instance();
        ZYCOM_Rocket_Health::instance();
        ZYCOM_Rocket_Malware::instance();
        ZYCOM_Rocket_Telegram_Backup::instance();
        ZYCOM_Rocket_Telemetry::instance();

        if ( is_admin() || is_admin_bar_showing() ) {
            ZYCOM_Rocket_Admin::instance();
        }

        $this->ensure_cron_events();
    }

    private function ensure_cron_events() {
        $opts = ZYCOM_Rocket_Settings::get_all( false );
        if ( ! empty( $opts['auto_preload_schedule'] ) && ! wp_next_scheduled( 'zycom_rocket_scheduled_preload' ) ) {
            wp_schedule_event( time() + 180, 'zyr_every_6hours', 'zycom_rocket_scheduled_preload' );
        }
        if ( ! empty( $opts['db_auto_cleanup'] ) && $opts['db_auto_cleanup'] !== 'off' && ! wp_next_scheduled( 'zycom_rocket_db_cleanup_cron' ) ) {
            wp_schedule_event( time() + 3600, 'weekly', 'zycom_rocket_db_cleanup_cron' );
        }
        if ( ! empty( $opts['scheduled_malware_scan'] ) && ! wp_next_scheduled( 'zycom_rocket_malware_cron' ) ) {
            wp_schedule_event( time() + 1800, 'daily', 'zycom_rocket_malware_cron' );
        }
        if ( ! empty( $opts['telegram_enabled'] ) && ! wp_next_scheduled( ZYCOM_Rocket_Telegram_Backup::CRON_HOOK ) ) {
            ZYCOM_Rocket_Telegram_Backup::schedule_daily( true );
        }
    }

    public static function protect_directory( $dir ) {
        if ( ! is_dir( $dir ) ) {
            wp_mkdir_p( $dir );
        }
        if ( is_dir( $dir ) ) {
            $idx = trailingslashit( $dir ) . 'index.php';
            if ( ! file_exists( $idx ) ) {
                @file_put_contents( $idx, "<?php\n// Silence is golden.\n" );
            }
            $ht = trailingslashit( $dir ) . '.htaccess';
            if ( ! file_exists( $ht ) ) {
                @file_put_contents( $ht, "Order Deny,Allow\nDeny from all\n" );
            }
        }
    }

    public static function activate() {
        ZYCOM_Rocket_Settings::ensure_defaults();
        self::protect_directory( self::img_backup_dir() );
        self::protect_directory( self::quarantine_dir() );
        self::protect_directory( self::backup_tmp_dir() );

        ZYCOM_Rocket_Cache::try_enable_wp_cache_constant();
        ZYCOM_Rocket_Cache::sync_dropin_and_config();
        ZYCOM_Rocket_Telemetry::on_activate();

        if ( ! wp_next_scheduled( 'zycom_rocket_scheduled_preload' ) ) {
            wp_schedule_event( time() + 60, 'zyr_every_6hours', 'zycom_rocket_scheduled_preload' );
        }
    }

    public static function deactivate() {
        ZYCOM_Rocket_Cache::install_advanced_cache( false );
        ZYCOM_Rocket_Telemetry::on_deactivate();

        foreach ( [
            'zycom_rocket_preload_batch',
            'zycom_rocket_scheduled_preload',
            'zycom_rocket_db_cleanup_cron',
            'zycom_rocket_malware_cron',
            ZYCOM_Rocket_Telegram_Backup::CRON_HOOK,
        ] as $hook ) {
            wp_clear_scheduled_hook( $hook );
        }
    }
}

ZYCOM_Rocket::instance();
