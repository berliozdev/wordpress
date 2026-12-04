<?php
/**
 * Berlioz Dev — point d'entrée des commandes de la plateforme.
 *
 * Route REST POST /berlioz/v1/api, joignable par :
 *   https://site/?rest_route=/berlioz/v1/api   (URL transmise au heartbeat)
 *   https://site/wp-json/berlioz/v1/api
 *
 * Sécurité : chaque requête doit porter
 *   X-Berlioz-Timestamp : secondes Unix (±300 s)
 *   X-Berlioz-Signature : HMAC-SHA256(timestamp . "." . corpsBrut, secret de rappel)
 * permission_callback renvoie true : l'authentification est le HMAC, vérifié
 * sur le corps brut. Tout refus (signature absente ou fausse, horloge
 * décalée, secret pas encore généré, mauvaise méthode) reçoit la réponse 404
 * de WordPress pour une route inconnue, à l'identique (sans en-tête Allow),
 * et la route n'apparaît pas dans l'index de l'API. Si une extension ferme
 * l'API aux visiteurs anonymes, notre route reste ouverte aux requêtes
 * signées, et un refus renvoie l'erreur de cette extension, comme ailleurs.
 *
 * Actions (champ JSON « action ») : ping, inventory, health, file_hashes,
 * rollback, export_step, apply_changeset, block_ips, integrity_scan,
 * upgrade_module, core_upgrade_probe, core_upgrade_run, core_upgrade_status,
 * backoffice_op, sitemap_setup, sitemap_status.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Rest
{
    /** @var bool vrai pendant le traitement d'une commande signée */
    public static $handling = false;

    /** @var WP_Error|null erreur d'authentification écartée pour notre route */
    private static $authError = null;

    public static function init()
    {
        add_action('rest_api_init', array(__CLASS__, 'register'));
        add_filter('rest_index', array(__CLASS__, 'hide_from_index'));
        add_filter('rest_pre_dispatch', array(__CLASS__, 'hide_namespace_index'), 10, 3);
        add_filter('rest_post_dispatch', array(__CLASS__, 'strip_allow_header'), 99, 3);
        add_filter('rest_authentication_errors', array(__CLASS__, 'bypass_auth_errors'), PHP_INT_MAX);
    }

    public static function register()
    {
        register_rest_route(Berlioz_Settings::REST_NAMESPACE, Berlioz_Settings::REST_ROUTE, array(
            'methods' => 'POST',
            'callback' => array(__CLASS__, 'handle_rest'),
            'permission_callback' => '__return_true',
            'show_in_index' => false,
        ));
    }

    /** 404 identique à celui de WordPress pour une route inconnue. */
    public static function not_found()
    {
        return new WP_Error('rest_no_route', __('No route was found matching the URL and request method.'), array('status' => 404));
    }

    private static function is_our_route($route)
    {
        return untrailingslashit((string) $route) === '/' . Berlioz_Settings::REST_NAMESPACE . Berlioz_Settings::REST_ROUTE;
    }

    /** Retire l'espace de noms de l'index /wp-json/. */
    public static function hide_from_index($response)
    {
        if ($response instanceof WP_REST_Response) {
            $data = $response->get_data();
            if (isset($data['namespaces']) && is_array($data['namespaces'])) {
                $data['namespaces'] = array_values(array_diff($data['namespaces'], array(Berlioz_Settings::REST_NAMESPACE)));
            }
            if (isset($data['routes']) && is_array($data['routes'])) {
                foreach (array_keys($data['routes']) as $route) {
                    if (strpos($route, '/' . Berlioz_Settings::REST_NAMESPACE) === 0) {
                        unset($data['routes'][$route]);
                    }
                }
            }
            $response->set_data($data);
        }

        return $response;
    }

    /** /wp-json/berlioz/v1 (index de l'espace de noms) : 404. */
    public static function hide_namespace_index($result, $server, $request)
    {
        if ($result === null && untrailingslashit($request->get_route()) === '/' . Berlioz_Settings::REST_NAMESPACE) {
            return self::not_found();
        }

        return $result;
    }

    /** Pas d'en-tête Allow sur nos refus (il trahirait l'existence de la route). */
    public static function strip_allow_header($response, $server, $request)
    {
        if ($response instanceof WP_REST_Response && self::is_our_route($request->get_route()) && $response->get_status() >= 400) {
            $headers = $response->get_headers();
            unset($headers['Allow']);
            $response->set_headers($headers);
        }

        return $response;
    }

    /**
     * Une extension qui ferme l'API REST aux visiteurs non connectés ne doit
     * pas couper la plateforme : notre route est protégée par le HMAC.
     */
    public static function bypass_auth_errors($result)
    {
        if (!is_wp_error($result)) {
            return $result;
        }
        $route = isset($GLOBALS['wp']->query_vars['rest_route']) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';
        if ($route === '' && isset($_SERVER['REQUEST_URI'])) {
            $path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
            $prefix = '/' . rest_get_url_prefix() . '/';
            $pos = strpos($path, $prefix);
            $route = ($pos !== false) ? '/' . substr($path, $pos + strlen($prefix)) : '';
        }

        if (!self::is_our_route($route)) {
            return $result;
        }
        // Gardée pour les refus : une requête non signée reçoit exactement ce
        // que reçoit toute autre route (l'erreur de l'extension).
        self::$authError = $result;

        return null;
    }

    /** Rappel REST. */
    public static function handle_rest(WP_REST_Request $request)
    {
        $result = self::handle(
            (string) $request->get_body(),
            $request->get_header('x_berlioz_timestamp'),
            $request->get_header('x_berlioz_nonce'),
            $request->get_header('x_berlioz_signature_v2')
        );
        if ($result === null) {
            return (self::$authError !== null) ? self::$authError : self::not_found();
        }
        $response = new WP_REST_Response($result[1], $result[0]);
        $response->header('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * Vérifie et exécute une commande.
     *
     * @return array|null [statut HTTP, données] ou null pour un refus (404 générique)
     */
    public static function handle($rawBody, $timestamp, $nonce, $signature)
    {
        // Secret jamais généré ici : sans heartbeat préalable, tout est refusé.
        $secret = Berlioz_Settings::callback_secret();
        if ($secret === '' || !Berlioz_Auth::verify_v2($timestamp, $nonce, $signature, $rawBody, $secret)) {
            return null;
        }
        // Signature valide : le nonce ne doit jamais avoir servi (requête rejouée)
        $nonces = new Berlioz_Nonce_Store(Berlioz_Util::data_dir('nonces'));
        if (!$nonces->claim((string) $nonce)) {
            return null;
        }
        $payload = json_decode($rawBody, true);
        if (!is_array($payload) || !isset($payload['action']) || !is_string($payload['action'])) {
            return array(400, array('ok' => false, 'error' => 'bad_request'));
        }
        self::$handling = true;
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }

        try {
            return self::dispatch($payload);
        } catch (Throwable $e) {
            // Requête authentifiée : le détail aide au diagnostic.
            return array(500, array(
                'ok' => false,
                'error' => 'internal_error',
                'type' => get_class($e),
                'message' => $e->getMessage(),
            ));
        }
    }

    /** Sépare le code HTTP suggéré (clé status) de la réponse. */
    private static function with_status(array $result, $default = 200)
    {
        $status = isset($result['status']) ? (int) $result['status'] : $default;
        unset($result['status']);

        return array($status, $result);
    }

    /**
     * rollback {changeset_id} (correctif) ou {backup_id} : sauvegarde d'une
     * mise à jour du cœur, d'une extension/thème, ou d'un correctif.
     */
    private static function rollback(array $payload)
    {
        $applier = new Berlioz_Changeset_Applier();
        if (!empty($payload['changeset_id'])) {
            return $applier->rollback((string) $payload['changeset_id']);
        }
        $backupId = isset($payload['backup_id']) ? (string) $payload['backup_id'] : '';
        if ($backupId === '') {
            return array('ok' => false, 'status' => 400, 'error' => 'invalid_changeset_id');
        }
        $result = Berlioz_Core_Upgrade::rollback_backup($backupId);
        if ($result === null) {
            $result = Berlioz_Upgrader::rollback_backup($backupId);
        }
        if ($result === null) {
            $result = $applier->rollback($backupId);
            if (isset($result['error']) && $result['error'] === 'invalid_changeset_id') {
                $result = array('ok' => false, 'status' => 404, 'error' => 'backup_not_found');
            }
        }

        return $result;
    }

    private static function dispatch(array $payload)
    {
        switch ($payload['action']) {
            case 'ping':
                $version = Berlioz_Inventory::wp_version();

                return array(200, array(
                    'ok' => true,
                    'module_version' => BERLIOZ_DEV_VERSION,
                    'cms' => 'wordpress',
                    'cms_version' => $version,
                    'wp_version' => $version,
                    'php_version' => PHP_VERSION,
                    'shops' => Berlioz_Inventory::shops(),
                ));

            case 'inventory':
                return array(200, array('ok' => true, 'inventory' => Berlioz_Inventory::collect()));

            case 'health':
                return array(200, array('ok' => true, 'health' => Berlioz_Health_Check::run()));

            case 'export_step':
                $exporter = new Berlioz_Exporter();

                return self::with_status($exporter->step($payload, Berlioz_Settings::client()));

            case 'apply_changeset':
                $applier = new Berlioz_Changeset_Applier();

                return self::with_status($applier->apply($payload));

            case 'file_hashes':
                $applier = new Berlioz_Changeset_Applier();
                $paths = (isset($payload['paths']) && is_array($payload['paths'])) ? $payload['paths'] : array();

                return self::with_status($applier->file_hashes($paths));

            case 'rollback':
                return self::with_status(self::rollback($payload));

            case 'block_ips':
                return array(200, array('ok' => true) + Berlioz_Ip_Block::run($payload));

            case 'integrity_scan':
                return array(200, array('ok' => true) + Berlioz_Integrity::scan($payload));

            case 'upgrade_module':
                return self::with_status(Berlioz_Upgrader::run($payload));

            case 'core_upgrade_probe':
            case 'core_upgrade_run':
            case 'core_upgrade_status':
                $params = (isset($payload['params']) && is_array($payload['params'])) ? $payload['params'] : $payload;

                return self::with_status(Berlioz_Core_Upgrade::run($payload['action'], $params));

            case 'backoffice_op':
                return self::with_status(Berlioz_Backoffice::run($payload));

            case 'sitemap_setup':
                return self::with_status(Berlioz_Sitemap::setup($payload));

            case 'sitemap_status':
                return self::with_status(Berlioz_Sitemap::status($payload));

            default:
                return array(400, array('ok' => false, 'error' => 'unknown_action'));
        }
    }
}
