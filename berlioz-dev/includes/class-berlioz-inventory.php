<?php
/**
 * Berlioz Dev — inventaire du site WordPress.
 *
 * Clés neutres communes aux deux connecteurs (lues en priorité par la
 * plateforme) + clés propres à WordPress. Voir README.md, « Inventaire ».
 * Chaque bloc est indépendant et jamais fatal.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Inventory
{
    /** Nombre max de sites parcourus en multisite. */
    const MAX_SITES = 200;

    public static function collect()
    {
        self::load_admin_includes();
        $wpVersion = self::wp_version();
        $diskFree = @disk_free_space(ABSPATH);
        $diskTotal = @disk_total_space(ABSPATH);
        $activity = self::activity();

        return array(
            'connector' => array(
                'name' => 'berlioz-dev',
                'version' => BERLIOZ_DEV_VERSION,
                'platform' => 'wordpress',
            ),
            'platform' => 'wordpress',
            'cms_version' => $wpVersion,
            'wordpress_version' => $wpVersion,
            'php_version' => PHP_VERSION,
            'php_extensions' => get_loaded_extensions(),
            'mysql_version' => self::mysql_version(),
            'db_prefix' => Berlioz_Db::instance()->prefix(),
            'modules' => self::safe(array(__CLASS__, 'plugins'), array()),
            'theme' => self::safe(array(__CLASS__, 'theme'), null),
            'themes' => self::safe(array(__CLASS__, 'themes'), array()),
            'multishop' => is_multisite(),
            'shops' => self::shops(),
            'shop_url' => self::main_url(),
            'activity' => $activity,
            // Même contenu sous le nom utilisé par le module PrestaShop.
            'activity_24h' => $activity,
            'woocommerce' => self::woocommerce(),
            'core_auto_updates' => self::core_auto_updates(),
            'update_core' => self::update_core(),
            'drop_ins' => self::safe(array(__CLASS__, 'drop_ins'), array()),
            'permalinks' => (string) get_option('permalink_structure', ''),
            'composer_lock' => self::composer_lock(),
            'disk_free_bytes' => ($diskFree !== false) ? (int) $diskFree : null,
            'disk_total_bytes' => ($diskTotal !== false) ? (int) $diskTotal : null,
            'db_size_bytes' => self::db_size_bytes(),
            'server' => self::server_facts(),
            'security' => self::safe(array('Berlioz_Security', 'collect'), null),
            'timestamp' => date('c'),
        );
    }

    /** Appelle un collecteur sans jamais propager d'erreur. */
    private static function safe($callable, $default)
    {
        try {
            return call_user_func($callable);
        } catch (Throwable $e) {
            return $default;
        }
    }

    public static function load_admin_includes()
    {
        if (!function_exists('get_plugins') && is_file(ABSPATH . 'wp-admin/includes/plugin.php')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
    }

    public static function wp_version()
    {
        if (function_exists('get_bloginfo')) {
            $v = (string) get_bloginfo('version');
            if ($v !== '') {
                return $v;
            }
        }

        return isset($GLOBALS['wp_version']) ? (string) $GLOBALS['wp_version'] : null;
    }

    public static function mysql_version()
    {
        try {
            $v = Berlioz_Db::instance()->getValue('SELECT VERSION()');

            return ($v !== null && $v !== '') ? (string) $v : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Slug d'une extension : dossier, ou nom de fichier sans « .php » pour une
     * extension à fichier unique.
     */
    public static function plugin_slug($pluginFile)
    {
        $dir = dirname((string) $pluginFile);
        if ($dir !== '.' && $dir !== '') {
            return $dir;
        }

        return preg_replace('/\.php$/', '', basename((string) $pluginFile));
    }

    /**
     * Extensions : [{name:<slug>, title, version, active, network_active, mu,
     * auto_update, update_available}], extensions « must-use » comprises.
     */
    public static function plugins()
    {
        self::load_admin_includes();
        if (!function_exists('get_plugins')) {
            return array();
        }
        $all = get_plugins();
        $activeAnywhere = self::active_plugin_files();
        $network = is_multisite() ? array_keys((array) get_site_option('active_sitewide_plugins', array())) : array();
        $autoUpdates = (array) get_site_option('auto_update_plugins', array());
        $updates = get_site_transient('update_plugins');
        $responses = (is_object($updates) && isset($updates->response) && is_array($updates->response)) ? $updates->response : array();

        $out = array();
        foreach ($all as $file => $data) {
            $isNetwork = in_array($file, $network, true);
            $newVersion = null;
            if (isset($responses[$file])) {
                $r = $responses[$file];
                $newVersion = is_object($r) && isset($r->new_version) ? (string) $r->new_version
                    : (is_array($r) && isset($r['new_version']) ? (string) $r['new_version'] : null);
            }
            $out[] = array(
                'name' => self::plugin_slug($file),
                'file' => $file,
                'title' => isset($data['Name']) ? wp_strip_all_tags((string) $data['Name']) : '',
                'version' => isset($data['Version']) ? (string) $data['Version'] : '',
                'active' => $isNetwork || isset($activeAnywhere[$file]),
                'network_active' => $isNetwork,
                'mu' => false,
                'auto_update' => in_array($file, $autoUpdates, true),
                'update_available' => $newVersion,
            );
        }
        if (function_exists('get_mu_plugins')) {
            foreach (get_mu_plugins() as $file => $data) {
                $out[] = array(
                    'name' => self::plugin_slug($file),
                    'file' => $file,
                    'title' => isset($data['Name']) && $data['Name'] !== '' ? wp_strip_all_tags((string) $data['Name']) : $file,
                    'version' => isset($data['Version']) ? (string) $data['Version'] : '',
                    'active' => true,
                    'network_active' => is_multisite(),
                    'mu' => true,
                    'auto_update' => false,
                    'update_available' => null,
                );
            }
        }

        return $out;
    }

    /**
     * Fichiers d'extensions actives sur au moins un site (clé => true).
     */
    public static function active_plugin_files()
    {
        $active = array();
        foreach ((array) get_option('active_plugins', array()) as $file) {
            $active[(string) $file] = true;
        }
        if (!is_multisite()) {
            return $active;
        }
        foreach (self::site_ids() as $blogId) {
            foreach ((array) get_blog_option($blogId, 'active_plugins', array()) as $file) {
                $active[(string) $file] = true;
            }
        }

        return $active;
    }

    /** Identifiants des sites (multisite), bornés. */
    public static function site_ids()
    {
        if (!is_multisite() || !function_exists('get_sites')) {
            return array(function_exists('get_current_blog_id') ? get_current_blog_id() : 1);
        }

        return array_map('intval', get_sites(array('fields' => 'ids', 'number' => self::MAX_SITES)));
    }

    /** Thème actif du site principal : {name:<slug>, title, version, parent}. */
    public static function theme()
    {
        $theme = self::on_main_site(function () {
            return wp_get_theme();
        });
        if (!$theme || !$theme->exists()) {
            return null;
        }
        $parent = $theme->parent();

        return array(
            'name' => (string) $theme->get_stylesheet(),
            'title' => (string) $theme->get('Name'),
            'version' => (string) $theme->get('Version'),
            'parent' => $parent ? (string) $parent->get_stylesheet() : null,
        );
    }

    /** Thèmes installés : [{name, title, version, active, update_available}]. */
    public static function themes()
    {
        $activeSlugs = array();
        foreach (self::site_ids() as $blogId) {
            $stylesheet = is_multisite() ? get_blog_option($blogId, 'stylesheet') : get_option('stylesheet');
            $template = is_multisite() ? get_blog_option($blogId, 'template') : get_option('template');
            $activeSlugs[(string) $stylesheet] = true;
            $activeSlugs[(string) $template] = true; // thème parent : en service
        }
        $updates = get_site_transient('update_themes');
        $responses = (is_object($updates) && isset($updates->response) && is_array($updates->response)) ? $updates->response : array();
        $autoUpdates = (array) get_site_option('auto_update_themes', array());
        $out = array();
        foreach (wp_get_themes() as $slug => $theme) {
            $out[] = array(
                'name' => (string) $slug,
                'title' => (string) $theme->get('Name'),
                'version' => (string) $theme->get('Version'),
                'active' => isset($activeSlugs[$slug]),
                'parent' => $theme->parent() ? (string) $theme->parent()->get_stylesheet() : null,
                'auto_update' => in_array($slug, $autoUpdates, true),
                'update_available' => isset($responses[$slug]['new_version']) ? (string) $responses[$slug]['new_version'] : null,
            );
        }

        return $out;
    }

    /** Exécute $fn sur le site principal (multisite). */
    public static function on_main_site($fn)
    {
        if (!is_multisite() || is_main_site()) {
            return $fn();
        }
        switch_to_blog(get_main_site_id());
        try {
            return $fn();
        } finally {
            restore_current_blog();
        }
    }

    /** Sites : [{id_shop:<blog_id>, name, url, active}]. */
    public static function shops()
    {
        try {
            if (!is_multisite()) {
                return array(array(
                    'id_shop' => 1,
                    'name' => (string) get_bloginfo('name'),
                    'url' => home_url('/'),
                    'active' => true,
                ));
            }
            $out = array();
            foreach (get_sites(array('number' => self::MAX_SITES)) as $site) {
                $blogId = (int) $site->blog_id;
                $details = get_blog_details($blogId);
                $out[] = array(
                    'id_shop' => $blogId,
                    'name' => $details ? (string) $details->blogname : '',
                    'url' => get_home_url($blogId, '/'),
                    'active' => !((int) $site->deleted || (int) $site->archived || (int) $site->spam),
                );
            }

            return $out;
        } catch (Throwable $e) {
            return array();
        }
    }

    /** URL du site principal. */
    public static function main_url()
    {
        return is_multisite() ? get_home_url(get_main_site_id(), '/') : home_url('/');
    }

    /** Fichiers « drop-in » présents (advanced-cache.php, object-cache.php, db.php…). */
    public static function drop_ins()
    {
        self::load_admin_includes();

        return function_exists('get_dropins') ? array_keys(get_dropins()) : array();
    }

    /** WooCommerce : {version, active} ou null s'il n'est pas installé. */
    public static function woocommerce()
    {
        try {
            self::load_admin_includes();
            $file = null;
            foreach (get_plugins() as $pluginFile => $data) {
                if (self::plugin_slug($pluginFile) === 'woocommerce') {
                    $file = $pluginFile;
                    $version = isset($data['Version']) ? (string) $data['Version'] : null;
                    break;
                }
            }
            if ($file === null) {
                return null;
            }
            $active = isset(self::active_plugin_files()[$file])
                || (is_multisite() && array_key_exists($file, (array) get_site_option('active_sitewide_plugins', array())));

            return array(
                'version' => defined('WC_VERSION') ? (string) WC_VERSION : $version,
                'active' => $active,
            );
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Activité des dernières 24 h (site principal) : commandes WooCommerce
     * (null sans WooCommerce actif), comptes créés, commentaires reçus.
     *
     * @return array{orders:?int,customers:?int,messages:?int}
     */
    public static function activity()
    {
        $db = Berlioz_Db::instance();
        $prefix = is_multisite() ? $GLOBALS['wpdb']->get_blog_prefix(get_main_site_id()) : $db->prefix();
        $count = static function ($sql) use ($db) {
            try {
                $v = $db->getValue($sql);

                return ($v !== null) ? (int) $v : null;
            } catch (Throwable $e) {
                return null;
            }
        };
        $since = gmdate('Y-m-d H:i:s', time() - 86400);
        $wc = self::woocommerce();
        $orders = null;
        if ($wc !== null && $wc['active']) {
            $hpos = get_option('woocommerce_custom_orders_table_enabled') === 'yes';
            $orders = $hpos
                ? $count("SELECT COUNT(*) FROM `{$prefix}wc_orders` WHERE `type` = 'shop_order' AND `date_created_gmt` >= '{$since}'")
                : $count("SELECT COUNT(*) FROM `{$prefix}posts` WHERE `post_type` = 'shop_order' AND `post_date_gmt` >= '{$since}'");
        }

        return array(
            'orders' => $orders,
            'customers' => $count("SELECT COUNT(*) FROM `" . $db->prefix() . "users` WHERE `user_registered` >= '{$since}'"),
            'messages' => $count("SELECT COUNT(*) FROM `{$prefix}comments` WHERE `comment_date_gmt` >= '{$since}' AND `comment_type` IN ('', 'comment')"),
        );
    }

    /** Mises à jour automatiques du cœur : « minor », « major » ou « disabled ». */
    public static function core_auto_updates()
    {
        if ((defined('AUTOMATIC_UPDATER_DISABLED') && AUTOMATIC_UPDATER_DISABLED)
            || (defined('WP_AUTO_UPDATE_CORE') && WP_AUTO_UPDATE_CORE === false)) {
            return 'disabled';
        }
        if (defined('WP_AUTO_UPDATE_CORE')) {
            if (WP_AUTO_UPDATE_CORE === 'minor') {
                return 'minor';
            }
            if (WP_AUTO_UPDATE_CORE === true || in_array(WP_AUTO_UPDATE_CORE, array('beta', 'rc', 'development', 'branch-development'), true)) {
                return 'major';
            }
        }
        if (function_exists('apply_filters') && apply_filters('automatic_updater_disabled', false)) {
            return 'disabled';
        }

        return (get_site_option('auto_update_core_major') === 'enabled') ? 'major' : 'minor';
    }

    /** Dernière version du cœur proposée par WordPress, ou null. */
    public static function update_core()
    {
        $updates = get_site_transient('update_core');
        if (!is_object($updates) || empty($updates->updates) || !is_array($updates->updates)) {
            return null;
        }
        foreach ($updates->updates as $offer) {
            if (isset($offer->response) && $offer->response === 'upgrade' && !empty($offer->current)) {
                return (string) $offer->current;
            }
        }

        return null;
    }

    /**
     * composer.lock (gzip + base64) pour le scan des librairies tierces, à la
     * racine de WordPress, ou un ou deux niveaux au-dessus pour les
     * installations Composer (Bedrock : web/wp/) quand il décrit bien une
     * installation WordPress. null si absent ou trop gros.
     */
    public static function composer_lock()
    {
        $maxEncoded = 1500000;
        try {
            if (!function_exists('gzencode')) {
                return null;
            }
            $root = rtrim(ABSPATH, '/');
            $candidates = array($root, dirname($root), dirname(dirname($root)));
            foreach ($candidates as $i => $dir) {
                $path = $dir . '/composer.lock';
                if (!@is_readable($path)) {
                    continue;
                }
                $raw = @file_get_contents($path);
                if ($raw === false || $raw === '') {
                    continue;
                }
                if ($i > 0 && stripos($raw, 'wordpress') === false) {
                    continue; // projet voisin sans rapport
                }
                $gz = @gzencode($raw, 6);
                if ($gz === false) {
                    return null;
                }
                $encoded = base64_encode($gz);

                return (strlen($encoded) > $maxEncoded) ? null : $encoded;
            }
        } catch (Throwable $e) {
            return null;
        }

        return null;
    }

    public static function db_size_bytes()
    {
        try {
            $v = Berlioz_Db::instance()->getValue(
                'SELECT SUM(data_length + index_length) FROM information_schema.tables WHERE table_schema = DATABASE()'
            );

            return ($v !== null && $v !== false) ? (int) $v : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Faits sur l'hébergement (mutualisé vs VPS/dédié), mêmes clés que le
     * module PrestaShop.
     */
    public static function server_facts()
    {
        $facts = array(
            'hostname' => null,
            'os' => null,
            'server_software' => null,
            'sapi' => null,
            'server_addr' => null,
            'open_basedir' => false,
            'disable_functions' => false,
        );
        try {
            if (function_exists('gethostname')) {
                $facts['hostname'] = Berlioz_Util::str_or_null(@gethostname());
            }
            if (function_exists('php_uname')) {
                $facts['os'] = Berlioz_Util::str_or_null(@php_uname('s') . ' ' . @php_uname('r'));
            }
            if (isset($_SERVER['SERVER_SOFTWARE'])) {
                $facts['server_software'] = Berlioz_Util::str_or_null((string) $_SERVER['SERVER_SOFTWARE']);
            }
            $facts['sapi'] = Berlioz_Util::str_or_null(PHP_SAPI);
            if (isset($_SERVER['SERVER_ADDR'])) {
                $facts['server_addr'] = Berlioz_Util::str_or_null((string) $_SERVER['SERVER_ADDR']);
            }
            if (function_exists('ini_get')) {
                $facts['open_basedir'] = (bool) @ini_get('open_basedir');
                $facts['disable_functions'] = trim((string) @ini_get('disable_functions')) !== '';
            }
        } catch (Throwable $e) {
            // Valeurs par défaut.
        }

        return $facts;
    }
}
