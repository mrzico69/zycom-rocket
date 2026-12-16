<?php
/**
 * ZYCOM_ROCKET_ADVANCED_CACHE
 * Fast static page cache drop-in served before WordPress boots.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

(function () {
    if ( php_sapi_name() === 'cli' ) {
        return;
    }
    $method = strtoupper( $_SERVER['REQUEST_METHOD'] ?? 'GET' );
    if ( $method !== 'GET' ) {
        return;
    }
    if ( defined( 'DOING_AJAX' ) || defined( 'DOING_CRON' ) || defined( 'REST_REQUEST' ) ) {
        return;
    }

    $cfg_file = WP_CONTENT_DIR . '/cache/zycom-rocket/config.json';
    if ( ! is_file( $cfg_file ) ) {
        return;
    }
    $cfg = @json_decode( (string) @file_get_contents( $cfg_file ), true );
    if ( ! is_array( $cfg ) || empty( $cfg['enabled'] ) ) {
        return;
    }

    $uri_raw = (string) ( $_SERVER['REQUEST_URI'] ?? '/' );
    $parts   = @parse_url( $uri_raw );
    $path    = isset( $parts['path'] ) ? $parts['path'] : '/';

    if ( preg_match( '#/wp-admin/|/wp-json/|/wp-login\.php|/xmlrpc\.php|/wp-cron\.php#i', $path ) ) {
        return;
    }

    if ( ! empty( $cfg['excludes'] ) && is_array( $cfg['excludes'] ) ) {
        foreach ( $cfg['excludes'] as $ex ) {
            if ( $ex !== '' && stripos( $path, $ex ) !== false ) {
                return;
            }
        }
    }

    // Bypass logged-in users, password-protected posts, comment authors, and active WooCommerce carts.
    if ( ! empty( $_COOKIE ) ) {
        foreach ( $_COOKIE as $cname => $cval ) {
            if ( preg_match( '/^(wordpress_logged_in_|comment_author_|wp-postpass_|woocommerce_items_in_cart|wp_woocommerce_session_)/i', (string) $cname ) ) {
                if ( $cname === 'woocommerce_items_in_cart' && (string) $cval === '0' ) {
                    continue;
                }
                if ( $cname === 'wp_woocommerce_session_' || strpos( (string) $cname, 'wp_woocommerce_session_' ) === 0 ) {
                    // Only bypass if cart items exist or session cookie is actively populated with items.
                    if ( empty( $_COOKIE['woocommerce_items_in_cart'] ) || (string) $_COOKIE['woocommerce_items_in_cart'] === '0' ) {
                        continue;
                    }
                }
                return;
            }
        }
    }

    // Strip harmless marketing/tracking query params so ad traffic hits cached pages.
    $query_str = isset( $parts['query'] ) ? $parts['query'] : '';
    $clean_qs  = '';
    if ( $query_str !== '' ) {
        parse_str( $query_str, $q_arr );
        $ignore = [ 'fbclid', 'gclid', 'msclkid', 'yclid', 'mc_cid', 'mc_eid', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', '_ga', '_gl' ];
        foreach ( $ignore as $ig ) {
            unset( $q_arr[ $ig ] );
        }
        if ( ! empty( $q_arr ) ) {
            return; // Do not serve static cache on functional query strings (search, wc-ajax, filters).
        }
    }

    $scheme = ( ! empty( $_SERVER['HTTPS'] ) && $_SERVER['HTTPS'] !== 'off' )
        || ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && strtolower( (string) $_SERVER['HTTP_X_FORWARDED_PROTO'] ) === 'https' )
        ? 'https' : 'http';
    $host   = strtolower( (string) ( $_SERVER['HTTP_HOST'] ?? '' ) );
    if ( $host === '' ) {
        return;
    }

    $ua        = (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' );
    $is_mobile = ! empty( $cfg['mobile_split'] ) && preg_match( '/Mobile|Android|iPhone|iPad|iPod|BlackBerry|Opera Mini|IEMobile/i', $ua );
    $bucket    = $is_mobile ? 'mobile' : 'desktop';
    $key       = md5( $scheme . '://' . $host . $path . $clean_qs . '|' . $bucket );
    $base_file = WP_CONTENT_DIR . '/cache/zycom-rocket/pages/' . substr( $key, 0, 2 ) . '/' . $key;
    $html_file = $base_file . '.html';
    $gz_file   = $base_file . '.html.gz';

    if ( ! is_file( $html_file ) ) {
        return;
    }

    $ttl = max( 300, (int) ( $cfg['ttl'] ?? 43200 ) );
    if ( ( time() - (int) @filemtime( $html_file ) ) > $ttl ) {
        return;
    }

    while ( ob_get_level() > 0 ) {
        ob_end_clean();
    }

    $accept_enc = strtolower( (string) ( $_SERVER['HTTP_ACCEPT_ENCODING'] ?? '' ) );
    $zlib_on    = filter_var( ini_get( 'zlib.output_compression' ), FILTER_VALIDATE_BOOLEAN );
    header( 'X-ZYCOM-Cache: HIT' );
    header( 'X-ZYCOM-Bucket: ' . $bucket );
    header( 'Vary: Accept-Encoding' . ( ! empty( $cfg['mobile_split'] ) ? ', User-Agent' : '' ) );
    header( 'Content-Type: text/html; charset=UTF-8' );

    if ( ! $zlib_on && strpos( $accept_enc, 'gzip' ) !== false && is_file( $gz_file ) && is_readable( $gz_file ) ) {
        header( 'Content-Encoding: gzip' );
        header( 'Content-Length: ' . filesize( $gz_file ) );
        readfile( $gz_file );
        exit;
    }

    if ( is_readable( $html_file ) ) {
        header( 'Content-Length: ' . filesize( $html_file ) );
        readfile( $html_file );
        exit;
    }
})();
