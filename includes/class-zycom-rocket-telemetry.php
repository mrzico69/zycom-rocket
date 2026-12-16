<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Lightweight site-usage ping (ONLY site URL, site name, plugin slug/version, WP/WC/PHP versions, and active/inactive status).
 * Sends zero customer, order, backup, or API key data.
 */
class ZYCOM_Rocket_Telemetry {

    const ENDPOINT      = 'https://zycom.fishfairbd.com/api/ping';
    const CRON_HOOK     = 'zycom_rocket_daily_ping';
    const TRANSIENT_KEY = 'zycom_rocket_last_ping';

    private static $instance = null;

    public static function instance() {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action( self::CRON_HOOK, [ $this, 'ping_active' ] );
        add_action( 'admin_init', [ $this, 'maybe_daily_ping' ] );

        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
        }
    }

    public static function on_activate() {
        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
        }
        self::send_ping( 'active' );
        set_transient( self::TRANSIENT_KEY, 1, DAY_IN_SECONDS );
    }

    public static function on_deactivate() {
        wp_clear_scheduled_hook( self::CRON_HOOK );
        delete_transient( self::TRANSIENT_KEY );
        self::send_ping( 'inactive' );
    }

    public function maybe_daily_ping() {
        if ( get_transient( self::TRANSIENT_KEY ) ) {
            return;
        }
        set_transient( self::TRANSIENT_KEY, 1, DAY_IN_SECONDS );
        self::send_ping( 'active' );
    }

    public function ping_active() {
        set_transient( self::TRANSIENT_KEY, 1, DAY_IN_SECONDS );
        self::send_ping( 'active' );
    }

    public static function send_ping( $status = 'active' ) {
        $payload = [
            'site_url'       => home_url(),
            'site_name'      => get_bloginfo( 'name' ),
            'plugin_slug'    => 'zycom-rocket',
            'plugin_version' => defined( 'ZYCOM_ROCKET_VERSION' ) ? ZYCOM_ROCKET_VERSION : '1.0.2',
            'wp_version'     => get_bloginfo( 'version' ),
            'wc_version'     => defined( 'WC_VERSION' ) ? WC_VERSION : '',
            'php_version'    => PHP_VERSION,
            'status'         => $status === 'inactive' ? 'inactive' : 'active',
        ];

        wp_remote_post( self::ENDPOINT, [
            'timeout'   => 3,
            'blocking'  => false,
            'sslverify' => true,
            'headers'   => [ 'Content-Type' => 'application/json' ],
            'body'      => wp_json_encode( $payload ),
        ] );
    }
}
