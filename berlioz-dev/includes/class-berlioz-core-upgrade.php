<?php
/**
 * Berlioz Dev — mise à jour du cœur WordPress sur le site réel.
 *
 *  - core_upgrade_probe : capacité (écritures directes, espace disque, offre
 *    de mise à jour, exigences PHP/MySQL de la cible) ; lecture seule ;
 *  - core_upgrade_run : sauvegarde des fichiers du cœur (wp-admin/,
 *    wp-includes/, fichiers PHP racine hors wp-config.php) et des tables du
 *    cœur, Core_Upgrader, health check, retour arrière automatique ;
 *  - core_upgrade_status : version courante, verrou de mise à jour, mode
 *    maintenance.
 *
 * Politique par défaut identique au mode strict de la plateforme : même
 * branche mineure seulement (6.8.1 -> 6.8.3, pas 6.8 -> 6.9) ; une version
 * d'une autre branche exige `allow_major: true`.
 *
 * Le connecteur ne juge pas la compatibilité des extensions : la plateforme
 * prend son propre snapshot S3 avant de lancer core_upgrade_run et décide.
 * L'appel est synchrone (souvent 30 à 90 s) : délai d'attente long côté
 * plateforme.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Core_Upgrade
{
    /** Taille max des tables du cœur sauvegardées intégralement (octets). */
    const DB_BACKUP_MAX_BYTES = 209715200;

    /** Tables du cœur (sans préfixe), sauvegardées avant la mise à jour. */
    const CORE_TABLES = array('options', 'users', 'usermeta', 'posts', 'postmeta', 'comments', 'commentmeta',
        'terms', 'term_taxonomy', 'term_relationships', 'termmeta', 'links');

    /** Tables réseau (multisite). */
    const NETWORK_TABLES = array('site', 'sitemeta', 'blogs', 'blogmeta', 'signups', 'registration_log');

    /** Tables indispensables même au-delà de la limite de taille. */
    const ESSENTIAL_TABLES = array('options', 'site', 'sitemeta', 'blogs', 'blogmeta');

    public static function run($op, array $params)
    {
        switch ($op) {
            case 'core_upgrade_probe':
            case 'core_upgrade_precheck':
                return self::probe($params);
            case 'core_upgrade_run':
                return self::upgrade($params);
            case 'core_upgrade_status':
                return self::status();
            default:
                return array('ok' => false, 'status' => 400, 'error' => 'unknown_core_upgrade_op');
        }
    }

    private static function load()
    {
        Berlioz_Upgrader::load_wp_admin();
        foreach (array('class-core-upgrader.php') as $inc) {
            if (is_file(ABSPATH . 'wp-admin/includes/' . $inc)) {
                require_once ABSPATH . 'wp-admin/includes/' . $inc;
            }
        }
    }

    /** Branche « x.y » d'une version. */
    public static function branch($version)
    {
        $parts = explode('.', (string) $version);

        return $parts[0] . '.' . (isset($parts[1]) ? (int) $parts[1] : 0);
    }

    /**
     * Choix de l'offre (méthode pure) : version demandée, sinon la plus haute
     * de la même branche ; null si rien d'admissible.
     *
     * @param array $offers objets {current, response, locale, php_version, mysql_version, packages}
     */
    public static function pick_offer(array $offers, $currentVersion, $wanted, $allowMajor)
    {
        $best = null;
        foreach ($offers as $offer) {
            if (!is_object($offer) || empty($offer->current) || !isset($offer->response)
                || !in_array($offer->response, array('upgrade', 'autoupdate'), true)) {
                continue;
            }
            $v = (string) $offer->current;
            if (version_compare($v, $currentVersion, '<=')) {
                continue;
            }
            if ($wanted !== '') {
                if ($v === $wanted) {
                    $best = $offer;
                    break;
                }
                continue;
            }
            if (!$allowMajor && self::branch($v) !== self::branch($currentVersion)) {
                continue;
            }
            if ($best === null || version_compare($v, (string) $best->current, '>')) {
                $best = $offer;
            }
        }
        if ($best !== null && !$allowMajor && self::branch((string) $best->current) !== self::branch($currentVersion)) {
            return null;
        }

        return $best;
    }

    private static function offers()
    {
        wp_version_check(array(), true);
        $updates = get_core_updates(array('dismissed' => true));

        return is_array($updates) ? $updates : array();
    }

    /** Majeure admise : allow_major: true ou strict: false (strict par défaut). */
    private static function allow_major(array $params)
    {
        if (!empty($params['allow_major'])) {
            return true;
        }

        return array_key_exists('strict', $params) && !$params['strict'];
    }

    /** Version visée : version, à défaut target. */
    private static function wanted(array $params)
    {
        if (isset($params['version']) && (string) $params['version'] !== '') {
            return (string) $params['version'];
        }

        return isset($params['target']) ? (string) $params['target'] : '';
    }

    public static function probe(array $params)
    {
        self::load();
        $current = Berlioz_Inventory::wp_version();
        $offers = self::offers();
        $allowMajor = self::allow_major($params);
        $wanted = self::wanted($params);
        $offer = self::pick_offer($offers, $current, $wanted, $allowMajor);
        $free = @disk_free_space(ABSPATH);
        $writable = is_writable(ABSPATH) && is_writable(ABSPATH . 'wp-admin') && is_writable(ABSPATH . WPINC);
        $fsReady = $writable && Berlioz_Upgrader::filesystem_ready(ABSPATH);
        $phpOk = $offer === null || empty($offer->php_version) || version_compare(PHP_VERSION, $offer->php_version, '>=');
        $mysqlVersion = Berlioz_Inventory::mysql_version();
        $mysqlOk = $offer === null || empty($offer->mysql_version) || $mysqlVersion === null
            || stripos($mysqlVersion, 'mariadb') !== false || version_compare($mysqlVersion, $offer->mysql_version, '>=');

        $available = array();
        foreach ($offers as $o) {
            if (is_object($o) && !empty($o->current) && isset($o->response) && $o->response !== 'latest') {
                $available[] = array('version' => (string) $o->current, 'locale' => isset($o->locale) ? (string) $o->locale : null, 'response' => (string) $o->response);
            }
        }

        $locked = (bool) get_option('core_updater.lock');
        $enoughDisk = ($free === false || $free > 200 * 1048576);
        $reasons = array();
        if ($offer === null) {
            $reasons[] = $wanted !== '' ? 'version_not_offered' : 'no_update_available';
        }
        if (!$writable) {
            $reasons[] = 'core_not_writable';
        } elseif (!$fsReady) {
            $reasons[] = 'filesystem_unavailable';
        }
        if (!$phpOk) {
            $reasons[] = 'php_too_old';
        }
        if (!$mysqlOk) {
            $reasons[] = 'mysql_too_old';
        }
        if (!$enoughDisk) {
            $reasons[] = 'disk_space';
        }
        if ($locked) {
            $reasons[] = 'locked';
        }

        return array(
            'ok' => true,
            'status' => 200,
            'cms' => 'wordpress',
            'current' => $current,
            'reasons' => $reasons,
            'wp_version' => $current,
            'available' => $available,
            'target' => $offer !== null ? (string) $offer->current : null,
            'target_locale' => $offer !== null && isset($offer->locale) ? (string) $offer->locale : null,
            'target_php' => $offer !== null && isset($offer->php_version) ? (string) $offer->php_version : null,
            'target_mysql' => $offer !== null && isset($offer->mysql_version) ? (string) $offer->mysql_version : null,
            'php_ok' => $phpOk,
            'mysql_ok' => $mysqlOk,
            'writable' => $writable,
            'filesystem_direct' => $fsReady,
            'disk_free_mb' => ($free !== false) ? (int) round($free / 1048576) : null,
            'multisite' => is_multisite(),
            'locked' => $locked,
            'capable' => $reasons === array(),
        );
    }

    /** Version du cœur sur le disque (la mémoire peut être antérieure). */
    public static function disk_version()
    {
        $versionFile = ABSPATH . WPINC . '/version.php';
        if (is_file($versionFile) && preg_match('/\$wp_version\s*=\s*\'([^\']+)\'/', (string) file_get_contents($versionFile), $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * Restaure une sauvegarde de core_upgrade_run (rollback {backup_id}).
     *
     * @return array|null null si l'identifiant n'est pas une sauvegarde du cœur
     */
    public static function rollback_backup($backupId)
    {
        if (!preg_match('/^[0-9.]+_\d+$/', (string) $backupId)) {
            return null;
        }
        $backupDir = Berlioz_Util::data_dir('core-backups') . '/' . $backupId;
        if (!is_dir($backupDir . '/files')) {
            return null;
        }
        $before = self::disk_version();
        $result = self::restore($backupDir, array('dir' => $backupDir . '/db'));

        return array(
            'status' => $result['ok'] ? 200 : 500,
            'ok' => $result['ok'],
            'backup_id' => $backupId,
            'previous_version' => $before,
            'version' => self::disk_version(),
            'rolled_back' => $result['ok'],
            'errors' => $result['errors'],
        );
    }

    public static function status()
    {
        $version = self::disk_version();

        return array(
            'ok' => true,
            'status' => 200,
            'running' => (bool) get_option('core_updater.lock'),
            'wp_version' => $version,
            'db_version' => (string) get_option('db_version'),
            'maintenance' => is_file(ABSPATH . '.maintenance'),
        );
    }

    public static function upgrade(array $params)
    {
        self::load();
        @set_time_limit(600);
        $from = Berlioz_Inventory::wp_version();
        $allowMajor = self::allow_major($params);
        $wanted = self::wanted($params);
        $refuse = static function ($error, array $extra = array()) use ($from) {
            return array_merge(array('ok' => false, 'status' => 409, 'error' => $error, 'version' => $from,
                'previous_version' => $from, 'rolled_back' => false, 'backup_id' => null, 'wp_version' => $from), $extra);
        };
        if ($wanted !== '' && $wanted === $from) {
            return $refuse('already_at_version');
        }
        $offer = self::pick_offer(self::offers(), $from, $wanted, true);
        if ($offer === null) {
            return $refuse($wanted !== '' ? 'version_not_offered' : 'no_update_available');
        }
        if ($wanted === '') {
            $offer = self::pick_offer(self::offers(), $from, '', $allowMajor);
            if ($offer === null) {
                return $refuse('no_update_available');
            }
        }
        if (!$allowMajor && self::branch((string) $offer->current) !== self::branch($from)) {
            return $refuse('major_not_allowed', array('target' => (string) $offer->current));
        }
        if (!Berlioz_Upgrader::filesystem_ready(ABSPATH)) {
            return $refuse('filesystem_unavailable');
        }
        if (get_option('core_updater.lock')) {
            return $refuse('locked');
        }

        // 1. Sauvegardes.
        $backupDir = Berlioz_Util::data_dir('core-backups') . '/' . preg_replace('/[^0-9.]/', '', $from) . '_' . time();
        $filesOk = self::backup_files($backupDir . '/files');
        if (!$filesOk) {
            Berlioz_Util::rrmdir($backupDir);

            return array_merge($refuse('backup_failed'), array('status' => 500));
        }
        try {
            $dbBackup = self::backup_db($backupDir . '/db');
        } catch (Throwable $e) {
            Berlioz_Util::rrmdir($backupDir);

            return array_merge($refuse('backup_failed'), array('status' => 500, 'message' => $e->getMessage()));
        }

        // 2. Mise à jour.
        $skin = new Automatic_Upgrader_Skin();
        $forceDirect = static function () {
            return 'direct';
        };
        add_filter('filesystem_method', $forceDirect, 999);
        try {
            $upgrader = new Core_Upgrader($skin);
            $result = $upgrader->upgrade($offer, array('attempt_rollback' => false));
        } catch (Throwable $e) {
            $result = new WP_Error('exception', $e->getMessage());
        }
        remove_filter('filesystem_method', $forceDirect, 999);
        $messages = array_values(array_filter(array_map('strval', (array) $skin->get_upgrade_messages())));
        Berlioz_Util::opcache_reset();

        $failure = null;
        if (!is_string($result)) {
            $failure = is_wp_error($result) ? $result->get_error_code() . ': ' . $result->get_error_message() : 'upgrade_failed';
        }

        // 3. Base (requête séparée, comme WordPress) puis santé.
        $health = null;
        if ($failure === null) {
            wp_remote_post(admin_url('upgrade.php?step=upgrade_db'), array('timeout' => 60, 'sslverify' => false));
            Berlioz_Cache::clear_all();
            $health = Berlioz_Health_Check::run();
            if (empty($health['ok'])) {
                $failure = 'health_check_failed';
            }
        }

        if ($failure !== null) {
            $rollback = self::restore($backupDir, $dbBackup);

            return array(
                'ok' => false,
                'status' => 500,
                'error' => 'core_upgrade_failed',
                'detail' => $failure,
                'messages' => $messages,
                'health' => $health,
                'rolled_back' => $rollback['ok'],
                'rollback' => $rollback,
                'from_version' => $from,
                'previous_version' => $from,
                'version' => self::disk_version(),
                'backup_id' => basename($backupDir),
            );
        }

        self::purge_backups();

        return array(
            'ok' => true,
            'status' => 200,
            'from_version' => $from,
            'to_version' => $result,
            'previous_version' => $from,
            'version' => $result,
            'rolled_back' => false,
            'error' => null,
            'db_backup' => $dbBackup['mode'],
            'backup' => basename($backupDir),
            'backup_id' => basename($backupDir),
            'messages' => $messages,
            'health' => $health,
        );
    }

    /** Copie des fichiers du cœur. */
    private static function backup_files($dest)
    {
        $root = Berlioz_Util::root();
        if (!@mkdir($dest, 0755, true) && !is_dir($dest)) {
            return false;
        }
        $ok = Berlioz_Util::copy_dir($root . '/wp-admin', $dest . '/wp-admin')
            && Berlioz_Util::copy_dir($root . '/' . WPINC, $dest . '/' . WPINC);
        foreach ((array) @scandir($root) as $item) {
            if (in_array($item, array('wp-config.php', '.htaccess', '.maintenance'), true)) {
                continue;
            }
            if (is_file($root . '/' . $item) && preg_match('/\.(php|html|txt)$/', $item)) {
                $ok = @copy($root . '/' . $item, $dest . '/' . $item) && $ok;
            }
        }

        return $ok;
    }

    /**
     * Dump des tables du cœur (tous sites) ; au-delà de DB_BACKUP_MAX_BYTES,
     * seulement les options et tables réseau.
     *
     * @return array{mode: string, tables: string[], dir: string}
     */
    private static function backup_db($dir)
    {
        @mkdir($dir, 0755, true);
        $db = Berlioz_Db::instance();
        $prefix = $db->prefix();
        $wanted = array();
        foreach (Berlioz_Inventory::site_ids() as $blogId) {
            $blogPrefix = is_multisite() ? $GLOBALS['wpdb']->get_blog_prefix($blogId) : $prefix;
            foreach (self::CORE_TABLES as $t) {
                if ($t === 'users' || $t === 'usermeta') {
                    $wanted[$prefix . $t] = $t;
                } else {
                    $wanted[$blogPrefix . $t] = $t;
                }
            }
        }
        if (is_multisite()) {
            foreach (self::NETWORK_TABLES as $t) {
                $wanted[$prefix . $t] = $t;
            }
        }
        $sizes = array();
        foreach ((array) $db->executeS('SELECT TABLE_NAME AS t, DATA_LENGTH AS s FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()') as $row) {
            $sizes[(string) $row['t']] = (int) $row['s'];
        }
        $total = 0;
        foreach ($wanted as $table => $suffix) {
            $total += isset($sizes[$table]) ? $sizes[$table] : 0;
        }
        $mode = 'full';
        if ($total > self::DB_BACKUP_MAX_BYTES) {
            $mode = 'partial';
            $wanted = array_filter($wanted, static function ($suffix) {
                return in_array($suffix, Berlioz_Core_Upgrade::ESSENTIAL_TABLES, true);
            });
        }
        $tables = array();
        $n = 0;
        foreach (array_keys($wanted) as $table) {
            if (!isset($sizes[$table])) {
                continue;
            }
            if (Berlioz_Changeset_Applier::dump_table_to_file($table, $dir . '/' . sprintf('%03d', $n++) . '_' . $table . '.sql')) {
                $tables[] = $table;
            }
        }

        return array('mode' => $mode, 'tables' => $tables, 'dir' => $dir);
    }

    /** Remet fichiers et tables. */
    private static function restore($backupDir, array $dbBackup)
    {
        $errors = array();
        $root = Berlioz_Util::root();
        $files = $backupDir . '/files';
        foreach (array('wp-admin', WPINC) as $sub) {
            // Copie par-dessus puis suppression des fichiers ajoutés par la nouvelle version.
            if (!Berlioz_Util::copy_dir($files . '/' . $sub, $root . '/' . $sub)) {
                $errors[] = 'copy ' . $sub;
            }
            self::remove_extra($files . '/' . $sub, $root . '/' . $sub);
        }
        foreach ((array) @scandir($files) as $item) {
            if (is_file($files . '/' . $item) && !@copy($files . '/' . $item, $root . '/' . $item)) {
                $errors[] = 'copy ' . $item;
            }
        }
        @unlink($root . '/.maintenance');
        delete_option('core_updater.lock');
        Berlioz_Util::opcache_reset();
        $dumps = (array) @glob($dbBackup['dir'] . '/*.sql');
        sort($dumps);
        foreach ($dumps as $dump) {
            try {
                Berlioz_Changeset_Applier::replay_dump($dump);
            } catch (Throwable $e) {
                $errors[] = basename($dump) . ': ' . $e->getMessage();
            }
        }
        wp_cache_flush();
        Berlioz_Cache::clear_all();

        return array('ok' => $errors === array(), 'errors' => $errors, 'db_tables' => count($dumps));
    }

    /** Supprime de $live ce qui n'existe pas dans $reference (fichiers ajoutés). */
    private static function remove_extra($reference, $live)
    {
        foreach ((array) @scandir($live) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $l = $live . '/' . $item;
            $r = $reference . '/' . $item;
            if (is_link($l)) {
                continue;
            }
            if (!file_exists($r)) {
                is_dir($l) ? Berlioz_Util::rrmdir($l) : @unlink($l);
            } elseif (is_dir($l)) {
                self::remove_extra($r, $l);
            }
        }
    }

    private static function purge_backups()
    {
        $dirs = array();
        foreach ((array) @glob(Berlioz_Util::data_dir('core-backups') . '/*', GLOB_ONLYDIR) as $d) {
            $dirs[$d] = (int) @filemtime($d);
        }
        arsort($dirs);
        foreach (array_slice(array_keys($dirs), 1) as $d) {
            Berlioz_Util::rrmdir($d);
        }
    }
}
