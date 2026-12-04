<?php
/**
 * Berlioz Dev — page de réglages : Réglages → Berlioz Dev (Réglages du
 * réseau en multisite). Clé API, URL de la plateforme, bouton « Enregistrer
 * et tester la connexion », état du connecteur.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Admin
{
    const PAGE = 'berlioz-dev';

    /** @var array messages [type, texte] de la requête */
    private static $notices = array();

    public static function init()
    {
        if (is_multisite()) {
            add_action('network_admin_menu', array(__CLASS__, 'menu'));
            add_filter('network_admin_plugin_action_links_' . plugin_basename(BERLIOZ_DEV_FILE), array(__CLASS__, 'action_links'));
        } else {
            add_action('admin_menu', array(__CLASS__, 'menu'));
        }
        add_filter('plugin_action_links_' . plugin_basename(BERLIOZ_DEV_FILE), array(__CLASS__, 'action_links'));
    }

    public static function page_url()
    {
        return is_multisite()
            ? network_admin_url('settings.php?page=' . self::PAGE)
            : admin_url('options-general.php?page=' . self::PAGE);
    }

    public static function action_links($links)
    {
        if (current_user_can(Berlioz_Settings::capability())) {
            array_unshift($links, '<a href="' . esc_url(self::page_url()) . '">' . esc_html__('Réglages', 'berlioz-dev') . '</a>');
        }

        return $links;
    }

    public static function menu()
    {
        $hook = is_multisite()
            ? add_submenu_page('settings.php', 'Berlioz Dev', 'Berlioz Dev', Berlioz_Settings::capability(), self::PAGE, array(__CLASS__, 'render'))
            : add_options_page('Berlioz Dev', 'Berlioz Dev', Berlioz_Settings::capability(), self::PAGE, array(__CLASS__, 'render'));
        if ($hook) {
            add_action('load-' . $hook, array(__CLASS__, 'handle_post'));
        }
    }

    /** Traitement du formulaire, avant tout affichage. */
    public static function handle_post()
    {
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['berlioz_dev_action'])) {
            return;
        }
        if (!current_user_can(Berlioz_Settings::capability())) {
            wp_die(esc_html__('Accès refusé.', 'berlioz-dev'), 403);
        }
        check_admin_referer('berlioz_dev_settings');

        $apiKey = isset($_POST['berlioz_dev_api_key']) ? trim(sanitize_text_field(wp_unslash($_POST['berlioz_dev_api_key']))) : '';
        $platformUrl = isset($_POST['berlioz_dev_platform_url']) ? trim(esc_url_raw(wp_unslash($_POST['berlioz_dev_platform_url']), array('https', 'http'))) : '';
        if ($platformUrl === '') {
            $platformUrl = Berlioz_Settings::DEFAULT_PLATFORM_URL;
        }
        if (!wp_http_validate_url($platformUrl) && strpos($platformUrl, 'http://localhost') !== 0 && strpos($platformUrl, 'http://127.0.0.1') !== 0) {
            self::$notices[] = array('error', __('URL de plateforme invalide.', 'berlioz-dev'));
        } else {
            Berlioz_Settings::set(Berlioz_Settings::OPT_PLATFORM_URL, untrailingslashit($platformUrl));
            if ($apiKey !== '') {
                if (!preg_match('/^bw_[A-Za-z0-9_\-]{8,}$/', $apiKey)) {
                    self::$notices[] = array('warning', __('La clé ne ressemble pas à une clé Berlioz (bw_…) ; elle est enregistrée quand même.', 'berlioz-dev'));
                }
                if (!Berlioz_Settings::store_api_key($apiKey)) {
                    self::$notices[] = array('error', __('Clé API non enregistrée : OpenSSL n’est pas disponible pour la chiffrer.', 'berlioz-dev'));
                }
            }
            self::$notices[] = array('success', __('Configuration enregistrée.', 'berlioz-dev'));
        }

        if ($_POST['berlioz_dev_action'] === 'test') {
            $test = self::test_connection();
            self::$notices[] = $test['ok']
                ? array('success', __('Connexion à la plateforme réussie (heartbeat accepté).', 'berlioz-dev'))
                : array('error', __('Échec de connexion : ', 'berlioz-dev') . $test['message']);
        }
    }

    /** @return array{ok: bool, message: string} */
    private static function test_connection()
    {
        if (Berlioz_Settings::api_key() === '') {
            return array('ok' => false, 'message' => __('aucune clé API enregistrée.', 'berlioz-dev'));
        }
        try {
            // Créneau réservé avant l'appel : une requête concurrente (WP-Cron)
            // n'enverra pas un second heartbeat.
            Berlioz_Settings::set(Berlioz_Settings::OPT_LAST_HEARTBEAT, time());
            $result = Berlioz_Plugin::run_heartbeat();
            if ($result['ok']) {
                return array('ok' => true, 'message' => 'ok');
            }
            $detail = '';
            if (is_array($result['body']) && isset($result['body']['detail'])) {
                $detail = is_string($result['body']['detail']) ? $result['body']['detail'] : wp_json_encode($result['body']['detail']);
            }

            return array('ok' => false, 'message' => 'HTTP ' . (int) $result['status']
                . ($result['error'] !== '' ? ' — ' . $result['error'] : '')
                . ($detail !== '' ? ' — ' . $detail : ''));
        } catch (Throwable $e) {
            return array('ok' => false, 'message' => $e->getMessage());
        }
    }

    public static function render()
    {
        if (!current_user_can(Berlioz_Settings::capability())) {
            return;
        }
        $keyConfigured = Berlioz_Settings::api_key() !== '';
        $lastHeartbeat = (int) Berlioz_Settings::get(Berlioz_Settings::OPT_LAST_HEARTBEAT, 0);
        $lastStatus = (string) Berlioz_Settings::get(Berlioz_Settings::OPT_LAST_HB_STATUS, '');
        $rows = array(
            __('Version du connecteur', 'berlioz-dev') => BERLIOZ_DEV_VERSION,
            __('Clé API', 'berlioz-dev') => $keyConfigured ? __('configurée (chiffrée)', 'berlioz-dev') : __('non configurée', 'berlioz-dev'),
            __('Secret de rappel', 'berlioz-dev') => Berlioz_Settings::callback_secret() !== '' ? __('configuré', 'berlioz-dev') : __('non configuré', 'berlioz-dev'),
            __('Dernier heartbeat', 'berlioz-dev') => $lastHeartbeat > 0
                ? wp_date('Y-m-d H:i:s', $lastHeartbeat) . ($lastStatus !== '' ? ' (' . $lastStatus . ')' : '')
                : __('jamais', 'berlioz-dev'),
            __('Point d\'entrée plateforme', 'berlioz-dev') => Berlioz_Settings::callback_url(),
            __('Multisite', 'berlioz-dev') => is_multisite() ? __('actif — configuration commune au réseau', 'berlioz-dev') : __('inactif', 'berlioz-dev'),
        );
        echo '<div class="wrap"><h1>Berlioz Dev</h1>';
        echo '<p>' . esc_html__('Maintenance de votre site par l\'agent IA Tanguy : inventaire, remontée d\'erreurs, sauvegardes et correctifs avec retour arrière automatique.', 'berlioz-dev') . '</p>';
        foreach (self::$notices as $notice) {
            echo '<div class="notice notice-' . esc_attr($notice[0]) . '"><p>' . esc_html($notice[1]) . '</p></div>';
        }
        echo '<form method="post" action="">';
        wp_nonce_field('berlioz_dev_settings');
        echo '<h2>' . esc_html__('Connexion à la plateforme Berlioz', 'berlioz-dev') . '</h2>';
        echo '<table class="form-table" role="presentation"><tbody>';
        echo '<tr><th scope="row"><label for="berlioz_dev_api_key">' . esc_html__('Clé API', 'berlioz-dev') . '</label></th><td>';
        echo '<input type="password" autocomplete="off" class="regular-text code" id="berlioz_dev_api_key" name="berlioz_dev_api_key" value="" placeholder="' . esc_attr($keyConfigured ? '••••••••••••' : 'bw_...') . '">';
        echo '<p class="description">' . esc_html($keyConfigured
            ? __('Une clé est déjà enregistrée (chiffrée). Laissez vide pour la conserver, ou saisissez une nouvelle clé bw_… pour la remplacer.', 'berlioz-dev')
            : __('Clé fournie par Berlioz (format bw_…).', 'berlioz-dev')) . '</p></td></tr>';
        echo '<tr><th scope="row"><label for="berlioz_dev_platform_url">' . esc_html__('URL de la plateforme', 'berlioz-dev') . '</label></th><td>';
        echo '<input type="url" class="regular-text code" id="berlioz_dev_platform_url" name="berlioz_dev_platform_url" value="' . esc_attr(Berlioz_Settings::platform_url()) . '">';
        echo '<p class="description">' . esc_html__('Ne modifier que sur instruction de Berlioz.', 'berlioz-dev') . '</p></td></tr>';
        echo '</tbody></table>';
        echo '<p class="submit">';
        echo '<button type="submit" class="button button-primary" name="berlioz_dev_action" value="save">' . esc_html__('Enregistrer', 'berlioz-dev') . '</button> ';
        echo '<button type="submit" class="button" name="berlioz_dev_action" value="test">' . esc_html__('Enregistrer et tester la connexion', 'berlioz-dev') . '</button>';
        echo '</p></form>';

        echo '<h2>' . esc_html__('État du connecteur', 'berlioz-dev') . '</h2>';
        echo '<table class="widefat striped" style="max-width:900px"><tbody>';
        foreach ($rows as $label => $value) {
            echo '<tr><td style="width:260px"><strong>' . esc_html($label) . '</strong></td><td><code>' . esc_html($value) . '</code></td></tr>';
        }
        echo '</tbody></table>';
        echo '<p class="description">' . esc_html__('Le heartbeat est déclenché par le trafic du site (au plus une fois par heure), avec une tâche WP-Cron horaire en secours.', 'berlioz-dev') . '</p>';
        echo '</div>';
    }
}
