<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ZYCOM_Rocket_Admin {

    private static $instance = null;

    public static function instance() {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action( 'admin_menu', [ $this, 'register_menu' ], 57 );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_action( 'in_admin_header', [ $this, 'suppress_foreign_notices' ], 99 );
        add_action( 'admin_bar_menu', [ $this, 'register_admin_bar' ], 100 );
        add_action( 'admin_post_zycom_rocket_bar_action', [ $this, 'handle_admin_bar_action' ] );

        $ajax = [
            'zycom_rocket_save_settings',
            'zycom_rocket_apply_preset',
            'zycom_rocket_purge_cache',
            'zycom_rocket_preload_start',
            'zycom_rocket_preload_step',
            'zycom_rocket_tg_save_confirm',
            'zycom_rocket_tg_backup_now',
            'zycom_rocket_db_clean',
            'zycom_rocket_img_step',
            'zycom_rocket_img_restore',
            'zycom_rocket_img_purge_backups',
            'zycom_rocket_health_run',
            'zycom_rocket_malware_start',
            'zycom_rocket_malware_step',
            'zycom_rocket_malware_snippet',
            'zycom_rocket_malware_whitelist',
            'zycom_rocket_malware_quarantine',
            'zycom_rocket_malware_restore',
            'zycom_rocket_export_settings',
            'zycom_rocket_import_settings',
            'zycom_rocket_reset_settings',
        ];
        foreach ( $ajax as $act ) {
            add_action( 'wp_ajax_' . $act, [ $this, 'dispatch_ajax' ] );
        }
    }

    public function register_menu() {
        add_menu_page(
            'ZYCOM Rocket',
            'ZYCOM Rocket',
            'manage_options',
            'zycom-rocket',
            [ $this, 'render_page' ],
            'dashicons-performance',
            57
        );
    }

    public function suppress_foreign_notices() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( $screen && strpos( (string) $screen->id, 'zycom-rocket' ) !== false ) {
            remove_all_actions( 'admin_notices' );
            remove_all_actions( 'all_admin_notices' );
        }
    }

    public function enqueue_assets( $hook ) {
        if ( $hook !== 'toplevel_page_zycom-rocket' ) {
            return;
        }
        $css = ZYCOM_ROCKET_PATH . 'assets/css/admin.css';
        $js  = ZYCOM_ROCKET_PATH . 'assets/js/admin.js';
        wp_enqueue_style( 'zycom-rocket-admin', ZYCOM_ROCKET_URL . 'assets/css/admin.css', [], file_exists( $css ) ? (string) filemtime( $css ) : ZYCOM_ROCKET_VERSION );
        wp_enqueue_script( 'zycom-rocket-admin', ZYCOM_ROCKET_URL . 'assets/js/admin.js', [], file_exists( $js ) ? (string) filemtime( $js ) : ZYCOM_ROCKET_VERSION, true );
        wp_localize_script( 'zycom-rocket-admin', 'zyRocketCfg', [
            'ajax_url' => admin_url( 'admin-ajax.php' ),
            'nonce'    => wp_create_nonce( 'zycom_rocket_nonce' ),
        ] );
    }

    public function register_admin_bar( $wp_admin_bar ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $wp_admin_bar->add_node( [
            'id'    => 'zycom-rocket-bar',
            'title' => 'ZYCOM Rocket',
            'href'  => admin_url( 'admin.php?page=zycom-rocket' ),
        ] );
        $wp_admin_bar->add_node( [
            'parent' => 'zycom-rocket-bar',
            'id'     => 'zycom-rocket-purge',
            'title'  => 'Purge Cache & Preload',
            'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=zycom_rocket_bar_action&op=purge' ), 'zycom_rocket_bar' ),
        ] );
        $wp_admin_bar->add_node( [
            'parent' => 'zycom-rocket-bar',
            'id'     => 'zycom-rocket-backup',
            'title'  => 'Telegram Backup',
            'href'   => admin_url( 'admin.php?page=zycom-rocket#telegram' ),
        ] );
        $wp_admin_bar->add_node( [
            'parent' => 'zycom-rocket-bar',
            'id'     => 'zycom-rocket-health',
            'title'  => 'Health & Malware',
            'href'   => admin_url( 'admin.php?page=zycom-rocket#health' ),
        ] );
    }

    public function handle_admin_bar_action() {
        if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'zycom_rocket_bar' ) ) {
            wp_die( 'Unauthorized' );
        }
        ZYCOM_Rocket_Cache::instance()->purge_all( 'admin_bar', true, true );
        wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=zycom-rocket' ) );
        exit;
    }

    public function dispatch_ajax() {
        check_ajax_referer( 'zycom_rocket_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied' ], 403 );
        }
        $action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';

        switch ( $action ) {
            case 'zycom_rocket_save_settings':
                $raw     = isset( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : '{}';
                $decoded = json_decode( (string) $raw, true );
                if ( ! is_array( $decoded ) ) {
                    wp_send_json_error( [ 'message' => 'Invalid settings payload' ], 400 );
                }
                $saved = ZYCOM_Rocket_Settings::update( $decoded );
                ZYCOM_Rocket_Cache::sync_dropin_and_config();
                ZYCOM_Rocket_Telegram_Backup::schedule_daily( ! empty( $saved['telegram_enabled'] ), (int) $saved['telegram_backup_hour'] );
                ZYCOM_Rocket_Cache::instance()->purge_all( 'settings_updated', false, false );
                wp_send_json_success( [ 'message' => 'Settings saved and cache refreshed.' ] );
                break;

            case 'zycom_rocket_apply_preset':
                $preset  = isset( $_POST['preset'] ) ? sanitize_key( wp_unslash( $_POST['preset'] ) ) : '';
                $presets = ZYCOM_Rocket_Settings::presets();
                if ( empty( $presets[ $preset ] ) ) {
                    wp_send_json_error( [ 'message' => 'Unknown preset' ], 400 );
                }
                ZYCOM_Rocket_Settings::update( $presets[ $preset ] );
                ZYCOM_Rocket_Cache::sync_dropin_and_config();
                ZYCOM_Rocket_Cache::instance()->purge_all( 'preset_' . $preset, true, false );
                wp_send_json_success( [ 'message' => ucfirst( $preset ) . ' speed profile applied.' ] );
                break;

            case 'zycom_rocket_purge_cache':
                $preload     = ! empty( $_POST['preload'] );
                $flush_obj   = ! empty( $_POST['flush_obj'] );
                ZYCOM_Rocket_Cache::sync_dropin_and_config();
                ZYCOM_Rocket_Cache::instance()->purge_all( 'manual_dashboard', $preload, $flush_obj );
                wp_send_json_success( [
                    'message' => 'Page cache cleared' . ( $flush_obj ? ' (+ object cache)' : '' ) . '.',
                    'stats'   => ZYCOM_Rocket_Cache::instance()->get_cache_stats(),
                ] );
                break;

            case 'zycom_rocket_preload_start':
                $st = ZYCOM_Rocket_Cache::instance()->start_preload( false );
                wp_send_json_success( [ 'state' => $st ] );
                break;

            case 'zycom_rocket_preload_step':
                $st = ZYCOM_Rocket_Cache::instance()->process_preload_batch();
                wp_send_json_success( [
                    'state' => $st,
                    'stats' => ZYCOM_Rocket_Cache::instance()->get_cache_stats(),
                ] );
                break;

            case 'zycom_rocket_tg_save_confirm':
                $raw     = isset( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : '{}';
                $decoded = json_decode( (string) $raw, true );
                if ( ! is_array( $decoded ) ) {
                    wp_send_json_error( [ 'message' => 'Invalid payload' ], 400 );
                }
                $saved = ZYCOM_Rocket_Settings::update( $decoded );
                ZYCOM_Rocket_Telegram_Backup::schedule_daily( ! empty( $saved['telegram_enabled'] ), (int) $saved['telegram_backup_hour'] );
                $res = ZYCOM_Rocket_Telegram_Backup::instance()->verify_and_send_confirmation(
                    $saved['telegram_bot_token'],
                    $saved['telegram_chat_id']
                );
                if ( is_wp_error( $res ) ) {
                    wp_send_json_error( [ 'message' => $res->get_error_message() ], 400 );
                }
                wp_send_json_success( $res );
                break;

            case 'zycom_rocket_tg_backup_now':
                $res = ZYCOM_Rocket_Telegram_Backup::instance()->run_backup_now();
                if ( is_wp_error( $res ) ) {
                    wp_send_json_error( [
                        'message' => $res->get_error_message(),
                        'logs'    => ZYCOM_Rocket_Telegram_Backup::instance()->get_logs(),
                    ], 400 );
                }
                wp_send_json_success( [
                    'message' => $res['message'],
                    'logs'    => ZYCOM_Rocket_Telegram_Backup::instance()->get_logs(),
                ] );
                break;

            case 'zycom_rocket_db_clean':
                $target = isset( $_POST['target'] ) ? sanitize_key( wp_unslash( $_POST['target'] ) ) : 'all';
                wp_send_json_success( ZYCOM_Rocket_DB::instance()->clean( $target ) );
                break;

            case 'zycom_rocket_img_step':
                wp_send_json_success( ZYCOM_Rocket_Images::instance()->optimize_batch( 6 ) );
                break;

            case 'zycom_rocket_img_restore':
                $n = ZYCOM_Rocket_Images::instance()->restore_all_backups();
                wp_send_json_success( [
                    'message' => "Restored {$n} original images.",
                    'stats'   => ZYCOM_Rocket_Images::instance()->get_stats(),
                ] );
                break;

            case 'zycom_rocket_img_purge_backups':
                $n = ZYCOM_Rocket_Images::instance()->purge_backups();
                wp_send_json_success( [
                    'message' => "Deleted {$n} backup files.",
                    'stats'   => ZYCOM_Rocket_Images::instance()->get_stats(),
                ] );
                break;

            case 'zycom_rocket_health_run':
                wp_send_json_success( ZYCOM_Rocket_Health::instance()->run_all_checks() );
                break;

            case 'zycom_rocket_malware_start':
                wp_send_json_success( ZYCOM_Rocket_Malware::instance()->start_scan() );
                break;

            case 'zycom_rocket_malware_step':
                wp_send_json_success( ZYCOM_Rocket_Malware::instance()->process_scan_step( 90 ) );
                break;

            case 'zycom_rocket_malware_snippet':
                $file = isset( $_POST['file'] ) ? sanitize_text_field( wp_unslash( $_POST['file'] ) ) : '';
                $line = isset( $_POST['line'] ) ? (int) $_POST['line'] : 1;
                wp_send_json_success( ZYCOM_Rocket_Malware::instance()->get_file_snippet( $file, $line ) );
                break;

            case 'zycom_rocket_malware_whitelist':
                $file = isset( $_POST['file'] ) ? sanitize_text_field( wp_unslash( $_POST['file'] ) ) : '';
                $ok   = ZYCOM_Rocket_Malware::instance()->whitelist_file( $file );
                wp_send_json_success( [ 'ok' => $ok, 'message' => $ok ? 'File ignored.' : 'Could not whitelist file.' ] );
                break;

            case 'zycom_rocket_malware_quarantine':
                $file = isset( $_POST['file'] ) ? sanitize_text_field( wp_unslash( $_POST['file'] ) ) : '';
                $res  = ZYCOM_Rocket_Malware::instance()->quarantine_file( $file );
                if ( empty( $res['ok'] ) ) {
                    wp_send_json_error( $res, 400 );
                }
                wp_send_json_success( $res );
                break;

            case 'zycom_rocket_malware_restore':
                $qname = isset( $_POST['qname'] ) ? sanitize_file_name( wp_unslash( $_POST['qname'] ) ) : '';
                $res   = ZYCOM_Rocket_Malware::instance()->restore_quarantined( $qname );
                if ( empty( $res['ok'] ) ) {
                    wp_send_json_error( $res, 400 );
                }
                wp_send_json_success( $res );
                break;

            case 'zycom_rocket_export_settings':
                $s = ZYCOM_Rocket_Settings::get_all( false );
                foreach ( ZYCOM_Rocket_Settings::get_secret_keys() as $sk ) {
                    unset( $s[ $sk ] );
                }
                wp_send_json_success( [ 'json' => wp_json_encode( $s, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ] );
                break;

            case 'zycom_rocket_import_settings':
                $raw     = isset( $_POST['json'] ) ? wp_unslash( $_POST['json'] ) : '';
                $decoded = json_decode( (string) $raw, true );
                if ( ! is_array( $decoded ) ) {
                    wp_send_json_error( [ 'message' => 'Invalid JSON' ], 400 );
                }
                ZYCOM_Rocket_Settings::update( $decoded );
                ZYCOM_Rocket_Cache::sync_dropin_and_config();
                wp_send_json_success( [ 'message' => 'Settings imported.' ] );
                break;

            case 'zycom_rocket_reset_settings':
                $defs = ZYCOM_Rocket_Settings::defaults();
                ZYCOM_Rocket_Settings::update( $defs );
                ZYCOM_Rocket_Cache::sync_dropin_and_config();
                wp_send_json_success( [ 'message' => 'Settings reset to defaults.' ] );
                break;

            default:
                wp_send_json_error( [ 'message' => 'Unknown action' ], 400 );
        }
    }

    private function toggle( $name, $label, $checked, $hint = '' ) {
        echo '<label class="zyr-switch-row">';
        echo '<span class="zyr-switch-text"><strong>' . esc_html( $label ) . '</strong>' . ( $hint ? '<small>' . esc_html( $hint ) . '</small>' : '' ) . '</span>';
        echo '<span class="zyr-switch"><input type="checkbox" name="' . esc_attr( $name ) . '" ' . checked( ! empty( $checked ), true, false ) . '><span class="zyr-slider"></span></span>';
        echo '</label>';
    }

    public function render_page() {
        $s      = ZYCOM_Rocket_Settings::get_all( true );
        $cstats = ZYCOM_Rocket_Cache::instance()->get_cache_stats();
        $istats = ZYCOM_Rocket_Images::instance()->get_stats();
        $dstats = ZYCOM_Rocket_DB::instance()->get_counts();
        $tlogs  = ZYCOM_Rocket_Telegram_Backup::instance()->get_logs();
        $mrep   = ZYCOM_Rocket_Malware::instance()->get_last_report();
        $tg_set = ! empty( $s['telegram_bot_token'] ) && ! empty( $s['telegram_chat_id'] );
        $tok_mask = ! empty( $s['telegram_bot_token'] ) ? '********' : '';

        echo '<div class="wrap zyr-wrap">';
        echo '<div id="zyr-toast" class="zyr-toast" role="status" aria-live="polite"></div>';

        // Header
        echo '<div class="zyr-topbar">';
        echo '<div class="zyr-brand">';
        echo '<div class="zyr-logo" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none"><path d="M13 2L4 14h7l-1 8 9-12h-7l1-8z" fill="#0F766E"/></svg></div>';
        echo '<div><div class="zyr-title-row"><h1>ZYCOM Rocket</h1><span class="zyr-ver">v' . esc_html( ZYCOM_ROCKET_VERSION ) . '</span></div>';
        echo '<p class="zyr-sub">Page cache, script &amp; image speed tools, site health, and daily Telegram backups.</p></div></div>';
        echo '<div class="zyr-top-actions">';
        echo '<span class="zyr-pill-status ' . ( $cstats['dropin_active'] ? 'ok' : 'warn' ) . '">' . ( $cstats['dropin_active'] ? 'Cache Active' : 'Cache Off' ) . '</span>';
        echo '<button type="button" id="zyr-top-purge" class="zyr-btn zyr-btn-primary">Purge Cache</button>';
        echo '<button type="button" id="zyr-top-preload" class="zyr-btn zyr-btn-ghost">Warm Cache</button>';
        echo '</div></div>';

        // Navigation Tabs
        echo '<nav class="zyr-tabs" aria-label="ZYCOM Rocket Tabs">';
        $tabs = [
            'overview' => 'Overview',
            'speed'    => 'Cache & Speed',
            'telegram' => 'Telegram Backup',
            'media'    => 'Images & DB',
            'health'   => 'Health & Security',
            'tools'    => 'Tools & Sync',
        ];
        foreach ( $tabs as $tk => $tl ) {
            echo '<button type="button" class="zyr-tab' . ( $tk === 'overview' ? ' active' : '' ) . '" data-tab="' . esc_attr( $tk ) . '">' . esc_html( $tl ) . '</button>';
        }
        echo '</nav>';

        // TAB 1: OVERVIEW
        echo '<section id="tab-overview" class="zyr-panel active">';
        echo '<div class="zyr-kpis">';
        echo '<div class="zyr-kpi"><span>Cached Pages</span><strong id="zyr-kpi-files">' . (int) $cstats['cached_files'] . '</strong><small id="zyr-kpi-size">' . esc_html( $cstats['cached_human'] ) . ' on disk</small></div>';
        echo '<div class="zyr-kpi"><span>Images Optimized</span><strong id="zyr-kpi-imgs">' . (int) $istats['optimized'] . ' / ' . (int) $istats['total_images'] . '</strong><small>' . esc_html( $istats['saved_human'] ) . ' saved</small></div>';
        echo '<div class="zyr-kpi"><span>DB Cleanable</span><strong id="zyr-kpi-db">' . (int) $dstats['total'] . '</strong><small>Revisions, transients, logs</small></div>';
        echo '<div class="zyr-kpi"><span>Telegram Backup</span><strong>' . ( $tg_set && ! empty( $s['telegram_enabled'] ) ? 'Scheduled' : ( $tg_set ? 'Paused' : 'Not Set' ) ) . '</strong><small>' . ( ! empty( $tlogs[0]['time'] ) ? 'Last: ' . esc_html( gmdate( 'M j, H:i', $tlogs[0]['time'] ) ) . ' UTC' : 'No backup sent yet' ) . '</small></div>';
        echo '</div>';

        echo '<div class="zyr-grid-2">';
        echo '<div class="zyr-card"><h2>One-Click Speed Presets</h2><p class="zyr-hint-top">Pick a preset to match your theme and checkout plugins. You can fine-tune individual toggles anytime under <strong>Cache &amp; Speed</strong>.</p>';
        echo '<div class="zyr-preset-grid">';
        echo '<div class="zyr-preset"><strong>Safe</strong><small>Page cache, HTML/CSS minify, lazy load, YouTube facade, hero priority. Zero JS rewriting.</small><button type="button" class="zyr-btn zyr-btn-ghost zyr-preset-btn" data-preset="safe">Apply Safe</button></div>';
        echo '<div class="zyr-preset rec"><strong>Recommended</strong><small>Adds safe JS Defer, disables Woo cart fragments outside cart/checkout, instant hover prefetch.</small><button type="button" class="zyr-btn zyr-btn-primary zyr-preset-btn" data-preset="recommended">Apply Recommended</button></div>';
        echo '<div class="zyr-preset"><strong>Maximum Speed</strong><small>Adds Delay JS until first tap/scroll and Async CSS. Test checkout after enabling.</small><button type="button" class="zyr-btn zyr-btn-ghost zyr-preset-btn" data-preset="max">Apply Maximum</button></div>';
        echo '</div></div>';

        echo '<div class="zyr-card"><h2>Cache Preloader &amp; Quick Actions</h2>';
        echo '<div class="zyr-btn-row">';
        echo '<button type="button" id="zyr-btn-purge-all" class="zyr-btn zyr-btn-ghost">Purge Disk + Object Cache</button>';
        echo '<button type="button" id="zyr-btn-preload-run" class="zyr-btn zyr-btn-primary">Preload Pages Now</button>';
        echo '</div>';
        echo '<div id="zyr-preload-wrap" class="zyr-progress-wrap" style="display:none"><div class="zyr-bar"><div id="zyr-preload-fill" class="zyr-fill"></div></div><p id="zyr-preload-meta" class="zyr-hint"></p></div>';
        echo '<div class="zyr-status-list">';
        echo '<div><span>Drop-in (<code>advanced-cache.php</code>):</span><strong>' . ( $cstats['dropin_active'] ? 'Active' : 'Inactive' ) . '</strong></div>';
        echo '<div><span><code>WP_CACHE</code> Constant:</span><strong>' . ( $cstats['wp_cache_on'] ? 'Enabled' : 'Disabled (Check wp-config.php)' ) . '</strong></div>';
        echo '<div><span>Cache Directory Writable:</span><strong>' . ( $cstats['writable'] ? 'Yes' : 'No' ) . '</strong></div>';
        echo '</div></div></div>';
        echo '</section>';

        // TAB 2: CACHE & SPEED
        echo '<section id="tab-speed" class="zyr-panel"><form class="zyr-settings-form">';
        echo '<div class="zyr-grid-2">';

        echo '<div class="zyr-card"><h2>Page Cache &amp; Preload</h2>';
        $this->toggle( 'page_cache_enabled', 'Static Page Cache (Gzip + HTML)', $s['page_cache_enabled'], 'Serves cached pages directly before WordPress loads.' );
        $this->toggle( 'mobile_cache_split', 'Separate Mobile Cache', $s['mobile_cache_split'], 'Keeps separate cache files for mobile phones and desktops.' );
        $this->toggle( 'auto_purge_on_save', 'Auto-Purge on Post / Product / Menu Save', $s['auto_purge_on_save'] );
        $this->toggle( 'auto_purge_on_woo_stock', 'Auto-Purge on WooCommerce Stock Change', $s['auto_purge_on_woo_stock'] );
        $this->toggle( 'auto_preload_after_purge', 'Warm Cache Automatically After Purge', $s['auto_preload_after_purge'] );
        $this->toggle( 'auto_preload_schedule', 'Scheduled Background Preload (Every 6h)', $s['auto_preload_schedule'] );
        $this->toggle( 'preload_mobile_ua', 'Preload Both Desktop & Mobile', $s['preload_mobile_ua'] );
        $this->toggle( 'preload_include_products', 'Include WooCommerce Products in Preload', $s['preload_include_products'] );
        echo '<div class="zyr-field-row">';
        echo '<div class="zyr-field"><label>Cache Lifespan (Hours)</label><input type="number" name="cache_ttl_hours" min="1" max="168" value="' . (int) $s['cache_ttl_hours'] . '"></div>';
        echo '<div class="zyr-field"><label>Preload Batch Size</label><input type="number" name="preload_batch_size" min="2" max="25" value="' . (int) $s['preload_batch_size'] . '"></div>';
        echo '</div>';
        echo '<div class="zyr-field"><label>Never Cache URLs (one path per line)</label><textarea name="never_cache_urls" rows="4">' . esc_textarea( $s['never_cache_urls'] ) . '</textarea></div>';
        echo '</div>';

        echo '<div class="zyr-card"><h2>JavaScript, CSS &amp; Media Speed</h2>';
        $this->toggle( 'delay_js_enabled', 'Delay JavaScript Until First Interaction', $s['delay_js_enabled'], 'Holds analytics, pixels, and non-essential scripts until scroll/tap.' );
        echo '<div class="zyr-field"><label>Fallback Delay Timeout (Seconds, 0 = wait for interaction only)</label><input type="number" name="delay_js_timeout" min="0" max="15" value="' . (int) $s['delay_js_timeout'] . '"></div>';
        echo '<div class="zyr-field"><label>Delay JS Safe Exclusions (one keyword per line)</label><textarea name="delay_js_excludes" rows="3">' . esc_textarea( $s['delay_js_excludes'] ) . '</textarea></div>';
        $this->toggle( 'defer_js_enabled', 'Defer Non-Critical Scripts', $s['defer_js_enabled'] );
        echo '<div class="zyr-field"><label>Defer JS Exclusions</label><textarea name="defer_js_excludes" rows="2">' . esc_textarea( $s['defer_js_excludes'] ) . '</textarea></div>';
        $this->toggle( 'minify_css_enabled', 'Minify Inline CSS', $s['minify_css_enabled'] );
        $this->toggle( 'async_css_enabled', 'Load Stylesheets Asynchronously', $s['async_css_enabled'], 'Test layout visually after enabling.' );
        $this->toggle( 'optimize_google_fonts', 'Force font-display=swap on Google Fonts', $s['optimize_google_fonts'] );
        $this->toggle( 'lcp_fetchpriority_hero', 'Prioritize Hero Image (fetchpriority="high")', $s['lcp_fetchpriority_hero'] );
        $this->toggle( 'lazy_load_images', 'Lazy-Load Below-the-Fold Images & Iframes', $s['lazy_load_images'] );
        $this->toggle( 'add_missing_img_dims', 'Add Missing Image Width & Height (Reduce CLS)', $s['add_missing_img_dims'] );
        $this->toggle( 'youtube_facade', 'Replace YouTube Embeds with Click-to-Play Preview', $s['youtube_facade'] );
        $this->toggle( 'dynamic_preconnect', 'Auto-Add Preconnect Hints for External Scripts', $s['dynamic_preconnect'] );
        $this->toggle( 'instant_prefetch', 'Instant Page Prefetch on Link Hover', $s['instant_prefetch'] );
        $this->toggle( 'minify_html', 'Safe HTML Minification', $s['minify_html'] );
        $this->toggle( 'remove_emojis', 'Disable WordPress Emoji Scripts', $s['remove_emojis'] );
        $this->toggle( 'remove_embeds', 'Disable oEmbed Discovery Scripts', $s['remove_embeds'] );
        $this->toggle( 'remove_wp_head_bloat', 'Clean Unused WP Head Meta Tags', $s['remove_wp_head_bloat'] );
        $this->toggle( 'disable_guest_dashicons', 'Hide Dashicons CSS for Logged-Out Visitors', $s['disable_guest_dashicons'] );
        $this->toggle( 'disable_cart_fragments', 'Disable WooCommerce Cart Fragments Outside Cart/Checkout', $s['disable_cart_fragments'] );
        echo '<div class="zyr-field"><label>Heartbeat Control</label><select name="heartbeat_mode">';
        echo '<option value="throttle" ' . selected( $s['heartbeat_mode'], 'throttle', false ) . '>Throttle to 60s</option>';
        echo '<option value="disable_front" ' . selected( $s['heartbeat_mode'], 'disable_front', false ) . '>Disable on Frontend + Throttle Admin</option>';
        echo '<option value="default" ' . selected( $s['heartbeat_mode'], 'default', false ) . '>WordPress Default</option>';
        echo '</select></div>';
        echo '</div>';

        echo '</div><div class="zyr-save-bar"><button type="submit" class="zyr-btn zyr-btn-primary zyr-btn-lg">Save Cache &amp; Speed Settings</button></div></form></section>';

        // TAB 3: TELEGRAM BACKUP
        echo '<section id="tab-telegram" class="zyr-panel">';
        echo '<div class="zyr-grid-2">';
        echo '<div class="zyr-card"><h2>Daily Telegram Backup Setup</h2>';
        echo '<ol class="zyr-steps"><li>Open <strong>@BotFather</strong> in Telegram, send <code>/newbot</code>, and copy the <strong>Bot Token</strong>.</li><li>Open <strong>@userinfobot</strong> to get your numeric <strong>Chat ID</strong>, then open your new bot and tap <strong>Start</strong>.</li><li>Paste both below and click <strong>Save &amp; Send Confirmation</strong>.</li></ol>';
        echo '<form id="zyr-tg-form">';
        $this->toggle( 'telegram_enabled', 'Enable Daily Automatic Telegram Backup', $s['telegram_enabled'], 'Streams a low-RAM gzipped backup and cleans up temp files immediately.' );
        echo '<div class="zyr-field"><label>Telegram Bot Token</label><input type="password" name="telegram_bot_token" value="' . esc_attr( $tok_mask ) . '" placeholder="123456789:AAH..."></div>';
        echo '<div class="zyr-field"><label>Telegram Chat ID</label><input type="text" name="telegram_chat_id" value="' . esc_attr( $s['telegram_chat_id'] ) . '" placeholder="123456789 or -100..."></div>';
        echo '<div class="zyr-field-row">';
        echo '<div class="zyr-field"><label>Daily Time (Site Hour 0–23)</label><input type="number" name="telegram_backup_hour" min="0" max="23" value="' . (int) $s['telegram_backup_hour'] . '"></div>';
        echo '<div class="zyr-field"><label>Backup Scope</label><select name="telegram_backup_scope"><option value="db_only" ' . selected( $s['telegram_backup_scope'], 'db_only', false ) . '>Database Only (.sql.gz — Lowest RAM)</option><option value="db_and_files" ' . selected( $s['telegram_backup_scope'], 'db_and_files', false ) . '>Database + Themes &amp; Plugins (under 48 MB)</option></select></div>';
        echo '</div>';
        echo '<div class="zyr-btn-row"><button type="submit" class="zyr-btn zyr-btn-primary">Save &amp; Send Confirmation</button>';
        echo '<button type="button" id="zyr-tg-now" class="zyr-btn zyr-btn-ghost">Send Backup Now</button></div>';
        echo '</form></div>';

        echo '<div class="zyr-card"><h2>Recent Telegram Backups</h2><div id="zyr-tg-logs">';
        if ( empty( $tlogs ) ) {
            echo '<p class="zyr-hint">No backups sent yet. Connect your bot on the left and click <strong>Send Backup Now</strong> to test.</p>';
        } else {
            echo '<div class="zyr-table-wrap"><table class="zyr-table"><thead><tr><th>Time (UTC)</th><th>Scope</th><th>Size</th><th>Result</th></tr></thead><tbody>';
            foreach ( $tlogs as $lg ) {
                echo '<tr><td data-label="Time">' . esc_html( gmdate( 'Y-m-d H:i', (int) $lg['time'] ) ) . '</td><td data-label="Scope">' . esc_html( $lg['scope'] ) . '</td><td data-label="Size">' . esc_html( $lg['size'] ) . '</td><td data-label="Result"><span class="zyr-badge ' . ( ! empty( $lg['ok'] ) ? 'ok' : 'fail' ) . '">' . esc_html( $lg['message'] ) . '</span></td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div></div></div></section>';

        // TAB 4: IMAGES & DB
        echo '<section id="tab-media" class="zyr-panel">';
        echo '<div class="zyr-grid-2">';
        echo '<div class="zyr-card"><h2>Image &amp; WebP Optimizer</h2>';
        echo '<p class="zyr-hint-top">Engine: <strong>' . esc_html( strtoupper( $istats['webp_engine'] ) ) . '</strong> &middot; Backups stored: <strong>' . esc_html( $istats['backup_human'] ) . '</strong></p>';
        echo '<form class="zyr-settings-form">';
        $this->toggle( 'auto_optimize_on_upload', 'Optimize New Uploads Automatically', $s['auto_optimize_on_upload'] );
        $this->toggle( 'generate_webp', 'Create WebP Copies', $s['generate_webp'] );
        $this->toggle( 'keep_image_backups', 'Keep Original Image Backups', $s['keep_image_backups'] );
        echo '<div class="zyr-field-row">';
        echo '<div class="zyr-field"><label>WebP Quality</label><input type="number" name="webp_quality" min="50" max="95" value="' . (int) $s['webp_quality'] . '"></div>';
        echo '<div class="zyr-field"><label>JPEG Quality</label><input type="number" name="jpeg_quality" min="55" max="95" value="' . (int) $s['jpeg_quality'] . '"></div>';
        echo '<div class="zyr-field"><label>Max Width (px, 0=off)</label><input type="number" name="max_image_width" min="0" max="4096" value="' . (int) $s['max_image_width'] . '"></div>';
        echo '</div>';
        echo '<div class="zyr-btn-row"><button type="submit" class="zyr-btn zyr-btn-ghost">Save Image Settings</button>';
        echo '<button type="button" id="zyr-img-run" class="zyr-btn zyr-btn-primary">Optimize Remaining (' . (int) $istats['remaining'] . ')</button>';
        echo '<button type="button" id="zyr-img-restore" class="zyr-btn zyr-btn-ghost">Restore Originals</button>';
        echo '<button type="button" id="zyr-img-purge-bk" class="zyr-btn zyr-btn-danger">Delete Backups</button></div>';
        echo '<div id="zyr-img-wrap" class="zyr-progress-wrap" style="display:none"><div class="zyr-bar"><div id="zyr-img-fill" class="zyr-fill"></div></div><p id="zyr-img-meta" class="zyr-hint"></p></div>';
        echo '</form></div>';

        echo '<div class="zyr-card"><h2>Database Cleanup</h2>';
        echo '<form class="zyr-settings-form" style="margin-bottom:12px"><div class="zyr-field-row"><div class="zyr-field"><label>Automatic Weekly Cleanup</label><select name="db_auto_cleanup"><option value="weekly" ' . selected( $s['db_auto_cleanup'], 'weekly', false ) . '>Weekly</option><option value="off" ' . selected( $s['db_auto_cleanup'], 'off', false ) . '>Manual Only</option></select></div><div class="zyr-field" style="display:flex;align-items:flex-end"><button type="submit" class="zyr-btn zyr-btn-ghost">Save Schedule</button></div></div></form>';
        $db_rows = [
            'revisions'          => 'Post Revisions',
            'auto_drafts'        => 'Auto-Drafts',
            'trashed_posts'      => 'Trashed Posts',
            'spam_comments'      => 'Spam & Trashed Comments',
            'expired_transients' => 'Expired Transients',
            'orphaned_postmeta'  => 'Orphaned Post Meta',
            'woo_sessions'       => 'Expired WooCommerce Sessions',
            'action_scheduler'   => 'Old Action Scheduler Logs',
        ];
        echo '<div class="zyr-table-wrap"><table class="zyr-table"><thead><tr><th>Item</th><th>Count</th><th>Action</th></tr></thead><tbody>';
        foreach ( $db_rows as $dk => $dl ) {
            echo '<tr><td data-label="Item">' . esc_html( $dl ) . '</td><td data-label="Count" id="zyr-db-' . esc_attr( $dk ) . '">' . (int) $dstats[ $dk ] . '</td><td data-label="Action"><button type="button" class="zyr-btn zyr-btn-xs zyr-btn-ghost zyr-db-btn" data-target="' . esc_attr( $dk ) . '">Clean</button></td></tr>';
        }
        echo '</tbody></table></div>';
        echo '<div style="margin-top:12px"><button type="button" class="zyr-btn zyr-btn-primary zyr-db-btn" data-target="all">Clean All Items (' . (int) $dstats['total'] . ')</button></div>';
        echo '</div></div></section>';

        // TAB 5: HEALTH & SECURITY
        echo '<section id="tab-health" class="zyr-panel">';
        echo '<div class="zyr-grid-2">';
        echo '<div class="zyr-card"><h2>Site Health &amp; Autoload</h2><button type="button" id="zyr-health-run" class="zyr-btn zyr-btn-primary">Run Health Checks</button><div id="zyr-health-out" class="zyr-health-out"><p class="zyr-hint">Click above to inspect live cache headers, OPcache, cron, autoload size, and uploads security.</p></div></div>';
        echo '<div class="zyr-card"><h2>Core Integrity &amp; Malware Scanner</h2>';
        echo '<div class="zyr-btn-row"><button type="button" id="zyr-mw-run" class="zyr-btn zyr-btn-primary">Run Full Scan</button><span id="zyr-mw-summary" class="zyr-hint">' . ( $mrep['scanned_at'] ? ( (int) $mrep['critical'] . ' Critical, ' . (int) $mrep['warnings'] . ' Warnings' ) : 'Not scanned yet' ) . '</span></div>';
        echo '<div id="zyr-mw-wrap" class="zyr-progress-wrap" style="display:none"><div class="zyr-bar"><div id="zyr-mw-fill" class="zyr-fill"></div></div><p id="zyr-mw-meta" class="zyr-hint"></p></div>';
        echo '<div id="zyr-mw-results"></div>';
        if ( ! empty( $mrep['quarantined'] ) ) {
            echo '<h3 class="zyr-sub-h">Quarantined Files</h3><div class="zyr-table-wrap"><table class="zyr-table"><tbody>';
            foreach ( $mrep['quarantined'] as $qf ) {
                echo '<tr><td data-label="File"><code>' . esc_html( $qf['original_rel'] ) . '</code></td><td data-label="Action"><button type="button" class="zyr-btn zyr-btn-xs zyr-btn-ghost zyr-mw-restore" data-qname="' . esc_attr( $qf['name'] ) . '">Restore</button></td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div></div></section>';

        // TAB 6: TOOLS & SYNC
        echo '<section id="tab-tools" class="zyr-panel">';
        echo '<div class="zyr-grid-2">';
        echo '<div class="zyr-card"><h2>Server &amp; Uninstall Options</h2><form class="zyr-settings-form">';
        echo '<div class="zyr-field"><label>Optional Nginx FastCGI Cache Path (VPS only)</label><input type="text" name="nginx_fastcgi_cache_dir" value="' . esc_attr( $s['nginx_fastcgi_cache_dir'] ) . '" placeholder="/var/cache/nginx/mysite"></div>';
        $this->toggle( 'scheduled_malware_scan', 'Daily Background Malware Scan', $s['scheduled_malware_scan'] );
        $this->toggle( 'delete_data_on_uninstall', 'Delete Settings & Logs on Uninstall', $s['delete_data_on_uninstall'] );
        echo '<button type="submit" class="zyr-btn zyr-btn-primary">Save Options</button></form></div>';

        echo '<div class="zyr-card"><h2>Export / Import Settings</h2>';
        echo '<div class="zyr-btn-row" style="margin-bottom:10px"><button type="button" id="zyr-export-btn" class="zyr-btn zyr-btn-ghost">Export JSON</button><button type="button" id="zyr-import-btn" class="zyr-btn zyr-btn-ghost">Import JSON</button><button type="button" id="zyr-reset-btn" class="zyr-btn zyr-btn-danger">Reset Defaults</button></div>';
        echo '<textarea id="zyr-settings-json" rows="7" style="width:100%;font-family:monospace;font-size:12px" placeholder="Exported JSON appears here (Bot Token is excluded for safety)."></textarea>';
        echo '</div></div></section>';

        // Code Snippet Modal
        echo '<div id="zyr-modal" class="zyr-modal"><div class="zyr-modal-box"><div class="zyr-modal-head"><strong id="zyr-modal-title">File Preview</strong><button type="button" id="zyr-modal-close" class="zyr-btn zyr-btn-xs zyr-btn-ghost">Close</button></div><div id="zyr-modal-body" class="zyr-modal-body"></div></div></div>';
        echo '</div>';
    }
}
