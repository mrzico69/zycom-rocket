<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ZYCOM_Rocket_Images {

    const META_KEY = '_zycom_rocket_img_opt';
    private static $instance = null;

    public static function instance() {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        if ( ZYCOM_Rocket_Settings::get( 'auto_optimize_on_upload', true ) ) {
            add_filter( 'wp_generate_attachment_metadata', [ $this, 'on_upload_generate_meta' ], 20, 2 );
        }
        add_action( 'delete_attachment', [ $this, 'on_delete_attachment' ] );
    }

    public function supports_webp() {
        if ( class_exists( 'Imagick' ) ) {
            try {
                if ( in_array( 'WEBP', \Imagick::queryFormats( 'WEBP' ), true ) ) {
                    return 'imagick';
                }
            } catch ( \Throwable $e ) {
            }
        }
        if ( function_exists( 'imagewebp' ) ) {
            return 'gd';
        }
        return false;
    }

    public function get_stats() {
        global $wpdb;
        $total_images = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN ('image/jpeg', 'image/png')"
        );
        $optimized = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s",
            self::META_KEY
        ) );

        $saved_bytes = 0;
        $rows        = $wpdb->get_col( $wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 2000",
            self::META_KEY
        ) );
        foreach ( $rows as $val ) {
            $d = maybe_unserialize( $val );
            if ( is_array( $d ) && isset( $d['saved_bytes'] ) ) {
                $saved_bytes += (int) $d['saved_bytes'];
            }
        }

        $backup_bytes = 0;
        $bdir         = ZYCOM_Rocket::img_backup_dir();
        if ( is_dir( $bdir ) && is_readable( $bdir ) ) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $bdir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO )
            );
            foreach ( $it as $item ) {
                if ( $item->isFile() && $item->getExtension() !== 'php' && $item->getFilename() !== '.htaccess' ) {
                    $backup_bytes += $item->getSize();
                }
            }
        }

        return [
            'total_images'  => $total_images,
            'optimized'     => min( $optimized, $total_images ),
            'remaining'     => max( 0, $total_images - $optimized ),
            'saved_bytes'   => $saved_bytes,
            'saved_human'   => size_format( $saved_bytes ),
            'backup_human'  => size_format( $backup_bytes ),
            'webp_engine'   => $this->supports_webp() ?: 'none',
        ];
    }

    public function on_upload_generate_meta( $metadata, $attachment_id ) {
        $mime = get_post_mime_type( $attachment_id );
        if ( in_array( $mime, [ 'image/jpeg', 'image/png' ], true ) ) {
            $this->optimize_attachment( (int) $attachment_id, $metadata );
        }
        return $metadata;
    }

    public function optimize_batch( $limit = 6 ) {
        global $wpdb;
        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} pm ON (p.ID = pm.post_id AND pm.meta_key = %s)
             WHERE p.post_type = 'attachment'
               AND p.post_mime_type IN ('image/jpeg', 'image/png')
               AND pm.post_id IS NULL
             ORDER BY p.ID DESC
             LIMIT %d",
            self::META_KEY,
            max( 1, (int) $limit )
        ) );

        $processed   = 0;
        $saved_bytes = 0;
        foreach ( $ids as $id ) {
            $res = $this->optimize_attachment( (int) $id );
            if ( ! empty( $res['ok'] ) ) {
                $processed++;
                $saved_bytes += (int) ( $res['saved_bytes'] ?? 0 );
            }
        }

        return [
            'processed'   => $processed,
            'saved_bytes' => $saved_bytes,
            'stats'       => $this->get_stats(),
        ];
    }

    public function optimize_attachment( $attachment_id, $metadata = null ) {
        $main_file = get_attached_file( $attachment_id );
        if ( ! $main_file || ! is_file( $main_file ) ) {
            return [ 'ok' => false ];
        }
        $mime = get_post_mime_type( $attachment_id );
        if ( ! in_array( $mime, [ 'image/jpeg', 'image/png' ], true ) ) {
            return [ 'ok' => false ];
        }

        $opts         = ZYCOM_Rocket_Settings::get_all();
        $webp_q       = (int) $opts['webp_quality'];
        $jpeg_q       = (int) $opts['jpeg_quality'];
        $max_w        = (int) $opts['max_image_width'];
        $keep_backups = ! empty( $opts['keep_image_backups'] );
        $gen_webp     = ! empty( $opts['generate_webp'] ) && (bool) $this->supports_webp();

        if ( $metadata === null ) {
            $metadata = wp_get_attachment_metadata( $attachment_id );
        }

        $files = [ $main_file ];
        $dir   = trailingslashit( dirname( $main_file ) );
        if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
            foreach ( $metadata['sizes'] as $size_info ) {
                if ( ! empty( $size_info['file'] ) ) {
                    $sub = $dir . $size_info['file'];
                    if ( is_file( $sub ) ) {
                        $files[] = $sub;
                    }
                }
            }
        }

        $uploads_dir  = wp_upload_dir();
        $uploads_base = str_replace( '\\', '/', trailingslashit( $uploads_dir['basedir'] ) );
        $total_saved  = 0;
        $webp_count   = 0;

        foreach ( array_unique( $files ) as $idx => $path ) {
            $orig_size = (int) filesize( $path );
            if ( $orig_size <= 0 ) {
                continue;
            }
            $path_norm = str_replace( '\\', '/', $path );
            if ( $keep_backups && strpos( $path_norm, $uploads_base ) === 0 ) {
                $rel         = substr( $path_norm, strlen( $uploads_base ) );
                $backup_path = trailingslashit( ZYCOM_Rocket::img_backup_dir() ) . $rel;
                if ( ! is_file( $backup_path ) ) {
                    wp_mkdir_p( dirname( $backup_path ) );
                    @copy( $path, $backup_path );
                }
            }

            $is_main = ( $idx === 0 );
            $this->recompress_file( $path, $mime, $jpeg_q, $is_main ? $max_w : 0 );
            clearstatcache( true, $path );
            $new_size = (int) filesize( $path );
            if ( $new_size < $orig_size ) {
                $total_saved += ( $orig_size - $new_size );
            }

            if ( $gen_webp ) {
                $webp_path = $path . '.webp';
                if ( $this->create_webp_sibling( $path, $webp_path, $mime, $webp_q ) ) {
                    $webp_count++;
                    $ws = (int) filesize( $webp_path );
                    if ( $ws > 0 && $ws < $new_size ) {
                        $total_saved += ( $new_size - $ws );
                    }
                }
            }
        }

        update_post_meta( $attachment_id, self::META_KEY, [
            'optimized_at' => time(),
            'saved_bytes'  => $total_saved,
            'webp_files'   => $webp_count,
        ] );

        return [
            'ok'          => true,
            'saved_bytes' => $total_saved,
            'webp_files'  => $webp_count,
        ];
    }

    private function recompress_file( $path, $mime, $jpeg_q, $max_w ) {
        $orig_size = (int) filesize( $path );
        $tmp       = $path . '.zytmp';

        if ( class_exists( 'Imagick' ) ) {
            try {
                $img = new \Imagick( $path );
                $img->autoOrient();
                $img->stripImage();
                if ( $max_w > 0 && $img->getImageWidth() > $max_w ) {
                    $img->resizeImage( $max_w, 0, \Imagick::FILTER_LANCZOS, 1 );
                }
                if ( $mime === 'image/jpeg' ) {
                    $img->setImageCompression( \Imagick::COMPRESSION_JPEG );
                    $img->setImageCompressionQuality( $jpeg_q );
                    $img->setInterlaceScheme( \Imagick::INTERLACE_PLANE );
                }
                $img->writeImage( $tmp );
                $img->clear();
                $img->destroy();
                if ( is_file( $tmp ) && filesize( $tmp ) > 0 && filesize( $tmp ) < $orig_size ) {
                    @rename( $tmp, $path );
                    return true;
                }
                @unlink( $tmp );
                return false;
            } catch ( \Throwable $e ) {
                @unlink( $tmp );
            }
        }

        if ( $mime === 'image/jpeg' && function_exists( 'imagecreatefromjpeg' ) ) {
            $gd = @imagecreatefromjpeg( $path );
            if ( $gd ) {
                @imageinterlace( $gd, 1 );
                @imagejpeg( $gd, $tmp, $jpeg_q );
                @imagedestroy( $gd );
                if ( is_file( $tmp ) && filesize( $tmp ) > 0 && filesize( $tmp ) < $orig_size ) {
                    @rename( $tmp, $path );
                    return true;
                }
                @unlink( $tmp );
            }
        }
        return false;
    }

    private function create_webp_sibling( $src_path, $webp_path, $mime, $quality ) {
        $tmp = $webp_path . '.zytmp';

        if ( class_exists( 'Imagick' ) && in_array( 'WEBP', \Imagick::queryFormats( 'WEBP' ), true ) ) {
            try {
                $img = new \Imagick( $src_path );
                $img->autoOrient();
                $img->stripImage();
                $img->setImageFormat( 'webp' );
                $img->setImageCompressionQuality( $quality );
                $img->setOption( 'webp:method', '4' );
                $img->writeImage( $tmp );
                $img->clear();
                $img->destroy();
                if ( is_file( $tmp ) && filesize( $tmp ) > 0 ) {
                    @rename( $tmp, $webp_path );
                    return true;
                }
                @unlink( $tmp );
            } catch ( \Throwable $e ) {
                @unlink( $tmp );
            }
        }

        if ( function_exists( 'imagewebp' ) ) {
            $gd = ( $mime === 'image/png' && function_exists( 'imagecreatefrompng' ) )
                ? @imagecreatefrompng( $src_path )
                : ( function_exists( 'imagecreatefromjpeg' ) ? @imagecreatefromjpeg( $src_path ) : false );
            if ( $gd ) {
                if ( $mime === 'image/png' ) {
                    @imagepalettetotruecolor( $gd );
                    @imagealphablending( $gd, true );
                    @imagesavealpha( $gd, true );
                }
                @imagewebp( $gd, $tmp, $quality );
                @imagedestroy( $gd );
                if ( is_file( $tmp ) && filesize( $tmp ) > 0 ) {
                    @rename( $tmp, $webp_path );
                    return true;
                }
                @unlink( $tmp );
            }
        }
        return false;
    }

    public function restore_all_backups() {
        $bdir = ZYCOM_Rocket::img_backup_dir();
        if ( ! is_dir( $bdir ) ) {
            return 0;
        }
        $uploads  = wp_upload_dir();
        $base     = trailingslashit( $uploads['basedir'] );
        $bbase    = trailingslashit( $bdir );
        $restored = 0;

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator( $bbase, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO )
        );
        foreach ( $it as $item ) {
            if ( ! $item->isFile() || $item->getExtension() === 'php' || $item->getFilename() === '.htaccess' ) {
                continue;
            }
            $rel  = substr( $item->getPathname(), strlen( $bbase ) );
            $orig = $base . $rel;
            if ( @copy( $item->getPathname(), $orig ) ) {
                @unlink( $orig . '.webp' );
                $restored++;
            }
        }
        global $wpdb;
        $wpdb->delete( $wpdb->postmeta, [ 'meta_key' => self::META_KEY ] );
        return $restored;
    }

    public function purge_backups() {
        $bdir = ZYCOM_Rocket::img_backup_dir();
        if ( ! is_dir( $bdir ) ) {
            return 0;
        }
        $deleted = 0;
        $it      = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator( $bdir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO ),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ( $it as $item ) {
            if ( $item->isFile() && $item->getExtension() !== 'php' && $item->getFilename() !== '.htaccess' ) {
                if ( @unlink( $item->getPathname() ) ) {
                    $deleted++;
                }
            }
        }
        return $deleted;
    }

    public function on_delete_attachment( $attachment_id ) {
        $main = get_attached_file( $attachment_id );
        if ( ! $main ) {
            return;
        }
        @unlink( $main . '.webp' );
        $meta = wp_get_attachment_metadata( $attachment_id );
        $dir  = trailingslashit( dirname( $main ) );
        if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
            foreach ( $meta['sizes'] as $s ) {
                if ( ! empty( $s['file'] ) ) {
                    @unlink( $dir . $s['file'] . '.webp' );
                }
            }
        }
    }
}
