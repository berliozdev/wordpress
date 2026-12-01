<?php
/**
 * Berlioz Dev — état de sécurité du site, remonté dans l'inventaire (clé
 * `security`) : comptes d'administration, connexions récentes, réglages de
 * durcissement. La plateforme en tire les constats.
 *
 * Rien de secret ne sort : ni empreinte de mot de passe (seulement son
 * algorithme), ni User-Agent brut. Chaque bloc est indépendant et jamais fatal.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Security
{
    /** Fenêtre des connexions remontées (jours). */
    const LOGIN_WINDOW_DAYS = 30;

    /** Nombre max de couples (utilisateur, IP) remontés. */
    const MAX_LOGINS = 100;

    /** Appareils (navigateur · système) retenus par couple. */
    const MAX_DEVICES = 3;

    /** Méta utilisateur notées par le connecteur. */
    const META_LAST_LOGIN = 'berlioz_dev_last_login';
    const META_PASSWORD_CHANGED = 'berlioz_dev_password_changed';

    /** Rôles qui administrent le site. */
    const ADMIN_ROLES = array('administrator', 'shop_manager');

    /** Nombre max de sites parcourus pour les administrateurs (multisite). */
    const MAX_SITES_FOR_ADMINS = 50;

    /** Durée de cache des vérifications par requête en boucle locale (s). */
    const PROBE_TTL = 43200;

    /** Fichiers oubliés à la racine qui exposent la configuration ou des données. */
    const SENSITIVE_FILES = array(
        'phpinfo.php', 'info.php', 'test.php', 'php.php', 'adminer.php',
        '.env', 'config.php.bak', 'settings.inc.php.bak', 'dump.sql',
        'wp-config.php.bak', 'wp-config.php.old', 'wp-config.php.save', 'wp-config.php.orig',
        'wp-config.php~', 'wp-config.old', 'wp-config.bak', 'wp-config.txt', 'wp-config.php.txt',
        '.wp-config.php.swp', 'readme.html', 'error_log', 'debug.log',
    );

    /** Extensions d'archive ou de sauvegarde à la racine. */
    const BACKUP_EXTENSIONS = array('sql', 'sql.gz', 'sql.zip', 'zip', 'tar', 'tar.gz', 'tgz', 'gz', 'bak', '7z', 'rar');

    public static function collect()
    {
        return array(
            'admins' => self::admins(),
            'logins' => self::logins(),
            'hardening' => self::hardening(),
        );
    }

    /* ------------------------------------------------------------------ */
    /* Comptes d'administration                                           */
    /* ------------------------------------------------------------------ */

    /**
     * Administrateurs (tous sites en multisite, bornés), super-admins réseau
     * et gestionnaires de boutique WooCommerce.
     */
    public static function admins()
    {
        if (!function_exists('get_users')) {
            return null;
        }
        $byId = array();
        $siteIds = is_multisite()
            ? array_map('intval', get_sites(array('fields' => 'ids', 'number' => self::MAX_SITES_FOR_ADMINS)))
            : array(get_current_blog_id());
        foreach ($siteIds as $blogId) {
            $users = get_users(array('blog_id' => $blogId, 'role__in' => self::ADMIN_ROLES, 'number' => 200));
            foreach ($users as $user) {
                $role = in_array('administrator', (array) $user->roles, true) ? 'administrator' : 'shop_manager';
                if (!isset($byId[$user->ID]) || $role === 'administrator') {
                    $byId[$user->ID] = array('user' => $user, 'role' => $role);
                }
            }
        }
        if (is_multisite()) {
            foreach ((array) get_super_admins() as $login) {
                $user = get_user_by('login', $login);
                if ($user) {
                    $byId[$user->ID] = array('user' => $user, 'role' => 'super_admin');
                }
            }
        }
        ksort($byId);
        $out = array();
        foreach ($byId as $id => $entry) {
            $user = $entry['user'];
            $lastLogin = (int) get_user_meta($id, self::META_LAST_LOGIN, true);
            $pwChanged = (int) get_user_meta($id, self::META_PASSWORD_CHANGED, true);
            $out[] = array(
                'id' => (int) $id,
                'email' => (string) $user->user_email,
                'firstname' => (string) get_user_meta($id, 'first_name', true),
                'lastname' => (string) get_user_meta($id, 'last_name', true),
                'login' => (string) $user->user_login,
                'profile' => $entry['role'],
                'super_admin' => $entry['role'] !== 'shop_manager',
                'active' => true,
                'registered' => Berlioz_Util::iso_date($user->user_registered, true),
                'last_connection' => $lastLogin > 0 ? date('c', $lastLogin) : null,
                'password_changed' => $pwChanged > 0 ? date('c', $pwChanged) : null,
                'hash' => self::hash_algo((string) $user->user_pass),
            );
        }

        return $out;
    }

    /**
     * Algorithme d'une empreinte de mot de passe WordPress : bcrypt
     * (« $wp$2y$ » depuis 6.8, ou « $2y$ »), phpass (« $P$ »/« $H$ »), md5
     * hérité (32 hex), argon2, autre, ou null.
     */
    public static function hash_algo($hash)
    {
        $hash = (string) $hash;
        if ($hash === '') {
            return null;
        }
        if (strpos($hash, '$wp$') === 0) {
            $hash = substr($hash, 3);
        }
        if (strpos($hash, '$2y$') === 0 || strpos($hash, '$2a$') === 0 || strpos($hash, '$2b$') === 0) {
            return 'bcrypt';
        }
        if (strpos($hash, '$argon2') === 0) {
            return 'argon2';
        }
        if (strpos($hash, '$P$') === 0 || strpos($hash, '$H$') === 0) {
            return 'phpass';
        }
        if (preg_match('/^[a-f0-9]{32}$/i', $hash)) {
            return 'md5';
        }

        return 'other';
    }

    /* ------------------------------------------------------------------ */
    /* Connexions                                                         */
    /* ------------------------------------------------------------------ */

    /** Hook wp_login : note la connexion (date + IP + appareil). */
    public static function on_login($userLogin, $user = null)
    {
        if (!is_object($user) || empty($user->ID)) {
            $user = get_user_by('login', $userLogin);
        }
        if (!$user) {
            return;
        }
        update_user_meta($user->ID, self::META_LAST_LOGIN, time());
        self::record_visit((int) $user->ID, true);
    }

    /**
     * Visite de l'administration par un administrateur (admin_init) : au plus
     * une écriture par jour et par couple (utilisateur, IP). Couvre les
     * sessions « Se souvenir de moi » qui ne repassent pas par wp_login.
     */
    public static function on_admin_visit()
    {
        if (!function_exists('wp_get_current_user') || (function_exists('wp_doing_ajax') && wp_doing_ajax())) {
            return;
        }
        $user = wp_get_current_user();
        if (!$user || !$user->ID) {
            return;
        }
        if (!user_can($user, 'manage_options') && !user_can($user, 'manage_woocommerce') && !is_super_admin($user->ID)) {
            return;
        }
        self::record_visit((int) $user->ID, false);
    }

    /** Hooks after_password_reset / profile_update / wp_set_password. */
    public static function on_password_changed($userId)
    {
        $userId = is_object($userId) ? (int) $userId->ID : (int) $userId;
        if ($userId > 0) {
            update_user_meta($userId, self::META_PASSWORD_CHANGED, time());
        }
    }

    /** profile_update : ne note que si l'empreinte a changé. */
    public static function on_profile_update($userId, $oldUserData = null)
    {
        if (!is_object($oldUserData) || !isset($oldUserData->user_pass)) {
            return;
        }
        $user = get_userdata($userId);
        if ($user && $user->user_pass !== $oldUserData->user_pass) {
            self::on_password_changed($userId);
        }
    }

    /** Adresse IP du visiteur (REMOTE_ADDR ; X-Forwarded-For seulement derrière un proxy local). */
    public static function client_ip()
    {
        $remote = isset($_SERVER['REMOTE_ADDR']) ? trim((string) $_SERVER['REMOTE_ADDR']) : '';
        $isPublic = filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        if (!$isPublic && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            foreach (explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']) as $candidate) {
                $candidate = trim($candidate);
                if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                    return $candidate;
                }
            }
        }

        return $remote;
    }

    /** Note (utilisateur, IP, appareil) au format compact du module PrestaShop. */
    public static function record_visit($userId, $isLogin)
    {
        $ip = self::client_ip();
        if ($userId <= 0 || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return;
        }
        $device = self::device_label(isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '');
        $visits = self::stored_visits();
        $updated = self::add_visit($visits, $userId, $ip, $device, time(), $isLogin);
        if ($updated !== null) {
            Berlioz_Settings::set(Berlioz_Settings::OPT_ADMIN_IPS, wp_json_encode($updated));
        }
    }

    /**
     * Ajoute une visite (méthode pure). null si rien à écrire (déjà noté
     * aujourd'hui, même appareil, et pas une connexion).
     *
     * Format : clé « id|ip » => {e, ip, n (jours vus / connexions), day, t, d}.
     */
    public static function add_visit(array $visits, $userId, $ip, $device, $now, $isLogin = false)
    {
        $key = $userId . '|' . $ip;
        $today = date('Y-m-d', $now);
        $devices = (isset($visits[$key]['d']) && is_array($visits[$key]['d'])) ? $visits[$key]['d'] : array();
        $newDevice = $device !== null && !in_array($device, $devices, true);
        $sameDay = isset($visits[$key]) && $visits[$key]['day'] === $today;
        if ($sameDay && !$newDevice && !$isLogin) {
            return null;
        }
        if ($newDevice) {
            $devices = array_slice(array_merge(array($device), $devices), 0, self::MAX_DEVICES);
        }
        $increment = ($isLogin || !$sameDay) ? 1 : 0;
        $visits[$key] = array(
            'e' => (int) $userId,
            'ip' => substr($ip, 0, 64),
            'n' => isset($visits[$key]) ? (int) $visits[$key]['n'] + $increment : 1,
            'day' => $today,
            't' => (int) $now,
            'd' => $devices,
        );

        return self::prune_visits($visits, $now);
    }

    /** Visites récentes seulement, MAX_LOGINS au plus (les plus récentes). */
    public static function prune_visits(array $visits, $now)
    {
        $limit = $now - self::LOGIN_WINDOW_DAYS * 86400;
        $visits = array_filter($visits, static function ($v) use ($limit) {
            return isset($v['t']) && (int) $v['t'] >= $limit;
        });
        uasort($visits, static function ($a, $b) {
            return (int) $b['t'] - (int) $a['t'];
        });

        return array_slice($visits, 0, self::MAX_LOGINS, true);
    }

    private static function stored_visits()
    {
        $raw = (string) Berlioz_Settings::get(Berlioz_Settings::OPT_ADMIN_IPS, '');
        $visits = ($raw !== '') ? json_decode($raw, true) : array();

        return is_array($visits) ? $visits : array();
    }

    /** Connexions au format du module : {employee_id, ip, count, last, devices}. */
    public static function logins()
    {
        return self::format_visits(self::prune_visits(self::stored_visits(), time()));
    }

    public static function format_visits(array $visits)
    {
        $out = array();
        foreach ($visits as $v) {
            $out[] = array(
                'employee_id' => (int) $v['e'],
                'ip' => (string) $v['ip'],
                'count' => (int) $v['n'],
                'last' => date('c', (int) $v['t']),
                'devices' => (isset($v['d']) && is_array($v['d'])) ? array_values($v['d']) : array(),
            );
        }

        return $out;
    }

    /**
     * « Navigateur · système » d'un User-Agent, null s'il est vide.
     * Volontairement grossier (repérer un appareil nouveau, pas l'identifier).
     */
    public static function device_label($userAgent)
    {
        $ua = (string) $userAgent;
        if (trim($ua) === '') {
            return null;
        }
        $browsers = array(
            '/Edg(e|A|iOS)?\//' => 'Edge', '/OPR\/|Opera/' => 'Opera', '/SamsungBrowser/' => 'Samsung Internet',
            '/Firefox\/|FxiOS/' => 'Firefox', '/Chrome\/|CriOS/' => 'Chrome', '/Safari\//' => 'Safari',
            '/curl|wget|python|Go-http|okhttp|Java\//i' => 'Script',
        );
        $systems = array(
            '/Windows/' => 'Windows', '/iPhone|iPad|iPod/' => 'iOS', '/Android/' => 'Android',
            '/Mac OS X|Macintosh/' => 'macOS', '/CrOS/' => 'ChromeOS', '/Linux/' => 'Linux',
        );
        $browser = 'Autre navigateur';
        foreach ($browsers as $pattern => $name) {
            if (preg_match($pattern, $ua)) {
                $browser = $name;
                break;
            }
        }
        $system = 'autre système';
        foreach ($systems as $pattern => $name) {
            if (preg_match($pattern, $ua)) {
                $system = $name;
                break;
            }
        }

        return $browser . ' · ' . $system;
    }

    /* ------------------------------------------------------------------ */
    /* Durcissement                                                       */
    /* ------------------------------------------------------------------ */

    public static function hardening()
    {
        $root = rtrim(ABSPATH, '/');
        $wpDebug = defined('WP_DEBUG') && WP_DEBUG;
        $usersCanRegister = (bool) get_option('users_can_register');
        $defaultRole = (string) get_option('default_role', 'subscriber');
        $prefix = Berlioz_Db::instance()->prefix();

        return array(
            'debug_mode' => $wpDebug,
            'debug_display' => $wpDebug && (!defined('WP_DEBUG_DISPLAY') || WP_DEBUG_DISPLAY),
            'debug_log' => $wpDebug && defined('WP_DEBUG_LOG') && WP_DEBUG_LOG,
            'debug_log_public' => self::debug_log_public(),
            'display_errors' => self::display_errors(),
            'ssl_enabled' => strpos(self::main_home(), 'https://') === 0,
            'ssl_everywhere' => function_exists('force_ssl_admin') ? (bool) force_ssl_admin() : (defined('FORCE_SSL_ADMIN') && FORCE_SSL_ADMIN),
            'file_edit' => !(defined('DISALLOW_FILE_EDIT') && DISALLOW_FILE_EDIT) && !(defined('DISALLOW_FILE_MODS') && DISALLOW_FILE_MODS),
            'xmlrpc_enabled' => is_file($root . '/xmlrpc.php') && (bool) apply_filters('xmlrpc_enabled', true),
            'user_enumeration' => self::user_enumeration(),
            'admin_username_admin' => self::has_admin_login(),
            'default_table_prefix' => $prefix === 'wp_',
            'install_dir' => false,
            'sensitive_files' => self::sensitive_files($root),
            'registration_open' => $usersCanRegister,
            'default_role' => $defaultRole,
            'registration_privileged' => $usersCanRegister && !in_array($defaultRole, array('subscriber', 'customer'), true),
        );
    }

    private static function main_home()
    {
        return is_multisite() ? get_home_url(get_main_site_id(), '/') : home_url('/');
    }

    private static function display_errors()
    {
        if (!function_exists('ini_get')) {
            return null;
        }
        $value = strtolower(trim((string) @ini_get('display_errors')));

        return in_array($value, array('1', 'on', 'true', 'stdout'), true);
    }

    private static function has_admin_login()
    {
        $user = get_user_by('login', 'admin');
        if (!$user) {
            return false;
        }

        return in_array('administrator', (array) $user->roles, true) || (is_multisite() && is_super_admin($user->ID));
    }

    /** Chemin du journal de débogage WordPress (null si non configuré). */
    public static function debug_log_path()
    {
        if (defined('WP_DEBUG_LOG') && is_string(WP_DEBUG_LOG) && WP_DEBUG_LOG !== '' && !in_array(strtolower(WP_DEBUG_LOG), array('1', 'true'), true)) {
            return WP_DEBUG_LOG;
        }

        return WP_CONTENT_DIR . '/debug.log';
    }

    /**
     * wp-content/debug.log joignable en HTTP (requête en boucle locale, mise
     * en cache 12 h). null si la vérification est impossible.
     */
    public static function debug_log_public()
    {
        $path = WP_CONTENT_DIR . '/debug.log';
        if (!is_file($path)) {
            return false;
        }

        return self::cached_probe('debuglog', static function () {
            $res = wp_remote_head(content_url('debug.log'), array('timeout' => 4, 'redirection' => 0, 'sslverify' => false));
            if (is_wp_error($res)) {
                return null;
            }

            return (int) wp_remote_retrieve_response_code($res) === 200;
        });
    }

    /**
     * Énumération des comptes possible : « ?author=<id> » redirige vers
     * /author/<identifiant>/, ou l'API REST liste les utilisateurs sans
     * authentification. null si la vérification est impossible.
     */
    public static function user_enumeration()
    {
        return self::cached_probe('userenum', static function () {
            $home = Berlioz_Security::main_home_public();
            $admins = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ID'));
            $id = $admins ? (int) $admins[0] : 1;
            $res = wp_remote_get(add_query_arg('author', $id, $home), array('timeout' => 4, 'redirection' => 0, 'sslverify' => false));
            $checked = false;
            if (!is_wp_error($res)) {
                $checked = true;
                $code = (int) wp_remote_retrieve_response_code($res);
                $location = (string) wp_remote_retrieve_header($res, 'location');
                if (in_array($code, array(301, 302, 307, 308), true) && strpos($location, '/author/') !== false) {
                    return true;
                }
            }
            $res = wp_remote_get(rtrim($home, '/') . '/?rest_route=/wp/v2/users', array('timeout' => 4, 'redirection' => 0, 'sslverify' => false));
            if (!is_wp_error($res)) {
                $checked = true;
                if ((int) wp_remote_retrieve_response_code($res) === 200) {
                    $data = json_decode((string) wp_remote_retrieve_body($res), true);
                    if (is_array($data) && isset($data[0]['slug'])) {
                        return true;
                    }
                }
            }

            return $checked ? false : null;
        });
    }

    /** @internal */
    public static function main_home_public()
    {
        return self::main_home();
    }

    /** Vérification en boucle locale mise en cache (transient réseau). */
    private static function cached_probe($name, $fn)
    {
        $key = 'berlioz_dev_probe_' . $name;
        $cached = get_site_transient($key);
        if (is_array($cached) && array_key_exists('v', $cached)) {
            return $cached['v'];
        }
        try {
            $value = $fn();
        } catch (Throwable $e) {
            $value = null;
        }
        set_site_transient($key, array('v' => $value), $value === null ? 3600 : self::PROBE_TTL);

        return $value;
    }

    /**
     * Fichiers sensibles à la racine (méthode pure sur un dossier).
     *
     * @return array|null
     */
    public static function sensitive_files($root)
    {
        $found = array();
        $entries = @scandir($root);
        if (!is_array($entries)) {
            return null;
        }
        foreach ($entries as $entry) {
            $path = $root . '/' . $entry;
            $lower = strtolower($entry);
            if ($entry === '.git' && @is_dir($path)) {
                $found[] = '.git/';
                continue;
            }
            if (!@is_file($path)) {
                continue;
            }
            if ($lower === 'wp-config-sample.php') {
                // Modèle rempli avec de vrais identifiants : fuite probable.
                $sample = (string) @file_get_contents($path, false, null, 0, 65536);
                if ($sample !== '' && strpos($sample, 'database_name_here') === false) {
                    $found[] = $entry;
                }
                continue;
            }
            if (in_array($lower, self::SENSITIVE_FILES, true)) {
                $found[] = $entry;
                continue;
            }
            foreach (self::BACKUP_EXTENSIONS as $ext) {
                if (substr($lower, -strlen($ext) - 1) === '.' . $ext) {
                    $found[] = $entry;
                    break;
                }
            }
            if (count($found) >= 20) {
                break;
            }
        }

        return $found;
    }
}
