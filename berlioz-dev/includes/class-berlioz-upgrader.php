<?php
/**
 * Berlioz Dev — mise à jour d'une extension ou d'un thème (action
 * upgrade_module), après validation explicite du client côté plateforme.
 *
 * Charge utile : {module: <slug>, kind: "plugin"|"theme", version?,
 * download_url?, sha256?} (les noms du module PrestaShop module_name,
 * zip_url, expected_version sont acceptés).
 *
 *  - avec download_url : le zip est téléchargé, son sha256 vérifié
 *    (obligatoire), sa racine contrôlée (dossier = slug), puis installé par
 *    Plugin_Upgrader / Theme_Upgrader en mode « remplacer » ;
 *  - sans download_url : mise à jour wordpress.org (Plugin_Upgrader::upgrade
 *    / Theme_Upgrader::upgrade) ; `version`, si fourni, doit être celle
 *    proposée par WordPress.
 *
 * Sauvegarde du dossier avant, health check après, retour arrière
 * automatique (dossier restauré, état d'activation rétabli).
 *
 * Mise à jour du connecteur lui-même (slug berlioz-dev) : tout le code est
 * déjà chargé ; pas de health check en requête (vérifié au heartbeat suivant).
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Upgrader
{
    const MAX_ZIP_BYTES = 104857600; // 100 Mo
    const KEEP_BACKUPS = 3;

    /**
     * Réponse toujours complète pour la plateforme : {ok, version,
     * previous_version, rolled_back} présents même sur un refus précoce.
     */
    public static function run(array $payload)
    {
        $result = self::execute($payload);

        return $result + array('version' => null, 'previous_version' => null, 'rolled_back' => false);
    }

    private static function execute(array $payload)
    {
        $slug = (string) (isset($payload['module']) ? $payload['module'] : (isset($payload['module_name']) ? $payload['module_name'] : ''));
        $kind = (string) (isset($payload['kind']) ? $payload['kind'] : 'plugin');
        $version = (string) (isset($payload['version']) ? $payload['version'] : (isset($payload['expected_version']) ? $payload['expected_version'] : ''));
        $url = (string) (isset($payload['download_url']) ? $payload['download_url'] : (isset($payload['zip_url']) ? $payload['zip_url'] : ''));
        $sha256 = strtolower((string) (isset($payload['sha256']) ? $payload['sha256'] : ''));

        if (!preg_match('/^[a-z0-9][a-z0-9._-]{0,99}$/i', $slug) || !in_array($kind, array('plugin', 'theme'), true)) {
            return array('status' => 400, 'ok' => false, 'error' => 'bad_request');
        }
        if ($url !== '' && !preg_match('/^[a-f0-9]{64}$/', $sha256)) {
            return array('status' => 400, 'ok' => false, 'error' => 'sha256_required');
        }

        self::load_wp_admin();
        @set_time_limit(300);

        $target = self::locate($slug, $kind);
        if ($target === null) {
            return array('status' => 404, 'ok' => false, 'error' => 'module_not_installed');
        }
        if (!self::filesystem_ready(dirname($target['dir']))) {
            return array('status' => 409, 'ok' => false, 'error' => 'filesystem_unavailable', 'method' => function_exists('get_filesystem_method') ? get_filesystem_method() : null);
        }

        $previousVersion = $target['version'];
        $wasActive = $target['active'];
        $wasNetwork = $target['network_active'];
        $isSelf = ($kind === 'plugin' && $slug === 'berlioz-dev');

        // 1. Paquet.
        $package = null;
        if ($url !== '') {
            $package = Berlioz_Util::data_dir('upgrade') . '/' . $slug . '-' . time() . '.zip';
            $err = Berlioz_Api_Client::download_to_file($url, $package, self::MAX_ZIP_BYTES, 180);
            if ($err !== null) {
                return array('status' => 502, 'ok' => false, 'error' => 'download_failed', 'detail' => $err);
            }
            if (!hash_equals($sha256, strtolower((string) hash_file('sha256', $package)))) {
                @unlink($package);

                return array('status' => 409, 'ok' => false, 'error' => 'sha256_mismatch');
            }
            $rootError = self::check_zip_root($package, $slug);
            if ($rootError !== null) {
                @unlink($package);

                return array('status' => 409, 'ok' => false, 'error' => 'zip_module_mismatch', 'detail' => $rootError);
            }
        } else {
            $offer = self::wporg_offer($slug, $kind, $target);
            if ($offer === null) {
                return array('status' => 409, 'ok' => false, 'error' => 'no_update_available', 'version' => $previousVersion);
            }
            if ($version !== '' && version_compare($offer, $version, '!=')) {
                return array('status' => 409, 'ok' => false, 'error' => 'version_mismatch', 'available' => $offer);
            }
        }

        // 2. Sauvegarde du dossier.
        $backupDir = Berlioz_Util::data_dir('upgrade-backups') . '/' . $kind . '_' . $slug . '_' . time();
        if (!Berlioz_Util::copy_dir($target['dir'], $backupDir)) {
            Berlioz_Util::rrmdir($backupDir);
            if ($package !== null) {
                @unlink($package);
            }

            return array('status' => 500, 'ok' => false, 'error' => 'backup_failed');
        }

        // 3. Mise à jour.
        $skin = new Automatic_Upgrader_Skin();
        $forceDirect = static function () {
            return 'direct';
        };
        add_filter('filesystem_method', $forceDirect, 999);
        // Chemin des mises à jour automatiques : Plugin_Upgrader ne désactive
        // pas l'extension (mode maintenance le temps de la copie). Réactiver
        // dans la même requête chargerait la nouvelle version par-dessus
        // l'ancienne (« Cannot redeclare »).
        add_filter('wp_doing_cron', '__return_true', 999);
        try {
            if ($kind === 'plugin') {
                $upgrader = new Plugin_Upgrader($skin);
                $result = ($package !== null)
                    ? $upgrader->install($package, array('overwrite_package' => true))
                    : $upgrader->upgrade($target['file']);
            } else {
                $upgrader = new Theme_Upgrader($skin);
                $result = ($package !== null)
                    ? $upgrader->install($package, array('overwrite_package' => true))
                    : $upgrader->upgrade($slug);
            }
        } catch (Throwable $e) {
            $result = new WP_Error('exception', $e->getMessage());
        }
        remove_filter('wp_doing_cron', '__return_true', 999);
        remove_filter('filesystem_method', $forceDirect, 999);
        if ($package !== null) {
            @unlink($package);
        }
        $messages = array_values(array_filter(array_map('strval', (array) $skin->get_upgrade_messages())));

        $failure = null;
        if ($result === false || $result === null || is_wp_error($result)) {
            $failure = is_wp_error($result) ? $result->get_error_code() . ': ' . $result->get_error_message() : 'upgrader_failed';
        }

        // 4. Contrôles : version, activation, santé.
        $health = null;
        $newVersion = null;
        if ($failure === null) {
            if ($kind === 'plugin') {
                wp_clean_plugins_cache(false);
            } else {
                wp_clean_themes_cache(false);
            }
            $after = self::locate($slug, $kind);
            $newVersion = $after !== null ? $after['version'] : null;
            if ($after === null) {
                $failure = 'missing_after_upgrade';
            } elseif ($version !== '' && version_compare((string) $newVersion, $version, '<')) {
                $failure = 'version_after_upgrade: ' . $newVersion;
            }
        }
        if ($kind === 'plugin' && $wasActive) {
            // Filet : état d'activation remis sans charger le code.
            self::reactivate_silently($target['file'], $wasNetwork);
        }
        Berlioz_Cache::clear_all();
        if ($failure === null && !$isSelf) {
            $health = Berlioz_Health_Check::run();
            if (empty($health['ok'])) {
                $failure = 'health_check_failed';
            }
        }
        if ($isSelf) {
            $health = array('ok' => true, 'note' => 'mise à jour du connecteur : santé vérifiée au prochain heartbeat');
        }

        if ($failure !== null) {
            $restored = self::restore($target, $backupDir, $wasActive, $wasNetwork);

            return array(
                'status' => 500,
                'ok' => false,
                'error' => 'upgrade_failed',
                'detail' => $failure,
                'messages' => $messages,
                'health' => $health,
                'rolled_back' => $restored,
                'previous_version' => $previousVersion,
                'version' => $restored ? $previousVersion : $newVersion,
            );
        }

        self::purge_backups();

        return array(
            'status' => 200,
            'ok' => true,
            'module' => $slug,
            'kind' => $kind,
            'previous_version' => $previousVersion,
            'version' => $newVersion,
            'backup' => basename($backupDir),
            'backup_id' => basename($backupDir),
            'rolled_back' => false,
            'messages' => $messages,
            'health' => $health,
        );
    }

    /**
     * Restaure une sauvegarde d'upgrade_module (rollback {backup_id}) :
     * dossier « plugin_<slug>_<ts> » ou « theme_<slug>_<ts> ». La sauvegarde
     * est conservée.
     *
     * @return array|null null si l'identifiant n'est pas une sauvegarde d'extension
     */
    public static function rollback_backup($backupId)
    {
        if (!preg_match('/^(plugin|theme)_([a-z0-9][a-z0-9._-]{0,99})_(\d+)$/i', (string) $backupId, $m)) {
            return null;
        }
        $backupDir = Berlioz_Util::data_dir('upgrade-backups') . '/' . $backupId;
        if (!is_dir($backupDir)) {
            return null;
        }
        self::load_wp_admin();
        $kind = $m[1];
        $slug = $m[2];
        $target = ($kind === 'theme' ? get_theme_root() : WP_PLUGIN_DIR) . '/' . $slug;
        $before = self::locate($slug, $kind);
        Berlioz_Util::rrmdir($target);
        $ok = Berlioz_Util::copy_dir($backupDir, $target);
        Berlioz_Util::opcache_reset();
        if ($kind === 'plugin') {
            wp_clean_plugins_cache(false);
        } else {
            wp_clean_themes_cache(false);
        }
        Berlioz_Cache::clear_all();
        $after = self::locate($slug, $kind);

        return array(
            'status' => $ok ? 200 : 500,
            'ok' => $ok,
            'backup_id' => $backupId,
            'module' => $slug,
            'kind' => $kind,
            'previous_version' => $before !== null ? $before['version'] : null,
            'version' => $after !== null ? $after['version'] : null,
            'rolled_back' => $ok,
        );
    }

    public static function load_wp_admin()
    {
        foreach (array('file.php', 'misc.php', 'plugin.php', 'theme.php', 'update.php', 'class-wp-upgrader.php') as $inc) {
            if (is_file(ABSPATH . 'wp-admin/includes/' . $inc)) {
                require_once ABSPATH . 'wp-admin/includes/' . $inc;
            }
        }
    }

    /** Écritures directes possibles (sinon les Upgraders réclameraient un accès FTP). */
    public static function filesystem_ready($dir)
    {
        if (!is_writable($dir)) {
            return false;
        }
        $forceDirect = static function () {
            return 'direct';
        };
        add_filter('filesystem_method', $forceDirect, 999);
        $ok = WP_Filesystem();
        remove_filter('filesystem_method', $forceDirect, 999);

        return (bool) $ok;
    }

    /**
     * @return array|null {dir, file, version, active, network_active}
     */
    public static function locate($slug, $kind)
    {
        if ($kind === 'theme') {
            $theme = wp_get_theme($slug);
            if (!$theme->exists()) {
                return null;
            }

            return array(
                'dir' => rtrim($theme->get_stylesheet_directory(), '/'),
                'file' => $slug,
                'version' => (string) $theme->get('Version'),
                'active' => in_array($slug, array(get_stylesheet(), get_template()), true),
                'network_active' => false,
            );
        }
        foreach (get_plugins() as $file => $data) {
            if (Berlioz_Inventory::plugin_slug($file) !== $slug) {
                continue;
            }
            if (dirname($file) === '.') {
                return null; // extension à fichier unique : pas de dossier à remplacer
            }

            return array(
                'dir' => WP_PLUGIN_DIR . '/' . dirname($file),
                'file' => $file,
                'version' => isset($data['Version']) ? (string) $data['Version'] : '',
                'active' => is_plugin_active($file),
                'network_active' => is_multisite() && is_plugin_active_for_network($file),
            );
        }

        return null;
    }

    /** Racine du zip = dossier du slug ; message d'erreur ou null. */
    public static function check_zip_root($zipPath, $slug)
    {
        if (!class_exists('ZipArchive')) {
            return null; // l'Upgrader décompressera via PclZip, contrôle impossible ici
        }
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return 'zip illisible';
        }
        $roots = array();
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = (string) $zip->getNameIndex($i);
            if (strpos($name, '__MACOSX/') === 0) {
                continue;
            }
            $roots[strtok($name, '/')] = true;
        }
        $zip->close();
        $roots = array_keys($roots);

        return ($roots === array($slug)) ? null : 'racine du zip : ' . implode(', ', $roots);
    }

    /** Version proposée par wordpress.org, ou null. */
    private static function wporg_offer($slug, $kind, array $target)
    {
        if ($kind === 'plugin') {
            wp_update_plugins();
            $updates = get_site_transient('update_plugins');
            $r = (is_object($updates) && isset($updates->response[$target['file']])) ? $updates->response[$target['file']] : null;

            return ($r !== null && !empty($r->package) && isset($r->new_version)) ? (string) $r->new_version : null;
        }
        wp_update_themes();
        $updates = get_site_transient('update_themes');
        $r = (is_object($updates) && isset($updates->response[$slug])) ? $updates->response[$slug] : null;

        return ($r !== null && !empty($r['package']) && isset($r['new_version'])) ? (string) $r['new_version'] : null;
    }

    /**
     * Remet une extension dans la liste des extensions actives sans l'inclure
     * (pas de hook d'activation : c'est une restauration d'état).
     */
    public static function reactivate_silently($file, $network)
    {
        if ($network && is_multisite()) {
            $active = (array) get_site_option('active_sitewide_plugins', array());
            if (!isset($active[$file])) {
                $active[$file] = time();
                update_site_option('active_sitewide_plugins', $active);
            }

            return;
        }
        $active = (array) get_option('active_plugins', array());
        if (!in_array($file, $active, true)) {
            $active[] = $file;
            sort($active);
            update_option('active_plugins', $active);
        }
    }

    /** Remet le dossier sauvegardé et l'état d'activation. */
    private static function restore(array $target, $backupDir, $wasActive, $wasNetwork)
    {
        Berlioz_Util::rrmdir($target['dir']);
        $ok = @rename($backupDir, $target['dir']);
        if (!$ok) {
            $ok = Berlioz_Util::copy_dir($backupDir, $target['dir']);
        }
        Berlioz_Util::opcache_reset();
        if ($ok && $wasActive && strpos((string) $target['file'], '/') !== false) {
            self::reactivate_silently($target['file'], $wasNetwork);
        }
        Berlioz_Cache::clear_all();

        return $ok;
    }

    private static function purge_backups()
    {
        $dirs = array();
        foreach ((array) @glob(Berlioz_Util::data_dir('upgrade-backups') . '/*', GLOB_ONLYDIR) as $dir) {
            $dirs[$dir] = (int) @filemtime($dir);
        }
        arsort($dirs);
        foreach (array_slice(array_keys($dirs), self::KEEP_BACKUPS) as $dir) {
            Berlioz_Util::rrmdir($dir);
        }
    }
}
