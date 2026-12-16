<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ZYCOM_Rocket_Cache {

    const STATE_OPTION = 'zycom_rocket_preload_state';
    const STATS_OPTION = 'zycom_rocket_cache_stats';

    private static $instance            = null;
    private static $purged_this_request = false;
    private $can_save_page              = false;

    public static function instance() {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $opts = ZYCOM_Rocket_Settings::get_all();

        if ( ! empty( $opts['page_cache_enabled'] ) ) {
            add_action( 'template_redirect', [ $this, 'maybe_start_page_capture' ], 0 );
        }

        if ( ! empty( $opts['auto_purge_on_save'] ) ) {
            add_action( 'save_post', [ $this, 'on_save_post' ], 20, 2 );
            add_action( 'deleted_post', [ $this, 'on_save_post' ], 20, 2 );
            add_action( 'woocommerce_update_product', [ $this, 'on_woo_change' ], 20 );
            add_action( 'woocommerce_new_product', [ $this, 'on_woo_change' ], 20 );
            add_action( 'edited_term', [ $this, 'on_global_change' ], 20 );
            add_action( 'created_term', [ $this, 'on_global_change' ], 20 );
            add_action( 'delete_term', [ $this, 'on_global_change' ], 20 );
            add_action( 'customize_save_after', [ $this, 'on_global_change' ], 20 );
            add_action( 'wp_update_nav_menu', [ $this, 'on_global_change' ], 20 );
            add_action( 'switch_theme', [ $this, 'on_global_change' ], 20 );
            add_action( 'redis_object_cache_flush', [ $this, 'on_redis_flush' ], 20 );
        }

        if ( ! empty( $opts['auto_purge_on_woo_stock'] ) ) {
            add_action( 'woocommerce_product_set_stock', [ $this, 'on_woo_change' ], 20 );
            add_action( 'woocommerce_variation_set_stock', [ $this, 'on_woo_change' ], 20 );
        }

        add_action( 'zycom_rocket_preload_batch', [ $this, 'cron_run_preload_batch' ] );
        add_action( 'zycom_rocket_scheduled_preload', [ $this, 'cron_scheduled_preload' ] );
    }

    public static function cache_root() {
        return WP_CONTENT_DIR . '/cache/zycom-rocket';
    }

    public static function pages_dir() {
        return self::cache_root() . '/pages';
    }

    public static function sync_dropin_and_config() {
        $opts = ZYCOM_Rocket_Settings::get_all();
        $root = self::cache_root();
        ZYCOM_Rocket::protect_directory( $root );
        ZYCOM_Rocket::protect_directory( self::pages_dir() );

        $excludes = array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) ( $opts['never_cache_urls'] ?? '' ) ) ) ) );
        $cfg      = [
            'enabled'      => ! empty( $opts['page_cache_enabled'] ),
            'mobile_split' => ! empty( $opts['mobile_cache_split'] ),
            'ttl'          => max( 300, (int) ( $opts['cache_ttl_hours'] ?? 12 ) * HOUR_IN_SECONDS ),
            'excludes'     => $excludes,
        ];
        @file_put_contents( $root . '/config.json', wp_json_encode( $cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );

        self::install_advanced_cache( ! empty( $opts['page_cache_enabled'] ) );
    }

    public static function install_advanced_cache( $enable ) {
        $dest = WP_CONTENT_DIR . '/advanced-cache.php';
        $src  = ZYCOM_ROCKET_PATH . 'includes/advanced-cache-template.php';

        if ( ! $enable ) {
            if ( is_file( $dest ) ) {
                $head = @file_get_contents( $dest, false, null, 0, 256 );
                if ( is_string( $head ) && strpos( $head, 'ZYCOM_ROCKET_ADVANCED_CACHE' ) !== false ) {
                    @unlink( $dest );
                }
            }
            return true;
        }

        if ( is_file( $dest ) ) {
            $head = @file_get_contents( $dest, false, null, 0, 256 );
            if ( is_string( $head ) && strpos( $head, 'ZYCOM_ROCKET_ADVANCED_CACHE' ) === false ) {
                return false; // Another caching plugin owns advanced-cache.php; avoid overwriting.
            }
        }
        if ( is_file( $src ) && is_writable( WP_CONTENT_DIR ) ) {
            return (bool) @copy( $src, $dest );
        }
        return false;
    }

    public static function is_wp_cache_enabled() {
        return defined( 'WP_CACHE' ) && WP_CACHE;
    }

    public static function is_dropin_active() {
        $dest = WP_CONTENT_DIR . '/advanced-cache.php';
        if ( ! is_file( $dest ) ) {
            return false;
        }
        $head = @file_get_contents( $dest, false, null, 0, 256 );
        return is_string( $head ) && strpos( $head, 'ZYCOM_ROCKET_ADVANCED_CACHE' ) !== false;
    }

    public static function try_enable_wp_cache_constant() {
        if ( self::is_wp_cache_enabled() ) {
            return true;
        }
        $wp_cfg = ABSPATH . 'wp-config.php';
        if ( ! is_file( $wp_cfg ) || ! is_writable( $wp_cfg ) ) {
            return false;
        }
        $raw = @file_get_contents( $wp_cfg );
        if ( ! is_string( $raw ) ) {
            return false;
        }
        if ( preg_match( "/define\s*\(\s*['\"]WP_CACHE['\"]/", $raw ) ) {
            $updated = preg_replace( "/define\s*\(\s*['\"]WP_CACHE['\"]\s*,\s*(?:false|0)\s*\)\s*;/", "define( 'WP_CACHE', true );", $raw, 1 );
        } else {
            $updated = preg_replace( '/<\?php\s*/', "<?php\ndefine( 'WP_CACHE', true ); // Added by ZYCOM Rocket\n", $raw, 1 );
        }
        if ( is_string( $updated ) && $updated !== $raw ) {
            return (bool) @file_put_contents( $wp_cfg, $updated );
        }
        return false;
    }

    public function maybe_start_page_capture() {
        if ( is_admin() || is_user_logged_in() || is_feed() || is_search() || is_404() || wp_doing_ajax() || wp_doing_cron() ) {
            return;
        }
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
            return;
        }
        if ( strtoupper( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) !== 'GET' ) {
            return;
        }
        if ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) {
            return;
        }
        if ( function_exists( 'post_password_required' ) && post_password_required() ) {
            return;
        }
        if ( ! empty( $_COOKIE ) ) {
            foreach ( $_COOKIE as $cname => $cval ) {
                if ( preg_match( '/^(comment_author_|wp-postpass_)/i', (string) $cname ) ) {
                    return;
                }
            }
        }

        $uri_raw = (string) ( $_SERVER['REQUEST_URI'] ?? '/' );
        $parts   = @parse_url( $uri_raw );
        $path    = isset( $parts['path'] ) ? $parts['path'] : '/';
        $qs      = isset( $parts['query'] ) ? $parts['query'] : '';
        if ( $qs !== '' ) {
            parse_str( $qs, $q_arr );
            foreach ( [ 'fbclid', 'gclid', 'msclkid', 'yclid', 'mc_cid', 'mc_eid', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', '_ga', '_gl' ] as $ig ) {
                unset( $q_arr[ $ig ] );
            }
            if ( ! empty( $q_arr ) ) {
                return;
            }
        }

        $excludes = array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) ZYCOM_Rocket_Settings::get( 'never_cache_urls', '' ) ) ) );
        foreach ( $excludes as $ex ) {
            if ( $ex !== '' && stripos( $path, $ex ) !== false ) {
                return;
            }
        }

        if ( ! empty( $_COOKIE['woocommerce_items_in_cart'] ) && (string) $_COOKIE['woocommerce_items_in_cart'] !== '0' ) {
            return;
        }

        $this->can_save_page = true;
        if ( ! headers_sent() ) {
            header( 'X-ZYCOM-Cache: MISS' );
        }
        ob_start( [ $this, 'capture_page_output' ] );
    }

    public function capture_page_output( $html ) {
        if ( ! $this->can_save_page || ! is_string( $html ) || strlen( $html ) < 256 ) {
            return $html;
        }
        if ( http_response_code() !== 200 ) {
            return $html;
        }
        if ( stripos( $html, '<html' ) === false || stripos( $html, '</body>' ) === false ) {
            return $html;
        }
        if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
            return $html;
        }
        if ( function_exists( 'headers_list' ) ) {
            foreach ( headers_list() as $hdr ) {
                if ( stripos( $hdr, 'Set-Cookie:' ) === 0 && preg_match( '/wordpress_|wp-postpass|woocommerce_items_in_cart|woocommerce_cart_hash/i', $hdr ) ) {
                    return $html;
                }
            }
        }

        $scheme    = is_ssl() ? 'https' : 'http';
        $host      = strtolower( (string) ( $_SERVER['HTTP_HOST'] ?? '' ) );
        $path      = (string) ( parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH ) ?: '/' );
        if ( $host === '' ) {
            return $html;
        }

        $opts      = ZYCOM_Rocket_Settings::get_all();
        $ua        = (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' );
        $is_mobile = ! empty( $opts['mobile_cache_split'] ) && preg_match( '/Mobile|Android|iPhone|iPad|iPod|BlackBerry|Opera Mini|IEMobile/i', $ua );
        $bucket    = $is_mobile ? 'mobile' : 'desktop';
        $key       = md5( $scheme . '://' . $host . $path . '|' . $bucket );

        $dir = self::pages_dir() . '/' . substr( $key, 0, 2 );
        if ( ! is_dir( $dir ) ) {
            wp_mkdir_p( $dir );
        }
        $base = $dir . '/' . $key;
        $stamped = $html . "\n<!-- ZYCOM Rocket Cached (" . $bucket . ' @ ' . gmdate( 'Y-m-d H:i:s' ) . " UTC) -->";

        @file_put_contents( $base . '.html', $stamped, LOCK_EX );
        if ( function_exists( 'gzencode' ) ) {
            $gz = @gzencode( $stamped, 6 );
            if ( is_string( $gz ) ) {
                @file_put_contents( $base . '.html.gz', $gz, LOCK_EX );
            }
        }

        return $html;
    }

    public function get_cache_stats() {
        $dir    = self::pages_dir();
        $files  = 0;
        $bytes  = 0;
        $newest = 0;

        if ( is_dir( $dir ) && is_readable( $dir ) ) {
            try {
                $it = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO ),
                    RecursiveIteratorIterator::LEAVES_ONLY,
                    RecursiveIteratorIterator::CATCH_GET_CHILD
                );
                foreach ( $it as $item ) {
                    if ( $item->isFile() && in_array( $item->getExtension(), [ 'html', 'gz' ], true ) ) {
                        $files++;
                        $bytes += $item->getSize();
                        if ( $item->getMTime() > $newest ) {
                            $newest = $item->getMTime();
                        }
                    }
                }
            } catch ( \Throwable $e ) {
            }
        }

        $nginx_dir = (string) ZYCOM_Rocket_Settings::get( 'nginx_fastcgi_cache_dir', '' );
        $saved     = get_option( self::STATS_OPTION, [] );
        if ( ! is_array( $saved ) ) {
            $saved = [];
        }

        return [
            'dir'               => $dir,
            'writable'          => is_dir( self::cache_root() ) && is_writable( self::cache_root() ),
            'dropin_active'     => self::is_dropin_active(),
            'wp_cache_on'       => self::is_wp_cache_enabled(),
            'nginx_dir'         => $nginx_dir,
            'cached_files'      => $files,
            'cached_bytes'      => $bytes,
            'cached_human'      => size_format( $bytes ),
            'newest_mtime'      => $newest,
            'last_purged_at'    => (int) ( $saved['last_purged_at'] ?? 0 ),
            'last_purge_reason' => (string) ( $saved['last_purge_reason'] ?? '' ),
            'purge_count'       => (int) ( $saved['purge_count'] ?? 0 ),
            'preload'           => $this->get_preload_state( false ),
        ];
    }

    private function wipe_directory_files( $dir, array $only_extensions = [] ) {
        if ( $dir === '' || ! is_dir( $dir ) || ! is_readable( $dir ) ) {
            return 0;
        }
        $deleted = 0;
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO ),
                RecursiveIteratorIterator::CHILD_FIRST,
                RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ( $it as $item ) {
                if ( ! $item->isFile() ) {
                    continue;
                }
                if ( ! empty( $only_extensions ) && ! in_array( $item->getExtension(), $only_extensions, true ) ) {
                    continue;
                }
                if ( @unlink( $item->getPathname() ) ) {
                    $deleted++;
                }
            }
        } catch ( \Throwable $e ) {
        }
        return $deleted;
    }

    public function purge_all( $reason = 'manual', $trigger_preload = true, $flush_object_cache = false ) {
        if ( self::$purged_this_request ) {
            return true;
        }
        self::$purged_this_request = true;

        $deleted = $this->wipe_directory_files( self::pages_dir(), [ 'html', 'gz' ] );

        $nginx_dir = (string) ZYCOM_Rocket_Settings::get( 'nginx_fastcgi_cache_dir', '' );
        if ( $nginx_dir !== '' ) {
            $deleted += $this->wipe_directory_files( $nginx_dir );
        }

        if ( $flush_object_cache && function_exists( 'wp_cache_flush' ) ) {
            wp_cache_flush();
        }

        $stats = get_option( self::STATS_OPTION, [] );
        if ( ! is_array( $stats ) ) {
            $stats = [];
        }
        $stats['last_purged_at']    = time();
        $stats['last_purge_reason'] = sanitize_text_field( (string) $reason );
        $stats['last_deleted']      = $deleted;
        $stats['purge_count']       = (int) ( $stats['purge_count'] ?? 0 ) + 1;
        update_option( self::STATS_OPTION, $stats, 'no' );

        if ( $trigger_preload && ZYCOM_Rocket_Settings::get( 'auto_preload_after_purge', true ) ) {
            $this->schedule_preload( 4 );
        }
        return true;
    }

    public function on_save_post( $post_id, $post = null ) {
        if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
            return;
        }
        $post_obj = $post instanceof WP_Post ? $post : get_post( $post_id );
        if ( ! $post_obj || ! in_array( $post_obj->post_type, [ 'post', 'page', 'product', 'product_variation' ], true ) ) {
            return;
        }
        $this->purge_all( 'post_save:' . $post_obj->post_type, true, false );
    }

    public function on_woo_change() {
        $this->purge_all( 'woocommerce_update', true, false );
    }

    public function on_global_change() {
        $this->purge_all( 'site_structure_update', true, false );
    }

    public function on_redis_flush() {
        $this->purge_all( 'object_cache_flush', false, false );
    }

    public function build_preload_urls() {
        $urls = [ home_url( '/' ) ];

        if ( function_exists( 'wc_get_page_id' ) ) {
            $shop_id = wc_get_page_id( 'shop' );
            if ( $shop_id > 0 && get_post_status( $shop_id ) === 'publish' ) {
                $urls[] = get_permalink( $shop_id );
            }
        }

        $terms = get_terms( [
            'taxonomy'   => [ 'product_cat', 'category' ],
            'hide_empty' => true,
            'number'     => 40,
        ] );
        if ( ! is_wp_error( $terms ) ) {
            foreach ( $terms as $term ) {
                $link = get_term_link( $term );
                if ( ! is_wp_error( $link ) ) {
                    $urls[] = $link;
                }
            }
        }

        $post_types = [ 'page', 'post' ];
        if ( ZYCOM_Rocket_Settings::get( 'preload_include_products', true ) ) {
            $post_types[] = 'product';
        }
        $posts = get_posts( [
            'post_type'      => $post_types,
            'post_status'    => 'publish',
            'posts_per_page' => 150,
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'fields'         => 'ids',
        ] );
        foreach ( $posts as $pid ) {
            $p = get_permalink( $pid );
            if ( $p ) {
                $urls[] = $p;
            }
        }

        $exclusions = array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) ZYCOM_Rocket_Settings::get( 'never_cache_urls', '' ) ) ) );
        $filtered   = [];
        foreach ( array_unique( $urls ) as $u ) {
            $path = (string) wp_parse_url( $u, PHP_URL_PATH );
            $skip = false;
            foreach ( $exclusions as $ex ) {
                if ( $ex !== '' && stripos( $path, $ex ) !== false ) {
                    $skip = true;
                    break;
                }
            }
            if ( ! $skip ) {
                $filtered[] = $u;
            }
        }
        return array_values( $filtered );
    }

    public function start_preload( $async_cron = true ) {
        $urls  = $this->build_preload_urls();
        $state = [
            'running'     => ! empty( $urls ),
            'total'       => count( $urls ),
            'done'        => 0,
            'warmed'      => 0,
            'errors'      => 0,
            'started_at'  => time(),
            'finished_at' => 0,
            'last_url'    => '',
            'queue'       => $urls,
        ];
        update_option( self::STATE_OPTION, $state, 'no' );
        if ( $async_cron && ! empty( $urls ) ) {
            $this->schedule_preload( 3 );
        }
        return $state;
    }

    public function schedule_preload( $delay_seconds = 5 ) {
        $urls = $this->build_preload_urls();
        if ( empty( $urls ) ) {
            return;
        }
        $state = $this->get_preload_state( true );
        if ( empty( $state['running'] ) || empty( $state['queue'] ) ) {
            $state = [
                'running'     => true,
                'total'       => count( $urls ),
                'done'        => 0,
                'warmed'      => 0,
                'errors'      => 0,
                'started_at'  => time(),
                'finished_at' => 0,
                'last_url'    => '',
                'queue'       => $urls,
            ];
            update_option( self::STATE_OPTION, $state, 'no' );
        }
        if ( ! wp_next_scheduled( 'zycom_rocket_preload_batch' ) ) {
            wp_schedule_single_event( time() + max( 1, (int) $delay_seconds ), 'zycom_rocket_preload_batch' );
        }
    }

    public function process_preload_batch( $limit = null ) {
        $state = get_option( self::STATE_OPTION, [] );
        if ( ! is_array( $state ) || empty( $state['running'] ) || empty( $state['queue'] ) ) {
            if ( is_array( $state ) && ! empty( $state['running'] ) ) {
                $state['running']     = false;
                $state['finished_at'] = time();
                $state['queue']       = [];
                update_option( self::STATE_OPTION, $state, 'no' );
            }
            return $this->get_preload_state( false );
        }

        $batch_size = $limit !== null ? max( 1, (int) $limit ) : (int) ZYCOM_Rocket_Settings::get( 'preload_batch_size', 8 );
        $queue      = $state['queue'];
        $slice      = array_splice( $queue, 0, $batch_size );

        $desktop_ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; ZYCOMRocketPreload) AppleWebKit/537.36 Chrome/126.0 Safari/537.36';
        $mobile_ua  = 'Mozilla/5.0 (Linux; Android 14; ZYCOMRocketPreload) AppleWebKit/537.36 Chrome/126.0 Mobile Safari/537.36';
        $warm_mob   = (bool) ZYCOM_Rocket_Settings::get( 'preload_mobile_ua', true );
        $started    = microtime( true );

        while ( ! empty( $slice ) ) {
            if ( ( microtime( true ) - $started ) > 15.0 ) {
                // Push unprocessed slice back so nothing is skipped on slow servers.
                $queue = array_merge( $slice, $queue );
                break;
            }
            $url  = array_shift( $slice );
            $resp = wp_remote_get( $url, [
                'timeout'     => 6,
                'redirection' => 2,
                'sslverify'   => false,
                'user-agent'  => $desktop_ua,
            ] );
            $state['done']++;
            $state['last_url'] = $url;
            if ( ! is_wp_error( $resp ) && (int) wp_remote_retrieve_response_code( $resp ) < 400 ) {
                $state['warmed']++;
            } else {
                $state['errors']++;
            }
            if ( $warm_mob && ( microtime( true ) - $started ) <= 15.0 ) {
                wp_remote_get( $url, [
                    'timeout'     => 6,
                    'redirection' => 2,
                    'sslverify'   => false,
                    'user-agent'  => $mobile_ua,
                ] );
            }
        }

        $state['queue'] = array_values( $queue );
        if ( empty( $state['queue'] ) ) {
            $state['running']     = false;
            $state['finished_at'] = time();
        }
        update_option( self::STATE_OPTION, $state, 'no' );
        return $this->get_preload_state( false );
    }

    public function cron_run_preload_batch() {
        $st = $this->process_preload_batch();
        if ( ! empty( $st['running'] ) && ! wp_next_scheduled( 'zycom_rocket_preload_batch' ) ) {
            wp_schedule_single_event( time() + 15, 'zycom_rocket_preload_batch' );
        }
    }

    public function cron_scheduled_preload() {
        if ( ZYCOM_Rocket_Settings::get( 'auto_preload_schedule', true ) ) {
            $this->start_preload( true );
        }
    }

    public function get_preload_state( $with_queue = false ) {
        $state = get_option( self::STATE_OPTION, [] );
        if ( ! is_array( $state ) ) {
            $state = [];
        }
        $out = [
            'running'     => ! empty( $state['running'] ),
            'total'       => (int) ( $state['total'] ?? 0 ),
            'done'        => (int) ( $state['done'] ?? 0 ),
            'warmed'      => (int) ( $state['warmed'] ?? 0 ),
            'errors'      => (int) ( $state['errors'] ?? 0 ),
            'started_at'  => (int) ( $state['started_at'] ?? 0 ),
            'finished_at' => (int) ( $state['finished_at'] ?? 0 ),
            'last_url'    => (string) ( $state['last_url'] ?? '' ),
        ];
        if ( $with_queue ) {
            $out['queue'] = isset( $state['queue'] ) && is_array( $state['queue'] ) ? $state['queue'] : [];
        }
        return $out;
    }
}
