<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ZYCOM_Rocket_Settings {

    const OPTION_KEY = 'zycom_rocket_options';

    private static $instance = null;
    private static $cache    = null;

    private static $secret_keys = [
        'telegram_bot_token',
    ];

    public static function instance() {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function defaults() {
        return [
            // Page Cache & Preload
            'page_cache_enabled'        => true,
            'mobile_cache_split'        => true,
            'cache_ttl_hours'           => 12,
            'auto_purge_on_save'        => true,
            'auto_purge_on_woo_stock'   => true,
            'auto_preload_after_purge'  => true,
            'auto_preload_schedule'     => true,
            'preload_batch_size'        => 8,
            'preload_mobile_ua'         => true,
            'preload_include_products'  => true,
            'never_cache_urls'          => "/cart/\n/checkout/\n/my-account/\n/wc-api/\n/feed/",
            'nginx_fastcgi_cache_dir'   => '',

            // Frontend Speed Optimizer
            'minify_html'               => true,
            'delay_js_enabled'          => false,
            'delay_js_timeout'          => 5,
            'delay_js_excludes'         => "jquery\nwc-checkout\nwc-add-to-cart\ncheckout\nstripe\nbkash\nnagad\nsslcommerz",
            'defer_js_enabled'          => true,
            'defer_js_excludes'         => "jquery-core\njquery.min.js\njquery-migrate\nunderscore\nwp-hooks\nwp-i18n\nwc-checkout\nwc-cart",
            'minify_css_enabled'        => true,
            'async_css_enabled'         => false,
            'optimize_google_fonts'     => true,
            'lazy_load_images'          => true,
            'youtube_facade'            => true,
            'add_missing_img_dims'      => true,
            'lcp_fetchpriority_hero'    => true,
            'dynamic_preconnect'        => true,
            'instant_prefetch'          => true,
            'remove_emojis'             => true,
            'remove_embeds'             => true,
            'remove_wp_head_bloat'      => true,
            'disable_guest_dashicons'   => true,
            'heartbeat_mode'            => 'throttle', // throttle | disable_front | default
            'disable_cart_fragments'    => true,

            // Database Optimizer
            'db_auto_cleanup'           => 'weekly', // off | weekly

            // Image Optimizer
            'auto_optimize_on_upload'   => true,
            'generate_webp'             => true,
            'webp_quality'              => 82,
            'jpeg_quality'              => 85,
            'max_image_width'           => 1920,
            'keep_image_backups'        => true,

            // Security & Malware
            'scheduled_malware_scan'    => false,

            // Daily Telegram Backup
            'telegram_enabled'          => false,
            'telegram_bot_token'        => '',
            'telegram_chat_id'          => '',
            'telegram_backup_scope'     => 'db_only', // db_only | db_and_files
            'telegram_backup_hour'      => 3, // 03:00 site time

            // Uninstall
            'delete_data_on_uninstall'  => false,
        ];
    }

    public static function presets() {
        return [
            'safe' => [
                'page_cache_enabled'      => true,
                'minify_html'             => true,
                'delay_js_enabled'        => false,
                'defer_js_enabled'        => false,
                'minify_css_enabled'      => true,
                'async_css_enabled'       => false,
                'lazy_load_images'        => true,
                'youtube_facade'          => true,
                'lcp_fetchpriority_hero'  => true,
                'dynamic_preconnect'      => true,
                'instant_prefetch'        => true,
                'disable_cart_fragments'  => false,
            ],
            'recommended' => [
                'page_cache_enabled'      => true,
                'minify_html'             => true,
                'delay_js_enabled'        => false,
                'defer_js_enabled'        => true,
                'minify_css_enabled'      => true,
                'async_css_enabled'       => false,
                'lazy_load_images'        => true,
                'youtube_facade'          => true,
                'lcp_fetchpriority_hero'  => true,
                'dynamic_preconnect'      => true,
                'instant_prefetch'        => true,
                'disable_cart_fragments'  => true,
            ],
            'max' => [
                'page_cache_enabled'      => true,
                'minify_html'             => true,
                'delay_js_enabled'        => true,
                'defer_js_enabled'        => true,
                'minify_css_enabled'      => true,
                'async_css_enabled'       => true,
                'lazy_load_images'        => true,
                'youtube_facade'          => true,
                'lcp_fetchpriority_hero'  => true,
                'dynamic_preconnect'      => true,
                'instant_prefetch'        => true,
                'disable_cart_fragments'  => true,
            ],
        ];
    }

    public static function ensure_defaults() {
        $existing = get_option( self::OPTION_KEY, null );
        if ( ! is_array( $existing ) ) {
            add_option( self::OPTION_KEY, self::defaults(), '', 'no' );
            self::$cache = null;
        } else {
            $merged = array_merge( self::defaults(), $existing );
            if ( $merged !== $existing ) {
                update_option( self::OPTION_KEY, $merged, 'no' );
            }
            self::$cache = null;
        }
    }

    public static function get_all( $decrypt = true ) {
        if ( self::$cache === null ) {
            $stored = get_option( self::OPTION_KEY, [] );
            if ( ! is_array( $stored ) ) {
                $stored = [];
            }
            self::$cache = array_merge( self::defaults(), $stored );
        }
        $out = self::$cache;
        if ( $decrypt ) {
            foreach ( self::$secret_keys as $sk ) {
                if ( ! empty( $out[ $sk ] ) ) {
                    $out[ $sk ] = ZYCOM_Rocket_Crypto::decrypt( $out[ $sk ] );
                }
            }
        }
        return $out;
    }

    public static function get( $key, $fallback = null ) {
        $all = self::get_all( true );
        return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
    }

    public static function get_secret_keys() {
        return self::$secret_keys;
    }

    public static function update( array $input ) {
        $clean = self::sanitize( $input );
        update_option( self::OPTION_KEY, $clean, 'no' );
        self::$cache = null;
        return self::get_all( true );
    }

    public static function sanitize( array $input ) {
        $defaults = self::defaults();
        $existing = get_option( self::OPTION_KEY, [] );
        if ( ! is_array( $existing ) ) {
            $existing = [];
        }
        $out = array_merge( $defaults, $existing );

        $bool_keys = [
            'page_cache_enabled', 'mobile_cache_split', 'auto_purge_on_save',
            'auto_purge_on_woo_stock', 'auto_preload_after_purge', 'auto_preload_schedule',
            'preload_mobile_ua', 'preload_include_products', 'minify_html',
            'delay_js_enabled', 'defer_js_enabled', 'minify_css_enabled',
            'async_css_enabled', 'optimize_google_fonts', 'lazy_load_images',
            'youtube_facade', 'add_missing_img_dims', 'lcp_fetchpriority_hero',
            'dynamic_preconnect', 'instant_prefetch', 'remove_emojis',
            'remove_embeds', 'remove_wp_head_bloat', 'disable_guest_dashicons',
            'disable_cart_fragments', 'auto_optimize_on_upload', 'generate_webp',
            'keep_image_backups', 'scheduled_malware_scan', 'telegram_enabled',
            'delete_data_on_uninstall',
        ];
        foreach ( $bool_keys as $bk ) {
            if ( array_key_exists( $bk, $input ) ) {
                $out[ $bk ] = ! empty( $input[ $bk ] );
            }
        }

        if ( isset( $input['cache_ttl_hours'] ) ) {
            $out['cache_ttl_hours'] = max( 1, min( 168, (int) $input['cache_ttl_hours'] ) );
        }
        if ( isset( $input['preload_batch_size'] ) ) {
            $out['preload_batch_size'] = max( 2, min( 25, (int) $input['preload_batch_size'] ) );
        }
        if ( isset( $input['delay_js_timeout'] ) ) {
            $out['delay_js_timeout'] = max( 0, min( 15, (int) $input['delay_js_timeout'] ) );
        }
        if ( isset( $input['webp_quality'] ) ) {
            $out['webp_quality'] = max( 50, min( 95, (int) $input['webp_quality'] ) );
        }
        if ( isset( $input['jpeg_quality'] ) ) {
            $out['jpeg_quality'] = max( 55, min( 95, (int) $input['jpeg_quality'] ) );
        }
        if ( isset( $input['max_image_width'] ) ) {
            $out['max_image_width'] = max( 0, min( 4096, (int) $input['max_image_width'] ) );
        }
        if ( isset( $input['telegram_backup_hour'] ) ) {
            $out['telegram_backup_hour'] = max( 0, min( 23, (int) $input['telegram_backup_hour'] ) );
        }

        if ( isset( $input['heartbeat_mode'] ) ) {
            $hb = sanitize_key( $input['heartbeat_mode'] );
            $out['heartbeat_mode'] = in_array( $hb, [ 'throttle', 'disable_front', 'default' ], true ) ? $hb : $defaults['heartbeat_mode'];
        }
        if ( isset( $input['db_auto_cleanup'] ) ) {
            $db = sanitize_key( $input['db_auto_cleanup'] );
            $out['db_auto_cleanup'] = in_array( $db, [ 'off', 'weekly' ], true ) ? $db : $defaults['db_auto_cleanup'];
        }
        if ( isset( $input['telegram_backup_scope'] ) ) {
            $sc = sanitize_key( $input['telegram_backup_scope'] );
            $out['telegram_backup_scope'] = in_array( $sc, [ 'db_only', 'db_and_files' ], true ) ? $sc : $defaults['telegram_backup_scope'];
        }

        foreach ( [ 'never_cache_urls', 'delay_js_excludes', 'defer_js_excludes' ] as $list_key ) {
            if ( isset( $input[ $list_key ] ) ) {
                $lines = preg_split( '/\r\n|\r|\n/', (string) $input[ $list_key ] );
                $clean_lines = [];
                foreach ( $lines as $line ) {
                    $line = trim( sanitize_text_field( $line ) );
                    if ( $line !== '' ) {
                        $clean_lines[] = $line;
                    }
                }
                $out[ $list_key ] = implode( "\n", array_slice( $clean_lines, 0, 80 ) );
            }
        }

        if ( isset( $input['nginx_fastcgi_cache_dir'] ) ) {
            $dir = trim( sanitize_text_field( (string) $input['nginx_fastcgi_cache_dir'] ) );
            $out['nginx_fastcgi_cache_dir'] = $dir !== '' ? rtrim( $dir, '/\\' ) : '';
        }

        if ( isset( $input['telegram_chat_id'] ) ) {
            $out['telegram_chat_id'] = preg_replace( '/[^0-9\-]/', '', trim( (string) $input['telegram_chat_id'] ) );
        }

        if ( array_key_exists( 'telegram_bot_token', $input ) ) {
            $tok = trim( (string) $input['telegram_bot_token'] );
            if ( $tok !== '********' ) {
                $out['telegram_bot_token'] = $tok !== '' ? ZYCOM_Rocket_Crypto::encrypt( $tok ) : '';
            }
        }

        return $out;
    }
}
