<?php
/**
 * Berlioz Dev — client HTTP sortant vers la plateforme (api.berlioz.dev).
 *
 * Tous les appels sortants portent l'en-tête X-Api-Key. Fournit aussi
 * l'upload PUT vers des URLs S3 présignées et le téléchargement de contenus
 * de correctifs. cURL est utilisé directement (comme le module PrestaShop :
 * envoi en flux des parts de 50 Mo, pas de filtre d'extension tierce sur les
 * appels) ; repli sur l'API HTTP de WordPress si cURL manque.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Api_Client
{
    const CONNECT_TIMEOUT = 5;
    const DEFAULT_TIMEOUT = 15;
    const UPLOAD_TIMEOUT = 60;
    const MAX_DOWNLOAD_BYTES = 52428800; // 50 Mo

    /** @var string */
    private $baseUrl;

    /** @var string */
    private $apiKey;

    /** @var int */
    private $timeout;

    public function __construct($baseUrl, $apiKey, $timeout = self::DEFAULT_TIMEOUT)
    {
        $this->baseUrl = rtrim((string) $baseUrl, '/');
        $this->apiKey = (string) $apiKey;
        $this->timeout = (int) $timeout;
    }

    /** @return array{ok: bool, status: int, body: mixed, error: string} */
    public function post($path, array $payload)
    {
        return $this->request('POST', $path, $payload);
    }

    /** @return array{ok: bool, status: int, body: mixed, error: string} */
    public function get($path)
    {
        return $this->request('GET', $path, null);
    }

    /**
     * Heartbeat / inventaire : {connector_version, inventory, callback: {url, secret}}.
     */
    public function heartbeat(array $inventory, array $callback)
    {
        $version = isset($inventory['connector']['version']) ? (string) $inventory['connector']['version'] : BERLIOZ_DEV_VERSION;

        return $this->post('/api/v1/connector/heartbeat', array(
            'connector_version' => $version,
            'inventory' => $inventory,
            'callback' => $callback,
        ));
    }

    /** Remontée d'une erreur. */
    public function ingest(array $event)
    {
        return $this->post('/api/v1/ingest', $event);
    }

    /** Configuration du connecteur (exclusions d'export…). */
    public function get_connector_config()
    {
        return $this->get('/api/v1/connector/config');
    }

    private function request($method, $path, $payload)
    {
        $url = $this->baseUrl . $path;
        $headers = array(
            'X-Api-Key' => $this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => self::user_agent(),
        );
        $body = null;
        if ($method === 'POST') {
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $headers['Content-Type'] = 'application/json';
        }

        if (!function_exists('curl_init')) {
            return self::wp_request($method, $url, $headers, $body, $this->timeout);
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return array('ok' => false, 'status' => 0, 'body' => null, 'error' => 'curl_init failed');
        }
        $lines = array();
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $opts = array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $lines,
        );
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = (string) curl_error($ch);
        curl_close($ch);

        return array(
            'ok' => ($raw !== false && $status >= 200 && $status < 300),
            'status' => $status,
            'body' => self::decode($raw),
            'error' => $error,
        );
    }

    private static function decode($raw)
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return ($decoded !== null) ? $decoded : $raw;
    }

    private static function wp_request($method, $url, array $headers, $body, $timeout)
    {
        if (!function_exists('wp_remote_request')) {
            return array('ok' => false, 'status' => 0, 'body' => null, 'error' => 'no http transport');
        }
        $args = array('method' => $method, 'headers' => $headers, 'timeout' => $timeout, 'redirection' => 0);
        if ($body !== null) {
            $args['body'] = $body;
        }
        $res = wp_remote_request($url, $args);
        if (is_wp_error($res)) {
            return array('ok' => false, 'status' => 0, 'body' => null, 'error' => $res->get_error_message());
        }
        $status = (int) wp_remote_retrieve_response_code($res);

        return array(
            'ok' => $status >= 200 && $status < 300,
            'status' => $status,
            'body' => self::decode(wp_remote_retrieve_body($res)),
            'error' => '',
        );
    }

    /**
     * Upload d'un fichier local vers une URL présignée S3 (HTTP PUT), sans
     * Content-Type (la présignature ne doit pas en imposer).
     *
     * @return array{ok: bool, status: int, error: string}
     */
    public static function upload_file($presignedUrl, $filePath, $timeout = self::UPLOAD_TIMEOUT)
    {
        $size = @filesize($filePath);
        if ($size === false) {
            return array('ok' => false, 'status' => 0, 'error' => 'cannot open local file');
        }
        if (!function_exists('curl_init')) {
            if (!function_exists('wp_remote_request')) {
                return array('ok' => false, 'status' => 0, 'error' => 'no http transport');
            }
            $res = wp_remote_request($presignedUrl, array(
                'method' => 'PUT',
                'body' => (string) file_get_contents($filePath),
                'timeout' => $timeout,
                'headers' => array('Content-Type' => ''),
            ));
            if (is_wp_error($res)) {
                return array('ok' => false, 'status' => 0, 'error' => $res->get_error_message());
            }
            $status = (int) wp_remote_retrieve_response_code($res);

            return array('ok' => $status >= 200 && $status < 300, 'status' => $status, 'error' => '');
        }
        $fh = @fopen($filePath, 'rb');
        if ($fh === false) {
            return array('ok' => false, 'status' => 0, 'error' => 'cannot open local file');
        }
        $ch = curl_init($presignedUrl);
        curl_setopt_array($ch, array(
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILE => $fh,
            CURLOPT_INFILESIZE => $size,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // Évite l'attente « Expect: 100-continue » sur certains proxys.
            CURLOPT_HTTPHEADER => array('Expect:'),
        ));
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = (string) curl_error($ch);
        curl_close($ch);
        fclose($fh);

        return array(
            'ok' => ($raw !== false && $status >= 200 && $status < 300),
            'status' => $status,
            'error' => $error,
        );
    }

    /**
     * Télécharge un contenu (correctif) en mémoire, borné en taille.
     *
     * @return string|false
     */
    public static function download($url, $maxBytes = self::MAX_DOWNLOAD_BYTES, $timeout = self::UPLOAD_TIMEOUT)
    {
        if (!preg_match('#^https?://#i', (string) $url)) {
            return false;
        }
        if (!function_exists('curl_init')) {
            if (!function_exists('wp_remote_get')) {
                return false;
            }
            $res = wp_remote_get($url, array('timeout' => $timeout, 'limit_response_size' => $maxBytes, 'redirection' => 3));
            if (is_wp_error($res) || (int) wp_remote_retrieve_response_code($res) !== 200) {
                return false;
            }

            return (string) wp_remote_retrieve_body($res);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_MAXFILESIZE => $maxBytes,
            CURLOPT_USERAGENT => self::user_agent(),
        ));
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $status < 200 || $status >= 300 || strlen($raw) > $maxBytes) {
            return false;
        }

        return $raw;
    }

    /**
     * Télécharge une URL vers un fichier local, borné en taille.
     *
     * @return string|null message d'erreur, null si succès
     */
    public static function download_to_file($url, $dest, $maxBytes = self::MAX_DOWNLOAD_BYTES, $timeout = 120)
    {
        if (!preg_match('#^https?://#i', (string) $url)) {
            return 'invalid url';
        }
        if (!function_exists('curl_init')) {
            $content = self::download($url, $maxBytes, $timeout);
            if ($content === false) {
                return 'download error';
            }

            return (@file_put_contents($dest, $content) === strlen($content)) ? null : 'destination unwritable';
        }
        $fh = @fopen($dest, 'wb');
        if ($fh === false) {
            return 'destination unwritable';
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_FILE => $fh,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FAILONERROR => true,
            CURLOPT_MAXFILESIZE => $maxBytes,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => self::user_agent(),
        ));
        $ok = curl_exec($ch);
        $error = $ok ? null : ((string) curl_error($ch) ?: 'download error');
        curl_close($ch);
        fclose($fh);
        if ($error !== null) {
            @unlink($dest);
        }

        return $error;
    }

    public static function user_agent()
    {
        $wp = isset($GLOBALS['wp_version']) ? (string) $GLOBALS['wp_version'] : 'unknown';
        $version = defined('BERLIOZ_DEV_VERSION') ? BERLIOZ_DEV_VERSION : 'unknown';

        return 'berlioz-dev/' . $version . ' WordPress/' . $wp . ' PHP/' . PHP_VERSION;
    }
}
