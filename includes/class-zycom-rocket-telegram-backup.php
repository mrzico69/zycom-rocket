<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ZYCOM_Rocket_Telegram_Backup {

    const CRON_HOOK   = 'zycom_rocket_daily_backup';
    const LOGS_OPTION = 'zycom_rocket_tg_backup_logs';

    private static $instance = null;

    public static function instance() {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action( self::CRON_HOOK, [ $this, 'run_scheduled_backup' ] );
    }

    public static function schedule_daily( $enabled = null, $hour = null ) {
        wp_clear_scheduled_hook( self::CRON_HOOK );
        $enabled = $enabled !== null ? (bool) $enabled : (bool) ZYCOM_Rocket_Settings::get( 'telegram_enabled', false );
        if ( ! $enabled ) {
            return;
        }
        $hour = $hour !== null ? max( 0, min( 23, (int) $hour ) ) : (int) ZYCOM_Rocket_Settings::get( 'telegram_backup_hour', 3 );

        $tz  = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
        $now = new DateTimeImmutable( 'now', $tz );
        $run = $now->setTime( $hour, 0, 0 );
        if ( $run <= $now ) {
            $run = $run->modify( '+1 day' );
        }
        wp_schedule_event( $run->getTimestamp(), 'daily', self::CRON_HOOK );
    }

    public function verify_and_send_confirmation( $bot_token, $chat_id ) {
        $bot_token = trim( (string) $bot_token );
        $chat_id   = preg_replace( '/[^0-9\-]/', '', trim( (string) $chat_id ) );

        if ( $bot_token === '' || $chat_id === '' ) {
            return new WP_Error( 'missing_fields', 'Bot Token and Chat ID are both required.' );
        }

        // 1. Validate Bot Token via getMe.
        $me = wp_remote_get( 'https://api.telegram.org/bot' . rawurlencode( $bot_token ) . '/getMe', [ 'timeout' => 12 ] );
        if ( is_wp_error( $me ) ) {
            return $me;
        }
        $me_json = json_decode( (string) wp_remote_retrieve_body( $me ), true );
        if ( empty( $me_json['ok'] ) || empty( $me_json['result']['username'] ) ) {
            $desc = $me_json['description'] ?? 'Invalid Telegram Bot Token.';
            return new WP_Error( 'telegram_auth', $desc );
        }
        $bot_user = '@' . $me_json['result']['username'];

        // 2. Send immediate confirmation message to the user's Telegram chat.
        $site    = wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ?: home_url();
        $enabled = (bool) ZYCOM_Rocket_Settings::get( 'telegram_enabled', false );
        $hour    = str_pad( (string) (int) ZYCOM_Rocket_Settings::get( 'telegram_backup_hour', 3 ), 2, '0', STR_PAD_LEFT ) . ':00';
        $scope   = ZYCOM_Rocket_Settings::get( 'telegram_backup_scope', 'db_only' ) === 'db_and_files'
            ? 'Database + Themes & Plugins'
            : 'Database (.sql.gz)';

        $text = "✅ ZYCOM Rocket Backup Connected!\n"
            . "Site: {$site}\n"
            . "Bot: {$bot_user}\n"
            . "Schedule: " . ( $enabled ? "Daily at {$hour} (Site Time)" : 'Manual only (daily toggle is OFF)' ) . "\n"
            . "Scope: {$scope}";

        $sent = $this->send_message( $bot_token, $chat_id, $text );
        if ( is_wp_error( $sent ) ) {
            return $sent;
        }

        return [
            'bot_username' => $bot_user,
            'message'      => 'Connected to ' . $bot_user . ' and confirmation message sent to Telegram!',
        ];
    }

    public function send_message( $bot_token, $chat_id, $text ) {
        $resp = wp_remote_post( 'https://api.telegram.org/bot' . rawurlencode( $bot_token ) . '/sendMessage', [
            'timeout' => 12,
            'body'    => [
                'chat_id' => $chat_id,
                'text'    => $text,
            ],
        ] );
        if ( is_wp_error( $resp ) ) {
            return $resp;
        }
        $json = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
        if ( empty( $json['ok'] ) ) {
            return new WP_Error( 'telegram_send', $json['description'] ?? 'Failed to send Telegram message (check Chat ID and make sure you pressed /start in your bot).' );
        }
        return true;
    }

    public function run_scheduled_backup() {
        if ( ! ZYCOM_Rocket_Settings::get( 'telegram_enabled', false ) ) {
            return;
        }
        $this->run_backup_now();
    }

    public function run_backup_now() {
        $bot_token = (string) ZYCOM_Rocket_Settings::get( 'telegram_bot_token', '' );
        $chat_id   = (string) ZYCOM_Rocket_Settings::get( 'telegram_chat_id', '' );

        if ( $bot_token === '' || $chat_id === '' ) {
            return new WP_Error( 'not_configured', 'Telegram Bot Token and Chat ID are not configured.' );
        }

        @set_time_limit( 180 );
        $tmp_dir = ZYCOM_Rocket::backup_tmp_dir();
        ZYCOM_Rocket::protect_directory( $tmp_dir );

        $host_slug = sanitize_file_name( (string) ( wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ?: 'wordpress' ) );
        $stamp     = gmdate( 'Y-m-d_His' );
        $sql_gz    = trailingslashit( $tmp_dir ) . $host_slug . '_db_' . $stamp . '.sql.gz';
        $zip_file  = trailingslashit( $tmp_dir ) . $host_slug . '_full_' . $stamp . '.zip';

        $send_path = $sql_gz;
        $note      = '';
        $scope     = ZYCOM_Rocket_Settings::get( 'telegram_backup_scope', 'db_only' );

        try {
            $db_res = $this->create_streaming_sql_gz( $sql_gz );
            if ( is_wp_error( $db_res ) ) {
                $this->record_log( $scope, 0, false, $db_res->get_error_message() );
                return $db_res;
            }

            if ( $scope === 'db_and_files' && class_exists( 'ZipArchive' ) ) {
                $zip_ok = $this->build_compact_zip( $sql_gz, $zip_file, 48 * 1048576 );
                if ( $zip_ok === true && is_file( $zip_file ) ) {
                    $send_path = $zip_file;
                } else {
                    $note = ' (Files >48 MB Telegram limit; sent DB backup only)';
                }
            }

            $size = is_file( $send_path ) ? (int) filesize( $send_path ) : 0;
            if ( $size <= 0 ) {
                $err = new WP_Error( 'empty_backup', 'Generated backup file was empty.' );
                $this->record_log( $scope, 0, false, $err->get_error_message() );
                return $err;
            }
            if ( $size > 49 * 1048576 ) {
                $err = new WP_Error( 'too_large', 'Backup exceeds Telegram 50 MB single-file limit (' . size_format( $size ) . ').' );
                $this->record_log( $scope, $size, false, $err->get_error_message() );
                return $err;
            }

            $caption = sprintf(
                "🛡 ZYCOM Rocket Backup\nSite: %s\nDate: %s UTC\nSize: %s\nWP: %s | PHP: %s%s",
                home_url(),
                gmdate( 'Y-m-d H:i' ),
                size_format( $size ),
                get_bloginfo( 'version' ),
                PHP_VERSION,
                $note
            );

            $sent = $this->send_document( $bot_token, $chat_id, $send_path, $caption );
            if ( is_wp_error( $sent ) ) {
                $this->record_log( $scope, $size, false, $sent->get_error_message() );
                return $sent;
            }

            $msg = 'Sent ' . basename( $send_path ) . ' (' . size_format( $size ) . ')' . $note;
            $this->record_log( $scope, $size, true, $msg );
            return [
                'ok'      => true,
                'file'    => basename( $send_path ),
                'size'    => size_format( $size ),
                'message' => $msg,
            ];
        } finally {
            if ( is_file( $sql_gz ) ) {
                @unlink( $sql_gz );
            }
            if ( is_file( $zip_file ) ) {
                @unlink( $zip_file );
            }
        }
    }

    /**
     * Pure PHP streaming MySQL -> .sql.gz dumper in 250-row batches (<16 MB RAM).
     */
    public function create_streaming_sql_gz( $dest_gz_path ) {
        global $wpdb;
        if ( ! function_exists( 'gzopen' ) ) {
            return new WP_Error( 'no_zlib', 'PHP zlib (gzopen) extension is required for compressed backups.' );
        }

        $gz = @gzopen( $dest_gz_path, 'wb6' );
        if ( ! $gz ) {
            return new WP_Error( 'write_fail', 'Could not open temporary backup file for writing.' );
        }

        $header = "-- ZYCOM Rocket Streaming SQL Backup\n"
            . '-- Site: ' . home_url() . "\n"
            . '-- Generated: ' . gmdate( 'Y-m-d H:i:s' ) . " UTC\n"
            . "SET NAMES utf8mb4;\nSET foreign_key_checks = 0;\n\n";
        gzwrite( $gz, $header );

        $tables = $wpdb->get_col( "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'" );
        if ( empty( $tables ) ) {
            $tables = $wpdb->get_col( 'SHOW TABLES' );
        }
        if ( is_array( $tables ) ) {
            foreach ( $tables as $table ) {
                $safe_table = str_replace( '`', '``', (string) $table );
                $create_row = $wpdb->get_row( "SHOW CREATE TABLE `{$safe_table}`", ARRAY_N );
                if ( empty( $create_row[1] ) ) {
                    continue;
                }
                gzwrite( $gz, "DROP TABLE IF EXISTS `{$safe_table}`;\n" . $create_row[1] . ";\n\n" );

                $offset = 0;
                $batch  = 250;
                while ( true ) {
                    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$safe_table}` LIMIT %d OFFSET %d", $batch, $offset ), ARRAY_A );
                    if ( empty( $rows ) ) {
                        break;
                    }
                    $cols     = array_keys( $rows[0] );
                    $col_list = '`' . implode( '`,`', array_map( fn( $c ) => str_replace( '`', '``', $c ), $cols ) ) . '`';
                    $values   = [];

                    foreach ( $rows as $row ) {
                        $vals = [];
                        foreach ( $row as $val ) {
                            if ( $val === null ) {
                                $vals[] = 'NULL';
                            } elseif ( is_int( $val ) || is_float( $val ) ) {
                                $vals[] = (string) $val;
                            } else {
                                $vals[] = "'" . $wpdb->_real_escape( (string) $val ) . "'";
                            }
                        }
                        $values[] = '(' . implode( ',', $vals ) . ')';
                    }

                    gzwrite( $gz, "INSERT INTO `{$safe_table}` ({$col_list}) VALUES\n" . implode( ",\n", $values ) . ";\n" );
                    unset( $rows, $values );
                    $offset += $batch;
                }
                gzwrite( $gz, "\n" );
            }
        }

        gzwrite( $gz, "SET foreign_key_checks = 1;\n" );
        gzclose( $gz );
        return true;
    }

    private function build_compact_zip( $sql_gz, $zip_path, $max_bytes ) {
        $zip = new ZipArchive();
        if ( $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) !== true ) {
            return false;
        }
        $zip->addFile( $sql_gz, basename( $sql_gz ) );
        $running_bytes = is_file( $sql_gz ) ? (int) filesize( $sql_gz ) : 0;

        $dirs = [
            'themes'  => WP_CONTENT_DIR . '/themes',
            'plugins' => WP_CONTENT_DIR . '/plugins',
        ];
        foreach ( $dirs as $label => $root ) {
            if ( ! is_dir( $root ) || ! is_readable( $root ) ) {
                continue;
            }
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO ),
                RecursiveIteratorIterator::LEAVES_ONLY,
                RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ( $it as $item ) {
                if ( ! $item->isFile() ) {
                    continue;
                }
                $path      = $item->getPathname();
                $path_norm = str_replace( '\\', '/', $path );
                $ext       = strtolower( $item->getExtension() );
                if ( strpos( $path_norm, '/node_modules/' ) !== false || strpos( $path_norm, '/.git/' ) !== false || in_array( $ext, [ 'log', 'zip', 'gz', 'wpress' ], true ) ) {
                    continue;
                }
                $fsize = (int) $item->getSize();
                // Assume ~50% compression margin vs 48 MB ceiling to keep RAM/disk low.
                if ( ( $running_bytes + ( $fsize * 0.6 ) ) > $max_bytes ) {
                    $zip->close();
                    @unlink( $zip_path );
                    return false;
                }
                $rel = 'wp-content/' . $label . '/' . ltrim( str_replace( [ $root, '\\' ], [ '', '/' ], $path ), '/' );
                $zip->addFile( $path, $rel );
                $running_bytes += (int) ( $fsize * 0.6 );
            }
        }

        $zip->close();
        if ( ! is_file( $zip_path ) || filesize( $zip_path ) > $max_bytes ) {
            @unlink( $zip_path );
            return false;
        }
        return true;
    }

    public function send_document( $bot_token, $chat_id, $file_path, $caption = '' ) {
        $url = 'https://api.telegram.org/bot' . rawurlencode( $bot_token ) . '/sendDocument';

        // Prefer streaming cURL upload (CURLFile) so PHP never buffers the whole file in RAM.
        if ( function_exists( 'curl_init' ) && class_exists( 'CURLFile' ) ) {
            $ch = curl_init( $url );
            curl_setopt_array( $ch, [
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 120,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_POSTFIELDS     => [
                    'chat_id'  => $chat_id,
                    'caption'  => mb_substr( $caption, 0, 1000 ),
                    'document' => new CURLFile( $file_path, 'application/octet-stream', basename( $file_path ) ),
                ],
            ] );
            $raw  = curl_exec( $ch );
            $err  = curl_error( $ch );
            $code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
            curl_close( $ch );

            if ( $raw === false ) {
                return new WP_Error( 'curl_error', $err ?: 'Telegram upload failed.' );
            }
            $json = json_decode( (string) $raw, true );
            if ( $code < 200 || $code >= 300 || empty( $json['ok'] ) ) {
                return new WP_Error( 'telegram_upload', $json['description'] ?? 'HTTP ' . $code );
            }
            return true;
        }

        // Fallback multipart upload via wp_remote_post when cURL extension isn't active.
        $boundary = wp_generate_password( 24, false );
        $payload  = "--{$boundary}\r\nContent-Disposition: form-data; name=\"chat_id\"\r\n\r\n{$chat_id}\r\n"
            . "--{$boundary}\r\nContent-Disposition: form-data; name=\"caption\"\r\n\r\n" . mb_substr( $caption, 0, 1000 ) . "\r\n"
            . "--{$boundary}\r\nContent-Disposition: form-data; name=\"document\"; filename=\"" . basename( $file_path ) . "\"\r\nContent-Type: application/octet-stream\r\n\r\n"
            . (string) @file_get_contents( $file_path ) . "\r\n--{$boundary}--\r\n";

        $resp = wp_remote_post( $url, [
            'timeout' => 120,
            'headers' => [ 'Content-Type' => 'multipart/form-data; boundary=' . $boundary ],
            'body'    => $payload,
        ] );
        if ( is_wp_error( $resp ) ) {
            return $resp;
        }
        $json = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
        if ( empty( $json['ok'] ) ) {
            return new WP_Error( 'telegram_upload', $json['description'] ?? 'Telegram document upload failed.' );
        }
        return true;
    }

    private function record_log( $scope, $bytes, $ok, $message ) {
        $logs = get_option( self::LOGS_OPTION, [] );
        if ( ! is_array( $logs ) ) {
            $logs = [];
        }
        array_unshift( $logs, [
            'time'    => time(),
            'scope'   => $scope,
            'size'    => $bytes > 0 ? size_format( $bytes ) : '0 B',
            'ok'      => (bool) $ok,
            'message' => sanitize_text_field( (string) $message ),
        ] );
        update_option( self::LOGS_OPTION, array_slice( $logs, 0, 10 ), 'no' );
    }

    public function get_logs() {
        $logs = get_option( self::LOGS_OPTION, [] );
        return is_array( $logs ) ? $logs : [];
    }
}
