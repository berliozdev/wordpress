<?php
/**
 * Berlioz Dev — amorçage : hooks, heartbeat, tâches de fond.
 *
 * Heartbeat : déclenché par le trafic, au plus une fois par heure, en fin de
 * requête (action shutdown, après l'envoi de la réponse quand PHP-FPM le
 * permet), + tâche WP-Cron horaire « berlioz_dev_heartbeat » en secours.
 * Remontée d'erreurs : au plus toutes les 5 minutes, même mécanisme.
 * Rien ne tourne pendant une requête déjà en erreur fatale, ni pendant une
 * commande de la plateforme.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Plugin
{
    const HEARTBEAT_INTERVAL = 3600;
    const ERRORSCAN_INTERVAL = 300;
    const CRON_HOOK = 'berlioz_dev_heartbeat';

    public static function boot()
    {
        if (PHP_SAPI !== 'cli') {
            Berlioz_Error_Capture::install();
        }
        Berlioz_Rest::init();
        Berlioz_Admin::init();

        add_action('wp_login', array('Berlioz_Security', 'on_login'), 10, 2);
        add_action('admin_init', array('Berlioz_Security', 'on_admin_visit'));
        add_action('after_password_reset', array('Berlioz_Security', 'on_password_changed'));
        add_action('wp_set_password', array(__CLASS__, 'on_set_password'), 10, 2);
        add_action('profile_update', array('Berlioz_Security', 'on_profile_update'), 10, 2);
        add_action('wp_footer', array('Berlioz_Browser_Beacon', 'render'), 99);
        add_action(self::CRON_HOOK, array(__CLASS__, 'cron_tick'));
        add_action('shutdown', array(__CLASS__, 'on_shutdown'), 1000);
    }

    /** wp_set_password (WordPress 6.2+) : ($password, $user_id, …). */
    public static function on_set_password($password, $userId = 0)
    {
        Berlioz_Security::on_password_changed($userId);
    }

    public static function activate($networkWide = false)
    {
        try {
            if ((string) Berlioz_Settings::get(Berlioz_Settings::OPT_PLATFORM_URL, '') === '') {
                Berlioz_Settings::set(Berlioz_Settings::OPT_PLATFORM_URL, Berlioz_Settings::DEFAULT_PLATFORM_URL);
            }
            Berlioz_Settings::ensure_callback_secret();
            Berlioz_Settings::data_key();
            Berlioz_Util::data_dir();
        } catch (Throwable $e) {
            // Non bloquant : secret et dossier créés au premier heartbeat.
        }
        self::ensure_cron();
    }

    public static function deactivate()
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    public static function ensure_cron()
    {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 300, 'hourly', self::CRON_HOOK);
        }
    }

    /** Connecteur rattaché (test bon marché, sans déchiffrement). */
    public static function attached()
    {
        return Berlioz_Settings::browser_token() !== '';
    }

    /** Fin de requête : erreurs (5 min) puis heartbeat (1 h). */
    public static function on_shutdown()
    {
        try {
            if (Berlioz_Rest::$handling || !self::attached() || (defined('WP_INSTALLING') && WP_INSTALLING)) {
                return;
            }
            $err = error_get_last();
            if (is_array($err) && in_array($err['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR), true)) {
                return; // requête en échec : seule la mise en file de l'erreur
            }
            $now = time();
            $errorsDue = $now - (int) Berlioz_Settings::get(Berlioz_Settings::OPT_LAST_ERRORSCAN, 0) >= self::ERRORSCAN_INTERVAL;
            $heartbeatDue = $now - (int) Berlioz_Settings::get(Berlioz_Settings::OPT_LAST_HEARTBEAT, 0) >= self::HEARTBEAT_INTERVAL;
            if (!$errorsDue && !$heartbeatDue) {
                return;
            }
            // Créneaux réservés tout de suite (requêtes concurrentes).
            if ($errorsDue) {
                Berlioz_Settings::set(Berlioz_Settings::OPT_LAST_ERRORSCAN, $now);
            }
            if ($heartbeatDue) {
                Berlioz_Settings::set(Berlioz_Settings::OPT_LAST_HEARTBEAT, $now);
            }
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request(); // le visiteur n'attend pas le réseau
            }
            @set_time_limit(60);
            if ($heartbeatDue) {
                self::ensure_cron();
                self::run_heartbeat();
            } elseif ($errorsDue) {
                self::forward_errors();
            }
        } catch (Throwable $e) {
            // Le connecteur ne doit jamais impacter le site.
        }
    }

    /** Tâche WP-Cron horaire : heartbeat si le trafic ne l'a pas fait. */
    public static function cron_tick()
    {
        if (!self::attached()) {
            return;
        }
        $now = time();
        if ($now - (int) Berlioz_Settings::get(Berlioz_Settings::OPT_LAST_HEARTBEAT, 0) >= self::HEARTBEAT_INTERVAL - 60) {
            Berlioz_Settings::set(Berlioz_Settings::OPT_LAST_HEARTBEAT, $now);
            Berlioz_Settings::set(Berlioz_Settings::OPT_LAST_ERRORSCAN, $now);
            self::run_heartbeat();
        } else {
            self::forward_errors();
        }
    }

    /**
     * Heartbeat : inventaire + rappel ; puis erreurs en attente si accepté.
     *
     * @return array réponse du client HTTP
     */
    public static function run_heartbeat()
    {
        $client = Berlioz_Settings::client();
        $result = $client->heartbeat(Berlioz_Inventory::collect(), Berlioz_Settings::callback_descriptor());
        Berlioz_Settings::set(Berlioz_Settings::OPT_LAST_HB_STATUS, $result['ok'] ? 'ok' : 'http_' . (int) $result['status']);
        if ($result['ok']) {
            try {
                Berlioz_Error_Capture::forward($client);
            } catch (Throwable $e) {
                // Rejoué au passage suivant.
            }
        }

        return $result;
    }

    public static function forward_errors()
    {
        if (Berlioz_Settings::api_key() === '') {
            return null;
        }

        return Berlioz_Error_Capture::forward(Berlioz_Settings::client());
    }
}
