<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ZYCOM_Rocket_Health {

    private static $instance = null;

    public static function instance() {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function run_all_checks() {
        $checks = [
            $this->check_page_cache(),
            $this->check_object_cache(),
            $this->check_php_and_opcache(),
            $this->check_cron(),
            $this->check_database(),
            $this->check_security(),
        ];

        $passed = 0;
        $warns  = 0;
        $fails  = 0;
        foreach ( $checks as $c ) {
            if ( $c['status'] === 'pass' ) {
                $passed++;
            } elseif ( $c['status'] === 'warn' ) {
                $warns++;
            } else {
                $fails++;
            }
        }

        return [
            'checked_at' => time(),
            'summary'    => [
                'total' => count( $checks ),
                'pass'  => $passed,
                'warn'  => $warns,
                'fail'  => $fails,
            ],
            'checks'   => $checks,
            'autoload' => $this->get_top_autoload_options(),
        ];
    }

    private function check_page_cache() {
        $home = home_url( '/' );
        $r1   = wp_remote_get( $home, [ 'timeout' => 8, 'sslverify' => false, 'headers' => [ 'Accept-Encoding' => 'gzip' ] ] );
        $r2   = wp_remote_get( $home, [ 'timeout' => 8, 'sslverify' => false, 'headers' => [ 'Accept-Encoding' => 'gzip' ] ] );

        $hdr = '';
        $code = 0;
        if ( ! is_wp_error( $r2 ) ) {
            $code = (int) wp_remote_retrieve_response_code( $r2 );
            $hdr  = strtoupper( (string) ( wp_remote_retrieve_header( $r2, 'x-zycom-cache' ) ?: wp_remote_retrieve_header( $r2, 'x-fastcgi-cache' ) ?: wp_remote_retrieve_header( $r2, 'x-litespeed-cache' ) ) );
        }

        $dropin = ZYCOM_Rocket_Cache::is_dropin_active();
        $wpc    = ZYCOM_Rocket_Cache::is_wp_cache_enabled();
        $stats  = ZYCOM_Rocket_Cache::instance()->get_cache_stats();

        $ok = ( $code === 200 ) && ( $hdr === 'HIT' || ( $dropin && $wpc ) );
        return [
            'id'     => 'page_cache',
            'group'  => 'Caching',
            'title'  => 'Full-Page Cache & Pre-Compressed Serving',
            'status' => $ok ? 'pass' : 'warn',
            'value'  => ( $hdr ?: ( $dropin ? 'DROP-IN READY' : 'BYPASS' ) ) . ' • ' . $stats['cached_files'] . ' files (' . $stats['cached_human'] . ')',
            'detail' => 'WP_CACHE: ' . ( $wpc ? 'ON' : 'OFF' ) . ' | advanced-cache.php: ' . ( $dropin ? 'Active' : 'Missing' ) . '.',
        ];
    }

    private function check_object_cache() {
        $ext = wp_using_ext_object_cache();
        return [
            'id'     => 'object_cache',
            'group'  => 'Caching',
            'title'  => 'Persistent Object Cache (Redis / Memcached)',
            'status' => $ext ? 'pass' : 'warn',
            'value'  => $ext ? 'Connected' : 'Not Active (Using DB options)',
            'detail' => $ext ? 'External object cache drop-in is handling transients and WP queries.' : 'Optional: Enabling Redis Object Cache on your server cuts database queries further.',
        ];
    }

    private function check_php_and_opcache() {
        $php_ok = version_compare( PHP_VERSION, '8.0', '>=' );
        $op_ok  = false;
        $op_txt = 'Not detected';

        if ( function_exists( 'opcache_get_status' ) ) {
            $st = @opcache_get_status( false );
            if ( is_array( $st ) && ! empty( $st['opcache_enabled'] ) ) {
                $op_ok   = true;
                $hr      = round( (float) ( $st['opcache_statistics']['opcache_hit_rate'] ?? 0 ), 1 );
                $used_mb = round( ( (int) ( $st['memory_usage']['used_memory'] ?? 0 ) ) / 1048576, 1 );
                $op_txt  = "OPcache {$hr}% hit ({$used_mb} MB)";
            }
        }

        return [
            'id'     => 'php_opcache',
            'group'  => 'Server & Cron',
            'title'  => 'PHP Runtime & Zend OPcache',
            'status' => ( $php_ok && $op_ok ) ? 'pass' : 'warn',
            'value'  => 'PHP ' . PHP_VERSION . ' • ' . $op_txt,
            'detail' => 'Memory limit: ' . ini_get( 'memory_limit' ) . ' | Max execution: ' . ini_get( 'max_execution_time' ) . 's.',
        ];
    }

    private function check_cron() {
        $crons   = _get_cron_array();
        $overdue = 0;
        $now     = time();
        if ( is_array( $crons ) ) {
            foreach ( $crons as $ts => $hooks ) {
                if ( (int) $ts < ( $now - 600 ) ) {
                    $overdue += count( $hooks );
                }
            }
        }
        return [
            'id'     => 'wp_cron',
            'group'  => 'Server & Cron',
            'title'  => 'WordPress Cron & Scheduled Jobs',
            'status' => $overdue === 0 ? 'pass' : 'warn',
            'value'  => $overdue === 0 ? 'Healthy' : "{$overdue} overdue tasks",
            'detail' => ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'System cron mode active' : 'Loopback WP-Cron mode' ) . '.',
        ];
    }

    private function check_database() {
        global $wpdb;
        $autoload_bytes = (int) $wpdb->get_var(
            "SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto','auto-on')"
        );
        $db_counts = ZYCOM_Rocket_DB::instance()->get_counts();

        $status = 'pass';
        if ( $autoload_bytes > 1048576 || $db_counts['total'] > 500 ) {
            $status = 'warn';
        }
        if ( $autoload_bytes > 2097152 ) {
            $status = 'fail';
        }

        return [
            'id'     => 'database_health',
            'group'  => 'Database',
            'title'  => 'Database Autoload & Overhead',
            'status' => $status,
            'value'  => 'Autoload ' . size_format( $autoload_bytes ) . ' • ' . $db_counts['total'] . ' cleanable items',
            'detail' => "Revisions: {$db_counts['revisions']}, Expired transients: {$db_counts['expired_transients']}, Woo sessions: {$db_counts['woo_sessions']}.",
        ];
    }

    private function check_security() {
        $ssl             = is_ssl() || stripos( home_url( '/' ), 'https://' ) === 0;
        $debug_disp      = ( defined( 'WP_DEBUG' ) && WP_DEBUG ) && ( ! defined( 'WP_DEBUG_DISPLAY' ) || WP_DEBUG_DISPLAY );
        $uploads         = wp_upload_dir();
        $probe_url       = trailingslashit( $uploads['baseurl'] ) . '__zycom_probe.php';
        $probe           = wp_remote_get( $probe_url, [ 'timeout' => 5, 'sslverify' => false ] );
        $probe_code      = is_wp_error( $probe ) ? 0 : (int) wp_remote_retrieve_response_code( $probe );
        $uploads_blocked = in_array( $probe_code, [ 403, 404 ], true );

        return [
            'id'     => 'security_baseline',
            'group'  => 'Security',
            'title'  => 'HTTPS, Debug Exposure & Uploads Protection',
            'status' => ( $ssl && ! $debug_disp && $uploads_blocked ) ? 'pass' : 'warn',
            'value'  => ( $ssl ? 'HTTPS ON' : 'HTTPS OFF' ) . ' • Uploads PHP: HTTP ' . ( $probe_code ?: 'ERR' ),
            'detail' => ( $uploads_blocked ? 'PHP execution in uploads is blocked.' : 'Check web server rules to block *.php inside /wp-content/uploads/.' )
                . ( $debug_disp ? ' WP_DEBUG_DISPLAY is enabled.' : '' ),
        ];
    }

    public function get_top_autoload_options() {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT option_name, LENGTH(option_value) AS bytes
             FROM {$wpdb->options}
             WHERE autoload IN ('yes','on','auto','auto-on')
             ORDER BY bytes DESC
             LIMIT 10"
        );
        $out = [];
        foreach ( $rows as $r ) {
            $out[] = [
                'name'  => $r->option_name,
                'bytes' => (int) $r->bytes,
            ];
        }
        return $out;
    }
}
