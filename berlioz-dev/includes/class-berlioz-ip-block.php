<?php
/**
 * Berlioz Dev — blocage d'adresses IP par le .htaccess du site (action
 * block_ips). Reprise de BerliozIpBlock (module PrestaShop).
 *
 * Les IP vivent dans un bloc à marqueurs dédié, distinct du bloc des
 * correctifs (« # BEGIN Berlioz ») et du bloc de WordPress
 * (« # BEGIN WordPress ») :
 *
 *   # BEGIN Berlioz IP
 *   ...règles Apache 2.2 et 2.4...
 *   # END Berlioz IP
 *
 * Posé en tête du .htaccess du dossier d'accueil (get_home_path()), remplacé
 * sur place s'il existe, retiré si la liste devient vide. WordPress ne
 * réécrit que son propre bloc. Sous nginx le .htaccess n'est pas lu :
 * la réponse le signale (applies=false).
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Ip_Block
{
    const BLOCK_BEGIN = '# BEGIN Berlioz IP';
    const BLOCK_END = '# END Berlioz IP';
    const MAX_ENTRIES = 500;
    const BACKUPS_KEPT = 5;

    /**
     * {add?: [str], remove?: [str]} ; payload vide = lecture seule.
     *
     * @return array{success:bool,blocked:array,rejected:array,sha256:?string,server_software:string,applies:bool,error?:string}
     */
    public static function run(array $payload, $rootDir = null, $backupDir = null, $serverSoftware = null)
    {
        $rootDir = rtrim($rootDir !== null ? $rootDir : self::home_dir(), '/');
        if ($serverSoftware === null) {
            $serverSoftware = isset($_SERVER['SERVER_SOFTWARE']) ? (string) $_SERVER['SERVER_SOFTWARE'] : '';
        }
        $file = $rootDir . '/.htaccess';
        $current = is_file($file) ? (string) @file_get_contents($file) : '';

        $rejected = array();
        $add = self::normalize_list(isset($payload['add']) ? $payload['add'] : array(), $rejected);
        $remove = self::normalize_list(isset($payload['remove']) ? $payload['remove'] : array(), $rejected);

        $blocked = self::parse_blocked($current);
        $next = array_values(array_diff($blocked, $remove));
        foreach ($add as $ip) {
            if (in_array($ip, $next, true) || in_array($ip, $remove, true)) {
                continue;
            }
            if (count($next) >= self::MAX_ENTRIES) {
                $rejected[] = $ip;
                continue;
            }
            $next[] = $ip;
        }

        $result = array(
            'success' => true,
            'blocked' => $next,
            'rejected' => array_values(array_unique($rejected)),
            'sha256' => is_file($file) ? (@hash_file('sha256', $file) ?: null) : null,
            'server_software' => $serverSoftware,
            'applies' => self::htaccess_applies($serverSoftware),
        );

        $updated = self::apply_block($current, $next);
        if ($updated === $current) {
            return $result;
        }

        $error = self::write_atomic($file, $updated, $current, $backupDir);
        if ($error !== null) {
            $result['success'] = false;
            $result['error'] = $error;
            $result['blocked'] = $blocked;

            return $result;
        }
        clearstatcache(true, $file);
        $result['sha256'] = @hash_file('sha256', $file) ?: null;

        return $result;
    }

    /** Dossier où WordPress écrit son .htaccess. */
    private static function home_dir()
    {
        if (!function_exists('get_home_path') && is_file(ABSPATH . 'wp-admin/includes/file.php')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        return function_exists('get_home_path') ? get_home_path() : ABSPATH;
    }

    /** Apache et LiteSpeed lisent le .htaccess ; nginx (ou inconnu) non. */
    public static function htaccess_applies($serverSoftware)
    {
        $software = strtolower((string) $serverSoftware);

        return strpos($software, 'apache') !== false || strpos($software, 'litespeed') !== false;
    }

    /** IP ou CIDR normalisé, null si invalide (/0 refusé). */
    public static function normalize($entry)
    {
        if (!is_string($entry)) {
            return null;
        }
        $entry = trim($entry);
        if ($entry === '' || strlen($entry) > 64) {
            return null;
        }
        $mask = null;
        if (strpos($entry, '/') !== false) {
            $parts = explode('/', $entry);
            if (count($parts) !== 2 || !ctype_digit($parts[1])) {
                return null;
            }
            $entry = $parts[0];
            $mask = (int) $parts[1];
        }
        $isV4 = filter_var($entry, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $isV6 = !$isV4 && filter_var($entry, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        if (!$isV4 && !$isV6) {
            return null;
        }
        $packed = @inet_pton($entry);
        $canonical = ($packed !== false) ? @inet_ntop($packed) : false;
        $ip = is_string($canonical) ? strtolower($canonical) : strtolower($entry);
        if ($mask === null) {
            return $ip;
        }
        if ($mask < 1 || $mask > ($isV4 ? 32 : 128)) {
            return null;
        }

        return $ip . '/' . $mask;
    }

    /** IP présentes dans le bloc, normalisées. */
    public static function parse_blocked($content)
    {
        $inner = self::extract_inner($content);
        if ($inner === null) {
            return array();
        }
        $ips = array();
        foreach (preg_split('/\r?\n/', $inner) as $line) {
            if (preg_match('/^\s*Require\s+not\s+ip\s+(.+?)\s*$/i', $line, $m) !== 1) {
                continue;
            }
            foreach (preg_split('/\s+/', $m[1]) as $token) {
                $ip = self::normalize($token);
                if ($ip !== null && !in_array($ip, $ips, true)) {
                    $ips[] = $ip;
                }
            }
        }

        return $ips;
    }

    /** Contenu du bloc (sans marqueurs). */
    public static function render_inner(array $ips)
    {
        $lines = array('<IfModule mod_authz_core.c>', '<RequireAll>', 'Require all granted');
        foreach ($ips as $ip) {
            $lines[] = 'Require not ip ' . $ip;
        }
        $lines[] = '</RequireAll>';
        $lines[] = '</IfModule>';
        $lines[] = '<IfModule !mod_authz_core.c>';
        $lines[] = 'Order Allow,Deny';
        $lines[] = 'Allow from all';
        foreach ($ips as $ip) {
            $lines[] = 'Deny from ' . $ip;
        }
        $lines[] = '</IfModule>';

        return implode("\n", $lines);
    }

    /** Pose, remplace ou retire le bloc (méthode pure). */
    public static function apply_block($current, array $ips)
    {
        $pattern = self::block_pattern();
        if ($ips === array()) {
            if (preg_match($pattern, $current) !== 1) {
                return $current;
            }

            return (string) preg_replace(substr($pattern, 0, -3) . '(?:\r?\n)?/ms', '', $current, 1);
        }
        $block = self::BLOCK_BEGIN . "\n" . self::render_inner($ips) . "\n" . self::BLOCK_END . "\n";
        if (preg_match($pattern, $current) === 1) {
            return (string) preg_replace($pattern, $block, $current, 1);
        }
        if ($current === '') {
            return $block;
        }

        return $block . "\n" . $current;
    }

    private static function block_pattern()
    {
        return '/^[ \t]*' . preg_quote(self::BLOCK_BEGIN, '/')
            . '[ \t]*\r?$.*?^[ \t]*' . preg_quote(self::BLOCK_END, '/')
            . '[ \t]*\r?\n?/ms';
    }

    private static function extract_inner($content)
    {
        $pattern = '/^[ \t]*' . preg_quote(self::BLOCK_BEGIN, '/')
            . '[ \t]*\r?\n(.*?)^[ \t]*' . preg_quote(self::BLOCK_END, '/') . '[ \t]*\r?$/ms';
        if (preg_match($pattern, (string) $content, $m) !== 1) {
            return null;
        }

        return $m[1];
    }

    private static function normalize_list($values, array &$rejected)
    {
        $out = array();
        if (!is_array($values)) {
            return $out;
        }
        foreach ($values as $value) {
            $ip = self::normalize($value);
            if ($ip === null) {
                $rejected[] = is_scalar($value) ? substr((string) $value, 0, 64) : '';
                continue;
            }
            if (!in_array($ip, $out, true)) {
                $out[] = $ip;
            }
        }

        return $out;
    }

    /** Sauvegarde puis écriture atomique ; message d'erreur ou null. */
    private static function write_atomic($file, $content, $previous, $backupDir)
    {
        $dir = dirname($file);
        $exists = is_file($file);
        if ($exists ? !is_writable($file) : !is_writable($dir)) {
            return 'Le fichier .htaccess du site n\'est pas inscriptible par PHP '
                . '(droits du fichier ou du dossier) : blocage impossible.';
        }
        if ($exists) {
            self::backup($previous, $backupDir);
        }
        if (is_writable($dir)) {
            $tmp = $dir . '/.htaccess.berlioz-' . bin2hex(Berlioz_Util::random_bytes(4));
            if (@file_put_contents($tmp, $content) === strlen($content)) {
                if ($exists) {
                    $perms = @fileperms($file);
                    if ($perms !== false) {
                        @chmod($tmp, $perms & 0777);
                    }
                }
                if (@rename($tmp, $file)) {
                    return null;
                }
            }
            @unlink($tmp);
        }
        if ($exists && @file_put_contents($file, $content, LOCK_EX) === strlen($content)) {
            return null;
        }

        return 'Écriture du fichier .htaccess impossible : blocage non appliqué.';
    }

    private static function backup($content, $backupDir)
    {
        if ($backupDir === null) {
            if (!function_exists('get_option')) {
                return;
            }
            $backupDir = Berlioz_Util::data_dir('ip-block');
        }
        if (!is_dir($backupDir)) {
            @mkdir($backupDir, 0755, true);
        }
        @file_put_contents($backupDir . '/htaccess-' . date('Ymd-His') . '-' . mt_rand(1000, 9999) . '.bak', $content);
        $files = glob($backupDir . '/htaccess-*.bak');
        if (is_array($files) && count($files) > self::BACKUPS_KEPT) {
            sort($files);
            foreach (array_slice($files, 0, count($files) - self::BACKUPS_KEPT) as $old) {
                @unlink($old);
            }
        }
    }
}
