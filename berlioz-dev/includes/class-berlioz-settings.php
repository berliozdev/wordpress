<?php
/**
 * Berlioz Dev — configuration du connecteur.
 *
 * Options « berlioz_dev_* » dans wp_options ; en multisite, options de RÉSEAU
 * (get_site_option) : une seule clé API pour toute l'installation, comme la
 * configuration globale du module PrestaShop en multiboutique.
 *
 * La clé API et le secret de rappel sont chiffrés (Berlioz_Crypto).
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Settings
{
    const OPT_API_KEY = 'berlioz_dev_api_key';
    const OPT_CALLBACK_SECRET = 'berlioz_dev_callback_secret';
    const OPT_PLATFORM_URL = 'berlioz_dev_platform_url';
    const OPT_LAST_HEARTBEAT = 'berlioz_dev_last_heartbeat';
    const OPT_LAST_HB_STATUS = 'berlioz_dev_last_hb_status';
    const OPT_LAST_ERRORSCAN = 'berlioz_dev_last_errorscan';
    const OPT_BROWSER_TOKEN = 'berlioz_dev_browser_token';
    const OPT_DATA_KEY = 'berlioz_dev_data_key';
    const OPT_ADMIN_IPS = 'berlioz_dev_admin_ips';

    /** Toutes les options (désinstallation). */
    const ALL_OPTIONS = array(
        self::OPT_API_KEY,
        self::OPT_CALLBACK_SECRET,
        self::OPT_PLATFORM_URL,
        self::OPT_LAST_HEARTBEAT,
        self::OPT_LAST_HB_STATUS,
        self::OPT_LAST_ERRORSCAN,
        self::OPT_BROWSER_TOKEN,
        self::OPT_DATA_KEY,
        self::OPT_ADMIN_IPS,
    );

    const DEFAULT_PLATFORM_URL = 'https://api.berlioz.dev';

    /** Route REST du point d'entrée plateforme. */
    const REST_NAMESPACE = 'berlioz/v1';
    const REST_ROUTE = '/api';

    public static function get($key, $default = '')
    {
        if (!function_exists('get_option')) {
            return $default;
        }
        $value = (function_exists('is_multisite') && is_multisite())
            ? get_site_option($key, $default)
            : get_option($key, $default);

        return ($value === false) ? $default : $value;
    }

    public static function set($key, $value)
    {
        if (function_exists('is_multisite') && is_multisite()) {
            return update_site_option($key, $value);
        }

        return update_option($key, $value, false);
    }

    public static function delete($key)
    {
        if (function_exists('is_multisite') && is_multisite()) {
            return delete_site_option($key);
        }

        return delete_option($key);
    }

    /* ---------------------------------------------------------------- */

    public static function platform_url()
    {
        $url = rtrim((string) self::get(self::OPT_PLATFORM_URL, ''), '/');

        return ($url !== '') ? $url : self::DEFAULT_PLATFORM_URL;
    }

    public static function api_key()
    {
        return Berlioz_Crypto::decrypt((string) self::get(self::OPT_API_KEY, ''));
    }

    /** @return bool false si la clé n'a pas pu être chiffrée (rien n'est enregistré) */
    public static function store_api_key($apiKey)
    {
        $apiKey = trim((string) $apiKey);
        $stored = Berlioz_Crypto::encrypt($apiKey);
        if ($apiKey !== '' && $stored === '') {
            return false;
        }
        self::set(self::OPT_API_KEY, $stored);
        // Jeton du capteur navigateur = SHA256 de la clé (non réversible),
        // en clair pour être lu sans déchiffrement à chaque page.
        self::set(self::OPT_BROWSER_TOKEN, $apiKey !== '' ? hash('sha256', $apiKey) : '');

        return true;
    }

    public static function browser_token()
    {
        return (string) self::get(self::OPT_BROWSER_TOKEN, '');
    }

    /** Secret de rappel en clair, '' s'il n'existe pas (ou plus lisible). */
    public static function callback_secret()
    {
        $secret = Berlioz_Crypto::decrypt((string) self::get(self::OPT_CALLBACK_SECRET, ''));

        return preg_match('/^[a-f0-9]{64}$/', $secret) ? $secret : '';
    }

    /** Secret de rappel, généré au premier besoin (64 hex), jamais régénéré ensuite. */
    public static function ensure_callback_secret()
    {
        $existing = self::callback_secret();
        if ($existing !== '') {
            return $existing;
        }
        $secret = bin2hex(Berlioz_Util::random_bytes(32));
        $stored = Berlioz_Crypto::encrypt($secret);
        if ($stored === '') {
            // Sans chiffrement, pas de secret : aucune requête entrante acceptée
            return '';
        }
        self::set(self::OPT_CALLBACK_SECRET, $stored);

        return $secret;
    }

    /** Sous-dossier aléatoire du répertoire de données (16 hex, persisté). */
    public static function data_key()
    {
        $key = (string) self::get(self::OPT_DATA_KEY, '');
        if (preg_match('/^[a-f0-9]{16}$/', $key)) {
            return $key;
        }
        if (!function_exists('update_option')) {
            return '';
        }
        try {
            $key = bin2hex(Berlioz_Util::random_bytes(8));
        } catch (Throwable $e) {
            return '';
        }
        self::set(self::OPT_DATA_KEY, $key);

        return $key;
    }

    /**
     * URL de rappel : forme « ?rest_route= » sur le site principal (marche sans
     * permaliens et quand /wp-json/ est réécrit ou bloqué).
     */
    public static function callback_url()
    {
        $home = (function_exists('is_multisite') && is_multisite())
            ? get_home_url(get_main_site_id(), '/')
            : home_url('/');

        return rtrim($home, '/') . '/?rest_route=/' . self::REST_NAMESPACE . self::REST_ROUTE;
    }

    /** Forme « jolie » équivalente (affichage). */
    public static function pretty_callback_url()
    {
        return function_exists('rest_url') ? rest_url(self::REST_NAMESPACE . self::REST_ROUTE) : '';
    }

    /** @return array{url: string, secret: string} */
    public static function callback_descriptor()
    {
        return array(
            'url' => self::callback_url(),
            'secret' => self::ensure_callback_secret(),
        );
    }

    public static function client($timeout = Berlioz_Api_Client::DEFAULT_TIMEOUT)
    {
        return new Berlioz_Api_Client(self::platform_url(), self::api_key(), $timeout);
    }

    /** Capacité requise pour la page de réglages. */
    public static function capability()
    {
        return (function_exists('is_multisite') && is_multisite()) ? 'manage_network_options' : 'manage_options';
    }
}
