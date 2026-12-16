<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ZYCOM_Rocket_Frontend {

    private static $instance = null;

    public static function instance() {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $opts = ZYCOM_Rocket_Settings::get_all();

        if ( ! empty( $opts['remove_emojis'] ) ) {
            add_action( 'init', [ $this, 'disable_emojis' ] );
        }
        if ( ! empty( $opts['remove_embeds'] ) ) {
            add_action( 'init', [ $this, 'disable_embeds' ], 99 );
        }
        if ( ! empty( $opts['remove_wp_head_bloat'] ) ) {
            add_action( 'init', [ $this, 'clean_wp_head' ] );
        }
        if ( ! empty( $opts['disable_guest_dashicons'] ) ) {
            add_action( 'wp_enqueue_scripts', [ $this, 'disable_dashicons_for_guests' ], 100 );
        }
        if ( ! empty( $opts['disable_cart_fragments'] ) ) {
            add_action( 'wp_enqueue_scripts', [ $this, 'disable_cart_fragments' ], 100 );
        }

        if ( $opts['heartbeat_mode'] === 'throttle' ) {
            add_filter( 'heartbeat_settings', [ $this, 'throttle_heartbeat' ] );
        } elseif ( $opts['heartbeat_mode'] === 'disable_front' ) {
            add_filter( 'heartbeat_settings', [ $this, 'throttle_heartbeat' ] );
            add_action( 'wp_enqueue_scripts', [ $this, 'disable_frontend_heartbeat' ], 99 );
        }

        if ( ! empty( $opts['defer_js_enabled'] ) ) {
            add_filter( 'script_loader_tag', [ $this, 'maybe_defer_script' ], 20, 3 );
        }
        if ( ! empty( $opts['async_css_enabled'] ) ) {
            add_filter( 'style_loader_tag', [ $this, 'maybe_async_style' ], 20, 4 );
        }

        // Start frontend HTML buffer slightly after cache capture (priority 5).
        add_action( 'template_redirect', [ $this, 'start_output_buffer' ], 5 );
    }

    public function disable_emojis() {
        remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
        remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
        remove_action( 'wp_print_styles', 'print_emoji_styles' );
        remove_action( 'admin_print_styles', 'print_emoji_styles' );
        remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
        remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );
        remove_filter( 'wp_mail', 'wp_staticize_emoji_for_email' );
        add_filter( 'emoji_svg_url', '__return_false' );
    }

    public function disable_embeds() {
        remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
        remove_action( 'wp_head', 'wp_oembed_add_host_js' );
        remove_filter( 'oembed_dataparse', 'wp_filter_oembed_result', 10 );
        if ( ! is_admin() ) {
            wp_deregister_script( 'wp-embed' );
        }
    }

    public function clean_wp_head() {
        remove_action( 'wp_head', 'rsd_link' );
        remove_action( 'wp_head', 'wlwmanifest_link' );
        remove_action( 'wp_head', 'wp_shortlink_wp_head' );
        remove_action( 'wp_head', 'wp_generator' );
    }

    public function disable_dashicons_for_guests() {
        if ( ! is_user_logged_in() ) {
            wp_dequeue_style( 'dashicons' );
        }
    }

    public function disable_cart_fragments() {
        if ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() ) ) {
            return;
        }
        wp_dequeue_script( 'wc-cart-fragments' );
    }

    public function throttle_heartbeat( $settings ) {
        $settings['interval'] = 60;
        return $settings;
    }

    public function disable_frontend_heartbeat() {
        if ( ! is_admin() ) {
            wp_deregister_script( 'heartbeat' );
        }
    }

    private function should_optimize_request() {
        if ( is_admin() || is_feed() || is_embed() || wp_doing_ajax() || wp_doing_cron() ) {
            return false;
        }
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
            return false;
        }
        if ( isset( $_GET['wc-ajax'] ) || isset( $_GET['elementor-preview'] ) || isset( $_GET['customize_changeset_uuid'] ) || isset( $_GET['bricks'] ) ) {
            return false;
        }
        return strtoupper( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) === 'GET';
    }

    private function matches_list( $haystack, $setting_key ) {
        $lines = array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) ZYCOM_Rocket_Settings::get( $setting_key, '' ) ) ) );
        foreach ( $lines as $needle ) {
            if ( $needle !== '' && stripos( $haystack, $needle ) !== false ) {
                return true;
            }
        }
        return false;
    }

    public function maybe_defer_script( $tag, $handle, $src ) {
        if ( ! $this->should_optimize_request() || is_user_logged_in() ) {
            return $tag;
        }
        if ( strpos( $tag, 'defer' ) !== false || strpos( $tag, 'async' ) !== false || strpos( $tag, 'type="module"' ) !== false ) {
            return $tag;
        }
        if ( $this->matches_list( $handle . ' ' . $src, 'defer_js_excludes' ) ) {
            return $tag;
        }
        if ( function_exists( 'wp_scripts' ) ) {
            $after = wp_scripts()->get_data( $handle, 'after' );
            if ( ! empty( $after ) ) {
                return $tag;
            }
        }
        return preg_replace( '/<script\b/i', '<script defer', $tag, 1 );
    }

    public function maybe_async_style( $html, $handle, $href, $media ) {
        if ( ! $this->should_optimize_request() || is_user_logged_in() ) {
            return $html;
        }
        if ( function_exists( 'is_checkout' ) && is_checkout() ) {
            return $html;
        }
        if ( in_array( $handle, [ 'admin-bar', 'dashicons' ], true ) || strpos( $html, 'onload=' ) !== false ) {
            return $html;
        }
        if ( $media !== 'all' && $media !== '' ) {
            return $html;
        }
        $async = preg_replace( "/media=['\"]all['\"]/i", 'media="print" onload="this.media=\'all\';this.onload=null;"', $html, 1 );
        return is_string( $async ) ? $async . '<noscript>' . $html . '</noscript>' : $html;
    }

    public function start_output_buffer() {
        if ( ! $this->should_optimize_request() ) {
            return;
        }
        ob_start( [ $this, 'process_html' ] );
    }

    public function process_html( $html ) {
        if ( ! is_string( $html ) || strlen( $html ) < 256 ) {
            return $html;
        }
        if ( stripos( $html, '<html' ) === false || stripos( $html, '</body>' ) === false ) {
            return $html;
        }

        $opts = ZYCOM_Rocket_Settings::get_all();

        if ( ! empty( $opts['optimize_google_fonts'] ) ) {
            $html = $this->optimize_google_fonts_in_html( $html );
        }

        if ( ! empty( $opts['youtube_facade'] ) ) {
            $html = $this->replace_youtube_with_facade( $html );
        }

        if ( ! empty( $opts['lazy_load_images'] ) || ! empty( $opts['lcp_fetchpriority_hero'] ) || ! empty( $opts['add_missing_img_dims'] ) ) {
            $html = $this->optimize_images_in_html(
                $html,
                ! empty( $opts['lazy_load_images'] ),
                ! empty( $opts['lcp_fetchpriority_hero'] ),
                ! empty( $opts['add_missing_img_dims'] )
            );
        }

        if ( ! empty( $opts['dynamic_preconnect'] ) ) {
            $html = $this->inject_dynamic_preconnects( $html );
        }

        if ( ! empty( $opts['delay_js_enabled'] ) && ! is_user_logged_in() && ! ( function_exists( 'is_checkout' ) && is_checkout() ) ) {
            $html = $this->delay_scripts_in_html( $html, (int) ( $opts['delay_js_timeout'] ?? 5 ) );
        }

        if ( ! empty( $opts['instant_prefetch'] ) ) {
            $html = $this->inject_instant_prefetch( $html );
        }

        if ( ! empty( $opts['minify_css_enabled'] ) ) {
            $html = $this->minify_inline_styles( $html );
        }

        if ( ! empty( $opts['minify_html'] ) ) {
            $html = $this->safe_minify_html( $html );
        }

        return $html;
    }

    public function optimize_google_fonts_in_html( $html ) {
        return preg_replace_callback( '#https://fonts\.googleapis\.com/css2?\?[^"\'\s<>]+#i', function ( $m ) {
            $url = $m[0];
            if ( stripos( $url, 'display=' ) === false ) {
                $url .= ( strpos( $url, '?' ) !== false ? '&' : '?' ) . 'display=swap';
            }
            return $url;
        }, $html );
    }

    public function replace_youtube_with_facade( $html ) {
        return preg_replace_callback(
            '#<iframe\b[^>]*src=["\']https?://(?:www\.)?(?:youtube\.com|youtube-nocookie\.com)/embed/([a-zA-Z0-9_-]{6,15})[^"\']*["\'][^>]*>.*?</iframe>#is',
            function ( $m ) {
                $vid   = esc_attr( $m[1] );
                $thumb = 'https://i.ytimg.com/vi/' . $vid . '/hqdefault.jpg';
                return '<div class="zy-yt-facade" data-vid="' . $vid . '" style="position:relative;aspect-ratio:16/9;background:#000;cursor:pointer;overflow:hidden;border-radius:8px" onclick="var i=document.createElement(\'iframe\');i.src=\'https://www.youtube-nocookie.com/embed/' . $vid . '?autoplay=1\';i.allow=\'autoplay;encrypted-media;picture-in-picture\';i.allowFullscreen=true;i.style.cssText=\'position:absolute;inset:0;width:100%;height:100%;border:0\';this.innerHTML=\'\';this.appendChild(i);">'
                    . '<img src="' . $thumb . '" alt="Video preview" loading="lazy" decoding="async" style="width:100%;height:100%;object-fit:cover;display:block">'
                    . '<span aria-label="Play video" style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);width:64px;height:44px;background:rgba(15,23,42,.85);border-radius:12px;display:flex;align-items:center;justify-content:center">'
                    . '<svg width="22" height="22" viewBox="0 0 24 24" fill="#fff"><path d="M8 5v14l11-7z"/></svg></span></div>';
            },
            $html
        );
    }

    public function optimize_images_in_html( $html, $lazy, $lcp_hero, $add_dims ) {
        $lcp_assigned = ( stripos( $html, 'fetchpriority="high"' ) !== false );
        $eager_budget = 6;
        $seen         = 0;
        $home_host    = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
        $uploads      = function_exists( 'wp_upload_dir' ) ? wp_upload_dir() : null;

        $html = preg_replace_callback( '/<img\b[^>]*>/i', function ( $m ) use ( &$lcp_assigned, &$seen, $eager_budget, $lazy, $lcp_hero, $add_dims, $home_host, $uploads ) {
            $tag = $m[0];
            if ( stripos( $tag, 'data:image' ) !== false || stripos( $tag, 'no-lazy' ) !== false || stripos( $tag, 'skip-lazy' ) !== false ) {
                return $tag;
            }

            if ( $add_dims && $uploads && stripos( $tag, 'width=' ) === false && stripos( $tag, 'height=' ) === false ) {
                if ( preg_match( '/\bsrc=["\']([^"\']+)["\']/i', $tag, $sm ) ) {
                    $src      = $sm[1];
                    $sh       = strtolower( (string) wp_parse_url( $src, PHP_URL_HOST ) );
                    $src_path = (string) wp_parse_url( $src, PHP_URL_PATH );
                    $base_path = (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH );
                    if ( ( $sh === '' || $sh === $home_host ) && $base_path !== '' && ! empty( $uploads['basedir'] ) && strpos( $src_path, $base_path ) === 0 ) {
                        $rel = substr( $src_path, strlen( $base_path ) );
                        if ( strpos( $rel, '..' ) === false ) {
                            $file = $uploads['basedir'] . $rel;
                            if ( is_file( $file ) ) {
                                $info = @getimagesize( $file );
                                if ( is_array( $info ) && ! empty( $info[0] ) && ! empty( $info[1] ) ) {
                                    $tag = preg_replace( '/<img\b/i', '<img width="' . (int) $info[0] . '" height="' . (int) $info[1] . '"', $tag, 1 );
                                }
                            }
                        }
                    }
                }
            }

            $is_logo = ( stripos( $tag, 'logo' ) !== false || stripos( $tag, 'brand' ) !== false );
            if ( $is_logo ) {
                return $tag;
            }
            $seen++;

            if ( $lcp_hero && ! $lcp_assigned ) {
                $lcp_assigned = true;
                if ( stripos( $tag, 'fetchpriority=' ) === false ) {
                    $tag = preg_replace( '/<img\b/i', '<img fetchpriority="high"', $tag, 1 );
                }
                if ( stripos( $tag, 'decoding=' ) === false ) {
                    $tag = preg_replace( '/<img\b/i', '<img decoding="async"', $tag, 1 );
                }
                return $tag;
            }

            if ( $lazy && $seen > $eager_budget ) {
                if ( stripos( $tag, 'loading=' ) === false ) {
                    $tag = preg_replace( '/<img\b/i', '<img loading="lazy"', $tag, 1 );
                }
                if ( stripos( $tag, 'decoding=' ) === false ) {
                    $tag = preg_replace( '/<img\b/i', '<img decoding="async"', $tag, 1 );
                }
            }
            return $tag;
        }, $html );

        if ( $lazy ) {
            $html = preg_replace_callback( '/<iframe\b[^>]*>/i', function ( $m ) {
                $tag = $m[0];
                if ( stripos( $tag, 'loading=' ) === false ) {
                    $tag = preg_replace( '/<iframe\b/i', '<iframe loading="lazy"', $tag, 1 );
                }
                return $tag;
            }, $html );
        }

        return $html;
    }

    public function inject_dynamic_preconnects( $html ) {
        $site_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
        $origins   = [];

        if ( preg_match_all( '#<(?:script|link)\b[^>]+(?:src|href)=["\'](https?://[^/"\'\s>]+)#i', $html, $matches ) ) {
            foreach ( $matches[1] as $origin ) {
                $h = strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) );
                if ( $h !== '' && $h !== $site_host && strpos( $h, 'w3.org' ) === false ) {
                    $origins[ strtolower( $origin ) ] = true;
                }
                if ( count( $origins ) >= 5 ) {
                    break;
                }
            }
        }

        if ( empty( $origins ) ) {
            return $html;
        }

        $hints = '';
        foreach ( array_keys( $origins ) as $orig ) {
            if ( stripos( $html, 'rel="preconnect" href="' . $orig ) === false ) {
                $hints .= '<link rel="preconnect" href="' . esc_url( $orig ) . '" crossorigin>' . "\n";
            }
        }
        if ( $hints !== '' ) {
            $html = preg_replace( '/<\/head>/i', $hints . '</head>', $html, 1 );
        }
        return $html;
    }

    public function delay_scripts_in_html( $html, $timeout_sec = 5 ) {
        $excludes = array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) ZYCOM_Rocket_Settings::get( 'delay_js_excludes', '' ) ) ) );
        $delayed  = 0;

        $html = preg_replace_callback( '/<script\b([^>]*)>(.*?)<\/script>/is', function ( $m ) use ( $excludes, &$delayed ) {
            $attrs = $m[1];
            $body  = $m[2];

            if ( preg_match( '/\btype=["\']([^"\']+)["\']/i', $attrs, $tm ) ) {
                $stype = strtolower( trim( $tm[1] ) );
                if ( ! in_array( $stype, [ 'text/javascript', 'application/javascript', 'application/ecmascript', 'text/ecmascript' ], true ) ) {
                    return $m[0];
                }
            }
            if ( stripos( $attrs, 'zycom-no-delay' ) !== false || stripos( $m[0], 'zycomRocketDelay' ) !== false ) {
                return $m[0];
            }

            $check = $attrs . ' ' . $body;
            foreach ( $excludes as $ex ) {
                if ( $ex !== '' && stripos( $check, $ex ) !== false ) {
                    return $m[0];
                }
            }

            // Delay external scripts and non-trivial inline scripts cleanly.
            $has_src = preg_match( '/\bsrc=["\']([^"\']+)["\']/i', $attrs );
            if ( ! $has_src && strlen( trim( $body ) ) < 20 ) {
                return $m[0];
            }

            $delayed++;
            $new_attrs = preg_replace( '/\btype=["\'][^"\']*["\']/i', '', $attrs );
            if ( $has_src ) {
                $new_attrs = preg_replace( '/\bsrc=/i', 'data-zy-src=', $new_attrs, 1 );
            }
            return '<script type="zycom/delayed"' . $new_attrs . '>' . $body . '</script>';
        }, $html );

        if ( $delayed > 0 ) {
            $ms     = max( 0, $timeout_sec ) * 1000;
            $loader = '<script data-zycom-no-delay="1">(function(){if(window.__zyDelayLoaded)return;var fired=false,scripts=[].slice.call(document.querySelectorAll(\'script[type="zycom/delayed"]\'));function run(){if(fired)return;fired=true;window.__zyDelayLoaded=true;var i=0;function next(){if(i>=scripts.length)return;var s=scripts[i++],n=document.createElement("script");[].slice.call(s.attributes).forEach(function(a){if(a.name!=="type"&&a.name!=="data-zy-src")n.setAttribute(a.name,a.value);});var src=s.getAttribute("data-zy-src");if(src){n.src=src;n.onload=n.onerror=next;s.parentNode.replaceChild(n,s);}else{n.text=s.textContent;s.parentNode.replaceChild(n,s);next();}}next();}["mousemove","keydown","touchstart","scroll","click"].forEach(function(ev){window.addEventListener(ev,run,{once:true,passive:true});});' . ( $ms > 0 ? 'setTimeout(run,' . $ms . ');' : '' ) . '})();</script>';
            $html   = preg_replace( '/<\/body>/i', $loader . '</body>', $html, 1 );
        }

        return $html;
    }

    public function inject_instant_prefetch( $html ) {
        $snippet = '<script type="speculationrules">{"prefetch":[{"where":{"href_matches":"/*"},"eagerness":"moderate"}]}</script>'
            . '<script data-zycom-no-delay="1">(function(){if(HTMLScriptElement.supports&&HTMLScriptElement.supports("speculationrules"))return;var seen={};document.addEventListener("mouseover",function(e){var a=e.target&&e.target.closest&&e.target.closest("a[href]");if(!a||a.origin!==location.origin||seen[a.href]||a.href.indexOf("#")!==-1||/wp-admin|cart|checkout|logout/i.test(a.pathname))return;seen[a.href]=1;var l=document.createElement("link");l.rel="prefetch";l.href=a.href;document.head.appendChild(l);},{passive:true});})();</script>';
        return preg_replace( '/<\/body>/i', $snippet . '</body>', $html, 1 );
    }

    public function minify_inline_styles( $html ) {
        return preg_replace_callback( '/(<style\b[^>]*>)(.*?)(<\/style>)/is', function ( $m ) {
            $css = preg_replace( '#/\*[^*]*\*+(?:[^/*][^*]*\*+)*/#', '', $m[2] );
            $css = preg_replace( '/\s+/', ' ', (string) $css );
            $css = str_replace( [ ' {', '{ ', '; ', ' ;', ': ', ' }' ], [ '{', '{', ';', ';', ':', '}' ], $css );
            return $m[1] . trim( $css ) . $m[3];
        }, $html );
    }

    private function safe_minify_html( $html ) {
        $placeholders = [];
        $masked       = preg_replace_callback( '/(<(?:script|style|pre|textarea)\b[^>]*>.*?<\/(?:script|style|pre|textarea)>)/is', function ( $m ) use ( &$placeholders ) {
            $key                  = '___ZYR_BLK_' . count( $placeholders ) . '___';
            $placeholders[ $key ] = $m[0];
            return $key;
        }, $html );

        if ( ! is_string( $masked ) ) {
            return $html;
        }
        $masked = preg_replace( '/<!--(?!\s*(?:\[if|<!\[endif|ZYCOM))[\s\S]*?-->/', '', $masked );
        $masked = preg_replace( '/>\s+</', '> <', $masked );
        $masked = preg_replace( '/\s{2,}/', ' ', $masked );
        if ( ! empty( $placeholders ) ) {
            $masked = strtr( $masked, $placeholders );
        }
        return trim( $masked );
    }
}
