<?php
/**
 * Berlioz Dev — vérification de santé après correctif ou mise à jour.
 *
 * Teste l'accueil de chaque site actif (multisite) et la page de connexion du
 * site principal : HTTP 200 et aucune trace d'erreur fatale (« There has been
 * a critical error on this website » et ses traductions, « Fatal error »,
 * erreur de connexion à la base).
 *
 * La page de connexion masquée par une extension de sécurité (404/403 sans
 * trace d'erreur) n'est pas un échec : elle est signalée `hidden`.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Health_Check
{
    const TIMEOUT_PER_URL = 10;
    const MAX_SITES = 10;

    /** Motifs signalant une page cassée malgré un éventuel HTTP 200. */
    const ERROR_PATTERN = '/<b>(?:Fatal|Parse) error<\/b>|(?:PHP )?(?:Fatal|Parse) error:\s|Uncaught (?:Exception|Error|TypeError|ArgumentCountError)\b|There has been a critical error on (?:this|your) website|erreur critique sur (?:ce|votre) site|kritischer Fehler auf (?:deiner|dieser|Ihrer) Website|error crítico en (?:esta|tu) web|Error establishing a database connection|Erreur lors de la connexion à la base de données/i';

    /**
     * @return array{ok: bool, results: array}
     */
    public static function run($timeout = self::TIMEOUT_PER_URL)
    {
        $targets = array();
        foreach (self::active_sites() as $site) {
            $targets[] = array('id_shop' => $site['id_shop'], 'name' => $site['name'], 'url' => $site['url'], 'kind' => 'home');
        }
        $login = function_exists('wp_login_url') ? wp_login_url() : '';
        if ($login !== '') {
            $targets[] = array('id_shop' => self::main_id(), 'name' => 'wp-login.php', 'url' => $login, 'kind' => 'login');
        }

        $results = array();
        $ok = true;
        foreach ($targets as $target) {
            $check = self::check_url($target['url'], $timeout);
            if ($target['kind'] === 'login' && !$check['ok']
                && in_array($check['status'], array(403, 404), true) && $check['error'] === 'http status ' . $check['status']) {
                // Page de connexion déplacée (WPS Hide Login…) : pas une panne.
                $check = array('ok' => true, 'status' => $check['status'], 'error' => '', 'hidden' => true);
            }
            $results[] = array_merge($target, $check);
            $ok = $ok && $check['ok'];
        }

        if ($results === array()) {
            return array('ok' => true, 'results' => array(), 'note' => 'aucun site actif détecté');
        }

        return array('ok' => $ok, 'results' => $results);
    }

    private static function main_id()
    {
        return (function_exists('is_multisite') && is_multisite()) ? (int) get_main_site_id() : 1;
    }

    /** Sites actifs : [{id_shop, name, url}], bornés. */
    private static function active_sites()
    {
        $out = array();
        try {
            foreach (Berlioz_Inventory::shops() as $shop) {
                if (!empty($shop['active']) && $shop['url'] !== '') {
                    $out[] = $shop;
                }
                if (count($out) >= self::MAX_SITES) {
                    break;
                }
            }
        } catch (Throwable $e) {
            $out = array();
        }

        return $out;
    }

    /**
     * @return array{ok: bool, status: int, error: string}
     */
    public static function check_url($url, $timeout = self::TIMEOUT_PER_URL)
    {
        // Contourne les caches de page : on veut le rendu PHP réel.
        $url .= (strpos($url, '?') === false ? '?' : '&') . 'berlioz_health=' . time();
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, array(
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                // Appel vers son propre site : tolère les certificats auto-signés.
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_USERAGENT => 'berlioz-dev-healthcheck/1.0',
                CURLOPT_HTTPHEADER => array('Cache-Control: no-cache'),
            ));
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = (string) curl_error($ch);
            curl_close($ch);
        } elseif (function_exists('wp_remote_get')) {
            $res = wp_remote_get($url, array('timeout' => $timeout, 'redirection' => 3, 'sslverify' => false, 'user-agent' => 'berlioz-dev-healthcheck/1.0'));
            if (is_wp_error($res)) {
                return array('ok' => false, 'status' => 0, 'error' => $res->get_error_message());
            }
            $body = (string) wp_remote_retrieve_body($res);
            $status = (int) wp_remote_retrieve_response_code($res);
            $error = '';
        } else {
            return array('ok' => false, 'status' => 0, 'error' => 'no http transport');
        }

        return self::evaluate($body, $status, $error);
    }

    /** Verdict sur une réponse (méthode pure). */
    public static function evaluate($body, $status, $error = '')
    {
        if ($body === false) {
            return array('ok' => false, 'status' => (int) $status, 'error' => ($error !== '') ? $error : 'curl failure');
        }
        if (preg_match(self::ERROR_PATTERN, (string) $body)) {
            return array('ok' => false, 'status' => (int) $status, 'error' => 'error pattern found in body');
        }
        if ((int) $status !== 200) {
            return array('ok' => false, 'status' => (int) $status, 'error' => 'http status ' . (int) $status);
        }

        return array('ok' => true, 'status' => (int) $status, 'error' => '');
    }
}
