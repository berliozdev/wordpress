<?php
/**
 * Berlioz Dev — utilitaires communs (répertoire de données, fichiers,
 * identifiants). Aucune dépendance forte à WordPress : les fonctions WP sont
 * appelées derrière function_exists() pour rester testables hors WordPress.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Util
{
    /** Dossier des données d'exécution, sous le dossier des médias. */
    const DATA_DIR_NAME = 'berlioz-dev';

    /** @var string|null cache du répertoire de données (par requête) */
    private static $dataBase = null;

    /** Racine WordPress sans barre finale. */
    public static function root()
    {
        return rtrim(ABSPATH, '/\\');
    }

    /**
     * WP_CONTENT_DIR quand il est HORS de ABSPATH (Bedrock et dérivés), sinon
     * null. Dans ce cas, les chemins relatifs « wp-content/… » du protocole
     * (export, correctifs) désignent ce dossier.
     */
    public static function external_content_dir()
    {
        if (!defined('WP_CONTENT_DIR')) {
            return null;
        }
        $content = realpath(WP_CONTENT_DIR);
        $root = realpath(self::root());
        if ($content === false || $root === false) {
            return null;
        }
        if ($content === $root . '/wp-content') {
            return null;
        }
        if (strpos($content . '/', $root . '/') === 0) {
            return null; // dossier de contenu renommé mais sous ABSPATH : chemins réels
        }

        return $content;
    }

    /**
     * Dossier des médias du site principal (sans barre finale).
     */
    public static function uploads_base()
    {
        $base = '';
        try {
            if (function_exists('wp_upload_dir')) {
                $switched = false;
                if (function_exists('is_multisite') && is_multisite() && !is_main_site()) {
                    switch_to_blog(get_main_site_id());
                    $switched = true;
                }
                $info = wp_upload_dir(null, false);
                if ($switched) {
                    restore_current_blog();
                }
                if (is_array($info) && !empty($info['basedir'])) {
                    $base = (string) $info['basedir'];
                }
            }
        } catch (Throwable $e) {
            $base = '';
        }
        if ($base === '') {
            $base = (defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : self::root() . '/wp-content') . '/uploads';
        }

        return rtrim($base, '/\\');
    }

    /**
     * Répertoire de données wp-content/uploads/berlioz-dev/<aléatoire>[/sous-dossier],
     * créé à la volée et protégé (.htaccess « Require all denied » + index.php
     * + web.config). Le sous-dossier aléatoire (16 hex, persisté) rend les
     * chemins impossibles à deviner quand le serveur ignore le .htaccess (nginx).
     */
    public static function data_dir($sub = '')
    {
        if (self::$dataBase === null) {
            $top = self::uploads_base() . '/' . self::DATA_DIR_NAME;
            if (!is_dir($top)) {
                @mkdir($top, 0755, true);
            }
            self::protect_dir($top);
            $key = class_exists('Berlioz_Settings') ? Berlioz_Settings::data_key() : '';
            self::$dataBase = ($key !== '') ? $top . '/' . $key : $top;
            if (!is_dir(self::$dataBase)) {
                @mkdir(self::$dataBase, 0755, true);
            }
            self::protect_dir(self::$dataBase);
        }
        if ($sub === '') {
            return self::$dataBase;
        }
        $dir = self::$dataBase . '/' . trim($sub, '/');
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        return $dir;
    }

    /** Pour les tests : impose le répertoire de données. */
    public static function set_data_dir($dir)
    {
        self::$dataBase = ($dir === null) ? null : rtrim($dir, '/');
    }

    /** Dossier haut des données, relatif à ABSPATH (protégé contre les correctifs). */
    public static function data_dir_rel()
    {
        $top = self::uploads_base() . '/' . self::DATA_DIR_NAME;
        $root = self::root() . '/';
        if (strpos($top, $root) === 0) {
            return substr($top, strlen($root));
        }

        return 'wp-content/uploads/' . self::DATA_DIR_NAME;
    }

    /** Protège un dossier contre l'accès HTTP (Apache, LiteSpeed, IIS). */
    public static function protect_dir($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        }
        if (!is_file($dir . '/index.php')) {
            @file_put_contents($dir . '/index.php', "<?php\nheader('HTTP/1.1 404 Not Found');\nexit;\n");
        }
        if (!is_file($dir . '/web.config')) {
            @file_put_contents($dir . '/web.config', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n");
        }
    }

    /** Octets aléatoires sûrs ; lève une exception plutôt que de dégrader. */
    public static function random_bytes($length)
    {
        if (function_exists('random_bytes')) {
            return random_bytes($length);
        }
        if (function_exists('openssl_random_pseudo_bytes')) {
            $strong = false;
            $bytes = openssl_random_pseudo_bytes($length, $strong);
            if (is_string($bytes) && strlen($bytes) === $length && $strong) {
                return $bytes;
            }
        }
        throw new RuntimeException('Aucune source aléatoire sûre disponible');
    }

    /** Identifiant sûr pour un nom de fichier (snapshot, changeset). */
    public static function sanitize_id($id)
    {
        return (is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) ? $id : '';
    }

    /**
     * Exclusion d'un chemin relatif : nom de dossier banni à toute profondeur,
     * ou préfixe d'exclusion (un « * » final autorise un préfixe de nom :
     * « wp-content/backups* » couvre backups-dup-lite/, backupwordpress-x/…).
     */
    public static function is_excluded($rel, $basename, array $excludes, array $bannedNames = array('.git', '.svn', 'node_modules'))
    {
        if (in_array($basename, $bannedNames, true)) {
            return true;
        }
        foreach ($excludes as $exclude) {
            $exclude = trim((string) $exclude, '/');
            if ($exclude === '') {
                continue;
            }
            if (substr($exclude, -1) === '*') {
                $stem = substr($exclude, 0, -1);
                if ($stem !== '' && strpos($rel, $stem) === 0) {
                    return true;
                }
                continue;
            }
            if ($rel === $exclude || strpos($rel, $exclude . '/') === 0) {
                return true;
            }
        }

        return false;
    }

    /** Suppression récursive (liens symboliques supprimés, jamais suivis). */
    public static function rrmdir($dir)
    {
        if (is_link($dir)) {
            @unlink($dir);

            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        $items = @scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                self::rrmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    /**
     * Copie récursive d'un dossier (liens symboliques ignorés).
     *
     * @return bool vrai si tout a été copié
     */
    public static function copy_dir($src, $dest, array $skipNames = array())
    {
        if (!is_dir($src)) {
            return false;
        }
        if (!is_dir($dest) && !@mkdir($dest, 0755, true)) {
            return false;
        }
        $ok = true;
        $items = @scandir($src);
        if ($items === false) {
            return false;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..' || in_array($item, $skipNames, true)) {
                continue;
            }
            $from = $src . '/' . $item;
            $to = $dest . '/' . $item;
            if (is_link($from)) {
                continue;
            }
            if (is_dir($from)) {
                $ok = self::copy_dir($from, $to) && $ok;
            } elseif (!@copy($from, $to)) {
                $ok = false;
            }
        }

        return $ok;
    }

    /** Taille cumulée d'un dossier (octets), bornée en nombre de fichiers. */
    public static function dir_size($dir, $maxFiles = 200000)
    {
        $total = 0;
        $count = 0;
        $stack = array($dir);
        while ($stack !== array()) {
            $current = array_pop($stack);
            $items = @scandir($current);
            if ($items === false) {
                continue;
            }
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $path = $current . '/' . $item;
                if (is_link($path)) {
                    continue;
                }
                if (is_dir($path)) {
                    $stack[] = $path;
                } else {
                    $total += (int) @filesize($path);
                    if (++$count >= $maxFiles) {
                        return $total;
                    }
                }
            }
        }

        return $total;
    }

    /** Chaîne tronquée à $max octets, null si vide ou non chaîne. */
    public static function str_or_null($value, $max = 255)
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        return (strlen($value) > $max) ? substr($value, 0, $max) : $value;
    }

    /** Date SQL (UTC si $gmt) en ISO 8601, null pour vide ou « 0000-00-00 ». */
    public static function iso_date($value, $gmt = false)
    {
        $value = (string) $value;
        if ($value === '' || strpos($value, '0000-00-00') === 0) {
            return null;
        }
        $ts = strtotime($value . ($gmt ? ' UTC' : ''));

        return ($ts !== false) ? date('c', $ts) : null;
    }

    /** Vide l'opcache d'un fichier (ou de tout le cache), sans erreur. */
    public static function opcache_reset($file = null)
    {
        try {
            if ($file !== null && function_exists('opcache_invalidate')) {
                @opcache_invalidate($file, true);
            } elseif ($file === null && function_exists('opcache_reset')) {
                @opcache_reset();
            }
        } catch (Throwable $e) {
            // Sans importance.
        }
    }
}
