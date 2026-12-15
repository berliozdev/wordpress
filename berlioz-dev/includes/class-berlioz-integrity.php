<?php
/**
 * Berlioz Dev — scan d'intégrité des fichiers (action integrity_scan).
 *
 * Deux volets dans une même réponse :
 *  1. scan incrémental par date de modification (même contrat que le module
 *     PrestaShop) : fichiers modifiés/créés depuis `since`, avec taille,
 *     sha256 et indicateurs (php_in_writable_dir, suspicious_code:<motif>,
 *     core_file, external_redirect:<hôte>, htaccess_risk:<nature>,
 *     checksum_mismatch) ;
 *  2. sommes de contrôle officielles (bloc `checksums`) :
 *     - cœur : https://api.wordpress.org/core/checksums/1.0/ (md5 de chaque
 *       fichier de la version et de la langue installées) -> fichiers
 *       modifiés, manquants, et fichiers PHP inconnus dans wp-admin/ et
 *       wp-includes/ (signal de fichier implanté) ;
 *     - extensions de wordpress.org :
 *       https://downloads.wordpress.org/plugin-checksums/<slug>/<version>.json
 *       (sha256) -> fichiers modifiés et fichiers PHP ajoutés.
 *     Borné en temps ; `incomplete: true` si le budget est atteint.
 *
 * La classification (constats, alertes, quarantaine) revient à la
 * plateforme : le connecteur observe et rapporte.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Integrity
{
    const MAX_REPORTED = 400;
    const MAX_LISTED = 200;
    const MAX_SIGNATURE_SCAN_BYTES = 524288;
    const DEFAULT_BUDGET = 20;
    const CHECKSUM_CACHE_TTL = 604800;

    const PHP_EXTENSIONS = array('php', 'php3', 'php4', 'php5', 'php7', 'phtml', 'phar');

    /** Dossiers où un fichier PHP est un signal fort. */
    const NO_PHP_DIRS = array('wp-content/uploads');

    /**
     * Motifs suspects (« | » retiré à l'usage : la source de cette classe ne
     * doit pas elle-même correspondre aux motifs).
     */
    const SUSPICIOUS_PATTERNS = array(
        'eval|(base64_decode',
        'eval|(gzinflate',
        'eval|(gzuncompress',
        'eval|(str_rot13',
        'eval|($_',
        'assert|($_',
        'system|($_',
        'shell_exec|($_',
        'passthru|($_',
        'exec|($_',
        'popen|($_',
        'call_user_func|($_',
        'create_function|($_',
        'file_put_contents|($_',
        'fromChar|Code',
        'base64_decode|(strrev(',
    );

    /** Fichiers sensibles suivis individuellement (relatifs à ABSPATH). */
    const CORE_FILES = array('index.php', '.htaccess', 'wp-config.php', 'wp-settings.php', 'wp-load.php', 'wp-blog-header.php', '.user.ini', 'php.ini');

    /** Extensions qu'un .htaccess peut confier au moteur PHP sans soupçon. */
    const PHP_HANDLER_EXTENSIONS = '/^\.?(php\d*|phtml|phar|pht|phps|s?html?)$/i';

    /** Extensions non PHP visées par un bloc <Files> / <FilesMatch>. */
    const NON_PHP_IN_PATTERN = '/\b(jpe?g|png|gif|webp|ico|bmp|svg|txt|pdf|css|js|log|zip|xml|json)\b/i';

    /** Moteurs de recherche visés par un contenu servi aux seuls robots. */
    const SEARCH_ENGINES = '/google|bing|yahoo|yandex|baidu|duckduck/i';

    const SCAN_EXCLUDES = array(
        'wp-content/cache',
        'wp-content/upgrade',
        'wp-content/upgrade-temp-backup',
        'wp-content/uploads/berlioz-dev',
        'wp-content/updraft',
        'wp-content/ai1wm-backups',
    );

    /**
     * @param array $params {since?: int, checksums?: bool, plugins?: bool, budget_seconds?: int}
     */
    public static function scan(array $params)
    {
        $started = microtime(true);
        $budget = max(5, min(60, (int) (isset($params['budget_seconds']) ? $params['budget_seconds'] : self::DEFAULT_BUDGET)));
        $deadline = $started + $budget;
        $since = (int) (isset($params['since']) ? $params['since'] : 0);

        $checksums = null;
        $mismatch = array();
        if (!isset($params['checksums']) || $params['checksums']) {
            $checksums = self::checksums(!isset($params['plugins']) || $params['plugins'], $deadline);
            foreach ($checksums['core']['modified'] as $rel) {
                $mismatch[$rel] = 'core';
            }
            foreach ($checksums['plugins'] as $plugin) {
                foreach ($plugin['modified'] as $rel) {
                    $mismatch[$rel] = 'plugin';
                }
            }
        }

        $result = self::mtime_scan($since, $mismatch);
        $result['duration_ms'] = (int) round((microtime(true) - $started) * 1000);
        $result['checksums'] = $checksums;

        return $result;
    }

    /**
     * Scan incrémental par mtime.
     *
     * @return array{scanned:int,changed:int,reported:array,truncated:bool,scan_started:int}
     */
    public static function mtime_scan($since, array $mismatch = array(), $rootDir = null, array $extraExcludes = null)
    {
        $scanStarted = time();
        $rootDir = rtrim($rootDir !== null ? $rootDir : Berlioz_Util::root(), '/');
        $excludes = array_merge(self::SCAN_EXCLUDES, $extraExcludes !== null ? $extraExcludes : array(Berlioz_Util::data_dir_rel()));
        $scanned = 0;
        $changed = 0;
        $reported = array();
        $truncated = false;

        $stack = array('');
        while ($stack !== array()) {
            $relDir = array_pop($stack);
            $absDir = ($relDir === '') ? $rootDir : $rootDir . '/' . $relDir;
            $items = @scandir($absDir);
            if ($items === false) {
                continue;
            }
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $rel = ($relDir === '') ? $item : $relDir . '/' . $item;
                if (Berlioz_Util::is_excluded($rel, $item, $excludes, array('.git', '.svn', 'node_modules'))) {
                    continue;
                }
                $abs = $absDir . '/' . $item;
                if (is_link($abs)) {
                    continue;
                }
                if (is_dir($abs)) {
                    $stack[] = $rel;
                    continue;
                }
                if (!is_file($abs)) {
                    continue;
                }
                ++$scanned;
                $mtime = @filemtime($abs);
                $isMismatch = isset($mismatch[$rel]);
                if (!$isMismatch && ($mtime === false || $mtime <= $since)) {
                    continue;
                }
                ++$changed;
                if (count($reported) >= self::MAX_REPORTED) {
                    $truncated = true;
                    continue;
                }
                $entry = self::describe_file($rel, $abs, (int) $mtime);
                if ($isMismatch) {
                    $entry['flags'][] = 'checksum_mismatch:' . $mismatch[$rel];
                }
                $reported[] = $entry;
            }
        }

        return array(
            'scanned' => $scanned,
            'changed' => $changed,
            'reported' => $reported,
            'truncated' => $truncated,
            'scan_started' => $scanStarted,
        );
    }

    private static function describe_file($rel, $abs, $mtime)
    {
        $size = @filesize($abs);
        $flags = array();
        $extension = strtolower((string) pathinfo($rel, PATHINFO_EXTENSION));
        $isPhp = in_array($extension, self::PHP_EXTENSIONS, true);

        if ($isPhp && self::is_writable_dir($rel)) {
            $flags[] = 'php_in_writable_dir';
        }
        if (in_array($rel, self::CORE_FILES, true) || basename($rel) === '.htaccess') {
            $flags[] = 'core_file';
        }
        if (basename($rel) === '.htaccess') {
            $content = @file_get_contents($abs, false, null, 0, self::MAX_SIGNATURE_SCAN_BYTES);
            $host = ($content === false) ? null : self::external_redirect_host($content, self::site_hosts());
            if ($host !== null) {
                $flags[] = 'external_redirect:' . $host;
            }
            $risk = ($content === false) ? null : self::htaccess_risk($content);
            if ($risk !== null) {
                $flags[] = 'htaccess_risk:' . $risk;
            }
        }
        if ($isPhp || $extension === 'js') {
            $pattern = self::match_suspicious_pattern($abs);
            if ($pattern !== null) {
                $flags[] = 'suspicious_code:' . $pattern;
            }
        }

        return array(
            'path' => $rel,
            'size' => ($size === false) ? 0 : (int) $size,
            'mtime' => $mtime,
            'sha256' => @hash_file('sha256', $abs) ?: null,
            'flags' => $flags,
        );
    }

    /** Premier hôte externe vers lequel un .htaccess redirige (méthode pure). */
    public static function external_redirect_host($content, array $siteHosts)
    {
        $known = array();
        foreach ($siteHosts as $host) {
            $host = self::normalize_host($host);
            if ($host !== '') {
                $known[$host] = true;
            }
        }
        foreach (preg_split('/\r?\n/', (string) $content) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $tokens = preg_split('/\s+/', $line);
            $directive = strtolower($tokens[0]);
            if (in_array($directive, array('redirect', 'redirectmatch', 'redirectpermanent', 'redirecttemp'), true)) {
                $targets = array_slice($tokens, 1);
            } elseif (in_array($directive, array('rewriterule', 'errordocument'), true) && isset($tokens[2])) {
                $targets = array($tokens[2]);
            } else {
                continue;
            }
            foreach ($targets as $target) {
                $target = trim($target, '"\'');
                if (preg_match('#^https?://([^/:?\#\s]+)#i', $target, $m) !== 1) {
                    continue;
                }
                if (strpos($m[1], '%') !== false || strpos($m[1], '$') !== false) {
                    continue;
                }
                $host = self::normalize_host($m[1]);
                if ($host !== '' && !isset($known[$host])) {
                    return $host;
                }
            }
        }

        return null;
    }

    /**
     * Directive dangereuse d'un .htaccess, null sinon (méthode pure). WordPress
     * et les extensions réécrivent ces fichiers sans cesse : seul leur contenu
     * est un signal.
     *
     * - 'php_handler' : AddType / AddHandler qui confie au moteur PHP une
     *   extension non PHP (.jpg, .txt...), ou SetHandler / ForceType PHP hors
     *   d'un bloc <Files> / <FilesMatch> limité aux fichiers PHP ;
     * - 'auto_prepend' : php_value auto_prepend_file / auto_append_file (sauf
     *   le pare-feu de Wordfence) ;
     * - 'cloaking' : RewriteCond sur le navigateur ou le site d'origine qui
     *   vise un moteur de recherche, suivie d'une RewriteRule qui sert autre
     *   chose au lieu de bloquer.
     */
    public static function htaccess_risk($content)
    {
        $filesPattern = null;
        $engineCondition = false;
        foreach (preg_split('/\r?\n/', (string) $content) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (preg_match('#^<Files(?:Match)?\s+(.*)>$#i', $line, $m) === 1) {
                $filesPattern = $m[1];
                continue;
            }
            if (preg_match('#^</Files(?:Match)?>#i', $line) === 1) {
                $filesPattern = null;
                continue;
            }
            $tokens = preg_split('/\s+/', $line);
            $directive = strtolower($tokens[0]);
            $args = array_slice($tokens, 1);
            if (in_array($directive, array('addtype', 'addhandler'), true) && isset($args[1])
                && stripos($args[0], 'php') !== false) {
                foreach (array_slice($args, 1) as $extension) {
                    if (preg_match(self::PHP_HANDLER_EXTENSIONS, trim($extension, '"\'')) !== 1) {
                        return 'php_handler';
                    }
                }
            } elseif (in_array($directive, array('sethandler', 'forcetype'), true) && isset($args[0])
                && stripos($args[0], 'php') !== false) {
                if ($filesPattern === null || stripos($filesPattern, 'ph') === false
                    || preg_match(self::NON_PHP_IN_PATTERN, $filesPattern) === 1) {
                    return 'php_handler';
                }
            } elseif (in_array($directive, array('php_value', 'php_admin_value'), true) && isset($args[1])
                && in_array(strtolower($args[0]), array('auto_prepend_file', 'auto_append_file'), true)) {
                $target = strtolower(trim($args[1], '"\''));
                if ($target !== 'none' && basename($target) !== 'wordfence-waf.php') {
                    return 'auto_prepend';
                }
            } elseif ($directive === 'rewritecond' && isset($args[1])) {
                if (preg_match('#%\{HTTP_(USER_AGENT|REFERER)\}#i', $args[0]) === 1
                    && $args[1][0] !== '!' && preg_match(self::SEARCH_ENGINES, $args[1]) === 1) {
                    $engineCondition = true;
                }
            } elseif ($directive === 'rewriterule') {
                if ($engineCondition && isset($args[1]) && $args[1] !== '-'
                    && !self::rewrite_blocks(isset($args[2]) ? $args[2] : '')) {
                    return 'cloaking';
                }
                $engineCondition = false;
            }
        }

        return null;
    }

    /** Une RewriteRule qui refuse la requête ([F], [G], R=4xx) ? */
    private static function rewrite_blocks($flags)
    {
        return preg_match('/[\[,]\s*(F|G|forbidden|gone|R=4\d\d)\s*[,\]]/i', $flags) === 1;
    }

    private static function normalize_host($host)
    {
        $host = strtolower(trim((string) $host));
        $host = preg_replace('/:\d+$/', '', $host);

        return (strpos($host, 'www.') === 0) ? substr($host, 4) : $host;
    }

    private static function site_hosts()
    {
        static $hosts = null;
        if ($hosts !== null) {
            return $hosts;
        }
        $hosts = array();
        try {
            foreach (Berlioz_Inventory::shops() as $shop) {
                $h = parse_url($shop['url'], PHP_URL_HOST);
                if ($h) {
                    $hosts[] = $h;
                }
            }
            if (function_exists('site_url')) {
                $h = parse_url(site_url('/'), PHP_URL_HOST);
                if ($h) {
                    $hosts[] = $h;
                }
            }
        } catch (Throwable $e) {
            $hosts = array();
        }

        return $hosts;
    }

    private static function is_writable_dir($rel)
    {
        foreach (self::NO_PHP_DIRS as $dir) {
            if (strpos($rel, $dir . '/') === 0) {
                return true;
            }
        }

        return (bool) preg_match('#^wp-content/(?:cache|languages)/#', $rel);
    }

    private static function match_suspicious_pattern($abs)
    {
        $content = @file_get_contents($abs, false, null, 0, self::MAX_SIGNATURE_SCAN_BYTES);
        if ($content === false || $content === '') {
            return null;
        }
        $normalized = preg_replace('/\s+/', '', $content);
        if ($normalized === null) {
            $normalized = $content;
        }
        foreach (self::SUSPICIOUS_PATTERNS as $marked) {
            $pattern = str_replace('|', '', $marked);
            if (stripos($normalized, $pattern) !== false) {
                return $pattern;
            }
        }

        return null;
    }

    /* ------------------------------------------------------------------ */
    /* Sommes de contrôle officielles                                     */
    /* ------------------------------------------------------------------ */

    public static function checksums($withPlugins, $deadline)
    {
        $out = array('core' => self::core_checksums(), 'plugins' => array(), 'incomplete' => false);
        if (!$withPlugins) {
            return $out;
        }
        Berlioz_Inventory::load_admin_includes();
        foreach (get_plugins() as $file => $data) {
            if (microtime(true) >= $deadline) {
                $out['incomplete'] = true;
                break;
            }
            $slug = Berlioz_Inventory::plugin_slug($file);
            if (dirname($file) === '.' || empty($data['Version'])) {
                continue; // extension à fichier unique : pas de sommes publiées par dossier
            }
            $out['plugins'][] = self::plugin_checksums($slug, (string) $data['Version'], $deadline);
        }

        return $out;
    }

    /** Vérification du cœur contre les md5 officiels. */
    public static function core_checksums()
    {
        $version = Berlioz_Inventory::wp_version();
        $locale = isset($GLOBALS['wp_local_package']) ? (string) $GLOBALS['wp_local_package'] : 'en_US';
        $result = array('status' => 'error', 'version' => $version, 'locale' => $locale, 'checked' => 0, 'modified' => array(), 'missing' => array(), 'unexpected' => array());
        if (!function_exists('get_core_checksums') && is_file(ABSPATH . 'wp-admin/includes/update.php')) {
            require_once ABSPATH . 'wp-admin/includes/update.php';
        }
        if (!function_exists('get_core_checksums')) {
            return $result;
        }
        $sums = get_core_checksums($version, $locale);
        if (!is_array($sums) && $locale !== 'en_US') {
            $sums = get_core_checksums($version, 'en_US');
            $result['locale'] = 'en_US';
        }
        if (!is_array($sums)) {
            return $result;
        }
        $root = Berlioz_Util::root();
        $known = array();
        foreach ($sums as $rel => $md5) {
            $known[$rel] = true;
            if (strpos($rel, 'wp-content/') === 0) {
                continue; // thèmes et extensions livrés : mis à jour séparément
            }
            ++$result['checked'];
            $abs = $root . '/' . $rel;
            if (!is_file($abs)) {
                if (count($result['missing']) < self::MAX_LISTED) {
                    $result['missing'][] = $rel;
                }
                continue;
            }
            if (md5_file($abs) !== $md5 && count($result['modified']) < self::MAX_LISTED) {
                $result['modified'][] = $rel;
            }
        }
        foreach (array('wp-admin', 'wp-includes') as $dir) {
            foreach (self::php_files($root . '/' . $dir, $dir) as $rel) {
                if (!isset($known[$rel]) && count($result['unexpected']) < self::MAX_LISTED) {
                    $result['unexpected'][] = $rel;
                }
            }
        }
        $result['status'] = ($result['modified'] === array() && $result['unexpected'] === array()) ? 'ok' : 'modified';

        return $result;
    }

    /** Vérification d'une extension contre les sha256 publiés par wordpress.org. */
    public static function plugin_checksums($slug, $version, $deadline)
    {
        $result = array('slug' => $slug, 'version' => $version, 'status' => 'error', 'checked' => 0, 'modified' => array(), 'unexpected' => array());
        $data = self::fetch_plugin_checksums($slug, $version);
        if ($data === 'not_found') {
            $result['status'] = 'not_found'; // extension hors wordpress.org (ou version retirée)

            return $result;
        }
        if (!is_array($data)) {
            return $result;
        }
        $dir = WP_PLUGIN_DIR . '/' . $slug;
        foreach ($data as $rel => $sums) {
            if (microtime(true) >= $deadline) {
                $result['status'] = 'incomplete';

                return $result;
            }
            $abs = $dir . '/' . $rel;
            if (!is_file($abs)) {
                continue; // fichiers absents : souvent retirés par l'auteur du zip
            }
            ++$result['checked'];
            $expected = isset($sums['sha256']) ? (array) $sums['sha256'] : array();
            if ($expected !== array() && !in_array(hash_file('sha256', $abs), $expected, true)
                && count($result['modified']) < self::MAX_LISTED) {
                $result['modified'][] = 'wp-content/plugins/' . $slug . '/' . $rel;
            }
        }
        foreach (self::php_files($dir, '') as $rel) {
            if (!isset($data[$rel]) && count($result['unexpected']) < self::MAX_LISTED) {
                $result['unexpected'][] = 'wp-content/plugins/' . $slug . '/' . $rel;
            }
        }
        $result['status'] = ($result['modified'] === array() && $result['unexpected'] === array()) ? 'ok' : 'modified';

        return $result;
    }

    /** @return array|string|null fichiers => {md5, sha256}, 'not_found', ou null en erreur */
    private static function fetch_plugin_checksums($slug, $version)
    {
        if (!preg_match('/^[a-z0-9._-]+$/i', $slug) || !preg_match('/^[a-z0-9._-]+$/i', $version)) {
            return 'not_found';
        }
        $key = 'berlioz_dev_cks_' . md5($slug . '|' . $version);
        $cached = get_site_transient($key);
        if ($cached !== false) {
            return $cached;
        }
        $res = wp_remote_get('https://downloads.wordpress.org/plugin-checksums/' . rawurlencode($slug) . '/' . rawurlencode($version) . '.json', array('timeout' => 8));
        if (is_wp_error($res)) {
            return null;
        }
        $code = (int) wp_remote_retrieve_response_code($res);
        if ($code === 404) {
            set_site_transient($key, 'not_found', self::CHECKSUM_CACHE_TTL);

            return 'not_found';
        }
        $body = json_decode((string) wp_remote_retrieve_body($res), true);
        if ($code !== 200 || !is_array($body) || !isset($body['files']) || !is_array($body['files'])) {
            return null;
        }
        set_site_transient($key, $body['files'], self::CHECKSUM_CACHE_TTL);

        return $body['files'];
    }

    /** Fichiers PHP d'un dossier (relatifs, préfixés), bornés. */
    private static function php_files($dir, $prefix, $max = 20000)
    {
        $out = array();
        $stack = array('');
        while ($stack !== array() && count($out) < $max) {
            $relDir = array_pop($stack);
            $items = @scandir($relDir === '' ? $dir : $dir . '/' . $relDir);
            if ($items === false) {
                continue;
            }
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $rel = ($relDir === '') ? $item : $relDir . '/' . $item;
                $abs = $dir . '/' . $rel;
                if (is_link($abs)) {
                    continue;
                }
                if (is_dir($abs)) {
                    if (!in_array($item, array('.git', 'node_modules'), true)) {
                        $stack[] = $rel;
                    }
                } elseif (in_array(strtolower((string) pathinfo($item, PATHINFO_EXTENSION)), self::PHP_EXTENSIONS, true)) {
                    $out[] = ($prefix === '') ? $rel : $prefix . '/' . $rel;
                }
            }
        }

        return $out;
    }
}
