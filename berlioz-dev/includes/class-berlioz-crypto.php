<?php
/**
 * Berlioz Dev — chiffrement des secrets stockés en base (clé API, secret de
 * rappel).
 *
 * Clés dérivées des constantes de wp-config.php (AUTH_KEY et
 * SECURE_AUTH_SALT, à défaut wp_salt()) : une copie de la base seule ne
 * suffit pas à relire les secrets.
 *
 *  - « encg1: » AES-256-GCM : base64(iv 12 o | tag 16 o | chiffré) ;
 *  - « encc1: » repli AES-256-CBC + HMAC-SHA256 (OpenSSL sans GCM) :
 *    base64(iv 16 o | hmac 32 o | chiffré) ;
 *  - sans OpenSSL : valeur stockée telle quelle (relue telle quelle).
 *
 * Si les sels de wp-config.php changent, les secrets deviennent illisibles :
 * la clé API est à ressaisir et le secret de rappel est régénéré puis
 * retransmis au heartbeat suivant.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Crypto
{
    const PREFIX_GCM = 'encg1:';
    const PREFIX_CBC = 'encc1:';

    /** @var string|null matière de clé imposée (tests) */
    private static $material = null;

    /** Pour les tests : impose la matière de clé. */
    public static function set_key_material($material)
    {
        self::$material = $material;
    }

    private static function material()
    {
        if (self::$material !== null) {
            return self::$material;
        }
        $parts = '';
        if (defined('AUTH_KEY')) {
            $parts .= AUTH_KEY;
        }
        if (defined('SECURE_AUTH_SALT')) {
            $parts .= '|' . SECURE_AUTH_SALT;
        }
        if (trim($parts, '|') === '' && function_exists('wp_salt')) {
            $parts = wp_salt('secure_auth');
        }

        return 'berlioz-dev|' . $parts;
    }

    private static function key($purpose)
    {
        return hash_hmac('sha256', 'berlioz-dev-' . $purpose, self::material(), true);
    }

    /**
     * Chiffre une valeur ; renvoie la valeur préfixée, ou '' si OpenSSL manque :
     * un secret n'est jamais stocké en clair.
     */
    public static function encrypt($plain)
    {
        $plain = (string) $plain;
        if ($plain === '' || !function_exists('openssl_encrypt')) {
            return '';
        }
        $methods = function_exists('openssl_get_cipher_methods') ? array_map('strtolower', openssl_get_cipher_methods()) : array();
        if (in_array('aes-256-gcm', $methods, true)) {
            $iv = Berlioz_Util::random_bytes(12);
            $tag = '';
            $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::key('enc'), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
            if (is_string($cipher) && strlen($tag) === 16) {
                return self::PREFIX_GCM . base64_encode($iv . $tag . $cipher);
            }
        }
        $iv = Berlioz_Util::random_bytes(16);
        $cipher = openssl_encrypt($plain, 'aes-256-cbc', self::key('enc'), OPENSSL_RAW_DATA, $iv);
        if (!is_string($cipher)) {
            return '';
        }
        $mac = hash_hmac('sha256', $iv . $cipher, self::key('mac'), true);

        return self::PREFIX_CBC . base64_encode($iv . $mac . $cipher);
    }

    /**
     * Déchiffre une valeur stockée ; '' si elle est illisible (sels changés,
     * altération). Une valeur sans préfixe est renvoyée telle quelle.
     */
    public static function decrypt($stored)
    {
        $stored = (string) $stored;
        if ($stored === '') {
            return '';
        }
        if (strpos($stored, self::PREFIX_GCM) === 0) {
            $raw = base64_decode(substr($stored, strlen(self::PREFIX_GCM)), true);
            if ($raw === false || strlen($raw) < 29 || !function_exists('openssl_decrypt')) {
                return '';
            }
            $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key('enc'), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));

            return is_string($plain) ? $plain : '';
        }
        if (strpos($stored, self::PREFIX_CBC) === 0) {
            $raw = base64_decode(substr($stored, strlen(self::PREFIX_CBC)), true);
            if ($raw === false || strlen($raw) < 49 || !function_exists('openssl_decrypt')) {
                return '';
            }
            $iv = substr($raw, 0, 16);
            $mac = substr($raw, 16, 32);
            $cipher = substr($raw, 48);
            if (!hash_equals(hash_hmac('sha256', $iv . $cipher, self::key('mac'), true), $mac)) {
                return '';
            }
            $plain = openssl_decrypt($cipher, 'aes-256-cbc', self::key('enc'), OPENSSL_RAW_DATA, $iv);

            return is_string($plain) ? $plain : '';
        }

        return $stored;
    }
}
