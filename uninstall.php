<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

$adv = WP_CONTENT_DIR . '/advanced-cache.php';
if ( is_file( $adv ) ) {
    $head = @file_get_contents( $adv, false, null, 0, 256 );
    if ( is_string( $head ) && strpos( $head, 'ZYCOM_ROCKET_ADVANCED_CACHE' ) !== false ) {
        @unlink( $adv );
    }
}

$opts = get_option( 'zycom_rocket_options', [] );
if ( ! empty( $opts['delete_data_on_uninstall'] ) ) {
    foreach ( [
        'zycom_rocket_options',
        'zycom_rocket_preload_state',
        'zycom_rocket_cache_stats',
        'zycom_rocket_malware_state',
        'zycom_rocket_malware_report',
        'zycom_rocket_malware_whitelist',
        'zycom_rocket_quarantine_manifest',
        'zycom_rocket_tg_backup_logs',
    ] as $opt ) {
        delete_option( $opt );
    }
}
