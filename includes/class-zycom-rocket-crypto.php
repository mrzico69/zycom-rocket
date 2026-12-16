<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Encrypts sensitive tokens (Telegram Bot Token) at rest using AES-256-GCM
 * keyed from WordPress salts.
 */
class ZYCOM_Rocket_Crypto {

    const PREFIX = 'zyrenc_v1:';

    private static function get_key() {
        $material = defined( 'AUTH_KEY' ) ? AUTH_KEY : '';
        $salt     = defined( 'SECURE_AUTH_SALT' ) ? SECURE_AUTH_SALT : ABSPATH;
        return hash( 'sha256', $material . '|' . $salt . '|zycom_rocket', true );
    }

    public static function encrypt( $plaintext ) {
        $plaintext = (string) $plaintext;
        if ( $plaintext === '' || strpos( $plaintext, self::PREFIX ) === 0 ) {
            return $plaintext;
        }
        if ( ! function_exists( 'openssl_encrypt' ) || ! in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
            return $plaintext;
        }
        $iv  = random_bytes( 12 );
        $tag = '';
        $ct  = openssl_encrypt( $plaintext, 'aes-256-gcm', self::get_key(), OPENSSL_RAW_DATA, $iv, $tag );
        if ( $ct === false ) {
            return $plaintext;
        }
        return self::PREFIX . bin2hex( $iv . $tag . $ct );
    }

    public static function decrypt( $stored ) {
        $stored = (string) $stored;
        if ( $stored === '' ) {
            return '';
        }
        if ( strpos( $stored, self::PREFIX ) !== 0 ) {
            return $stored;
        }
        if ( ! function_exists( 'openssl_decrypt' ) ) {
            return '';
        }
        $raw = @hex2bin( substr( $stored, strlen( self::PREFIX ) ) );
        if ( $raw === false || strlen( $raw ) < 29 ) {
            return '';
        }
        $iv  = substr( $raw, 0, 12 );
        $tag = substr( $raw, 12, 16 );
        $ct  = substr( $raw, 28 );
        $pt  = openssl_decrypt( $ct, 'aes-256-gcm', self::get_key(), OPENSSL_RAW_DATA, $iv, $tag );
        return $pt !== false ? $pt : '';
    }
}
