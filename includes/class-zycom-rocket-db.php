<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ZYCOM_Rocket_DB {

    private static $instance = null;

    public static function instance() {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action( 'zycom_rocket_db_cleanup_cron', [ $this, 'run_scheduled_cleanup' ] );
    }

    public function get_counts() {
        global $wpdb;
        $now = time();

        $revisions          = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'" );
        $auto_drafts        = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'auto-draft'" );
        $trashed_posts      = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'trash'" );
        $spam_comments      = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved IN ('spam', 'trash')" );
        $expired_transients = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->options} WHERE (option_name LIKE %s OR option_name LIKE %s) AND CAST(option_value AS UNSIGNED) < %d",
            $wpdb->esc_like( '_transient_timeout_' ) . '%',
            $wpdb->esc_like( '_site_transient_timeout_' ) . '%',
            $now
        ) );
        $orphaned_postmeta  = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON pm.post_id = p.ID WHERE p.ID IS NULL"
        );

        $woo_sessions = 0;
        $sess_table   = $wpdb->prefix . 'woocommerce_sessions';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $sess_table ) ) === $sess_table ) {
            $woo_sessions = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM `{$sess_table}` WHERE session_expiry < %d",
                $now
            ) );
        }

        $as_logs          = 0;
        $as_actions_table = $wpdb->prefix . 'actionscheduler_actions';
        $as_logs_table    = $wpdb->prefix . 'actionscheduler_logs';
        $cutoff           = gmdate( 'Y-m-d H:i:s', $now - 7 * DAY_IN_SECONDS );
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $as_actions_table ) ) === $as_actions_table ) {
            $as_logs += (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM `{$as_actions_table}` WHERE status IN ('complete', 'canceled') AND scheduled_date_gmt < %s",
                $cutoff
            ) );
        }
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $as_logs_table ) ) === $as_logs_table ) {
            $as_logs += (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM `{$as_logs_table}` WHERE log_date_gmt < %s",
                $cutoff
            ) );
        }

        return [
            'revisions'          => $revisions,
            'auto_drafts'        => $auto_drafts,
            'trashed_posts'      => $trashed_posts,
            'spam_comments'      => $spam_comments,
            'expired_transients' => $expired_transients,
            'orphaned_postmeta'  => $orphaned_postmeta,
            'woo_sessions'       => $woo_sessions,
            'action_scheduler'   => $as_logs,
            'total'              => $revisions + $auto_drafts + $trashed_posts + $spam_comments + $expired_transients + $orphaned_postmeta + $woo_sessions + $as_logs,
        ];
    }

    public function clean( $target = 'all' ) {
        global $wpdb;
        $now     = time();
        $cleaned = [];
        $targets = ( $target === 'all' )
            ? [ 'revisions', 'auto_drafts', 'trashed_posts', 'spam_comments', 'expired_transients', 'orphaned_postmeta', 'woo_sessions', 'action_scheduler' ]
            : [ (string) $target ];

        foreach ( $targets as $t ) {
            switch ( $t ) {
                case 'revisions':
                    $ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision' LIMIT 500" );
                    $cnt = 0;
                    foreach ( $ids as $id ) {
                        if ( wp_delete_post_revision( (int) $id ) ) {
                            $cnt++;
                        }
                    }
                    $cleaned[ $t ] = $cnt;
                    break;

                case 'auto_drafts':
                    $ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'auto-draft' LIMIT 500" );
                    $cnt = 0;
                    foreach ( $ids as $id ) {
                        if ( wp_delete_post( (int) $id, true ) ) {
                            $cnt++;
                        }
                    }
                    $cleaned[ $t ] = $cnt;
                    break;

                case 'trashed_posts':
                    $ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'trash' LIMIT 500" );
                    $cnt = 0;
                    foreach ( $ids as $id ) {
                        if ( wp_delete_post( (int) $id, true ) ) {
                            $cnt++;
                        }
                    }
                    $cleaned[ $t ] = $cnt;
                    break;

                case 'spam_comments':
                    $ids = $wpdb->get_col( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved IN ('spam', 'trash') LIMIT 500" );
                    $cnt = 0;
                    foreach ( $ids as $id ) {
                        if ( wp_delete_comment( (int) $id, true ) ) {
                            $cnt++;
                        }
                    }
                    $cleaned[ $t ] = $cnt;
                    break;

                case 'expired_transients':
                    $names = $wpdb->get_col( $wpdb->prepare(
                        "SELECT option_name FROM {$wpdb->options} WHERE (option_name LIKE %s OR option_name LIKE %s) AND CAST(option_value AS UNSIGNED) < %d LIMIT 500",
                        $wpdb->esc_like( '_transient_timeout_' ) . '%',
                        $wpdb->esc_like( '_site_transient_timeout_' ) . '%',
                        $now
                    ) );
                    $cnt = 0;
                    foreach ( $names as $timeout_name ) {
                        $val_name = str_replace( '_timeout_', '_', $timeout_name );
                        if ( delete_option( $timeout_name ) ) {
                            $cnt++;
                        }
                        delete_option( $val_name );
                    }
                    $cleaned[ $t ] = $cnt;
                    break;

                case 'orphaned_postmeta':
                    $cleaned[ $t ] = (int) $wpdb->query(
                        "DELETE pm FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON pm.post_id = p.ID WHERE p.ID IS NULL"
                    );
                    break;

                case 'woo_sessions':
                    $sess_table    = $wpdb->prefix . 'woocommerce_sessions';
                    $cleaned[ $t ] = 0;
                    if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $sess_table ) ) === $sess_table ) {
                        $cleaned[ $t ] = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM `{$sess_table}` WHERE session_expiry < %d", $now ) );
                    }
                    break;

                case 'action_scheduler':
                    $cnt              = 0;
                    $cutoff           = gmdate( 'Y-m-d H:i:s', $now - 7 * DAY_IN_SECONDS );
                    $as_actions_table = $wpdb->prefix . 'actionscheduler_actions';
                    $as_logs_table    = $wpdb->prefix . 'actionscheduler_logs';
                    if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $as_actions_table ) ) === $as_actions_table ) {
                        $cnt += (int) $wpdb->query( $wpdb->prepare(
                            "DELETE FROM `{$as_actions_table}` WHERE status IN ('complete', 'canceled') AND scheduled_date_gmt < %s",
                            $cutoff
                        ) );
                    }
                    if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $as_logs_table ) ) === $as_logs_table ) {
                        $cnt += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM `{$as_logs_table}` WHERE log_date_gmt < %s", $cutoff ) );
                    }
                    $cleaned[ $t ] = $cnt;
                    break;
            }
        }

        return [
            'cleaned' => $cleaned,
            'counts'  => $this->get_counts(),
        ];
    }

    public function run_scheduled_cleanup() {
        if ( ZYCOM_Rocket_Settings::get( 'db_auto_cleanup', 'weekly' ) !== 'off' ) {
            $this->clean( 'all' );
        }
    }
}
