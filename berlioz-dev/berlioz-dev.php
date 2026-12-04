<?php
/**
 * Plugin Name:       Berlioz Dev
 * Plugin URI:        https://berlioz.dev
 * Description:       Maintenance de votre site par l'agent IA Tanguy : inventaire, remontée d'erreurs, sauvegardes (code + base) et correctifs avec sauvegarde et retour arrière automatiques.
 * Version:           1.1.0
 * Requires at least: 5.6
 * Requires PHP:      7.2
 * Author:            Berlioz
 * Author URI:        https://berlioz.dev
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       berlioz-dev
 * Network:           true
 *
 * Connecteur WordPress de la plateforme Berlioz Dev. Il parle exactement le
 * même protocole que le module PrestaShop « berliozdev » : heartbeat
 * authentifié par clé API, point d'entrée signé HMAC (secret de rappel),
 * export par étapes vers S3, correctifs avec sauvegarde et retour arrière.
 *
 * Toutes les classes sont chargées dès le démarrage (et pas à la demande) :
 * lors d'une mise à jour du connecteur par lui-même, les fichiers sont
 * remplacés sur le disque pendant la requête ; le code déjà en mémoire doit
 * suffire jusqu'à la réponse.
 */

if (!defined('ABSPATH')) {
    exit;
}

define('BERLIOZ_DEV_VERSION', '1.1.0');
define('BERLIOZ_DEV_FILE', __FILE__);
define('BERLIOZ_DEV_DIR', __DIR__);

require_once __DIR__ . '/includes/class-berlioz-util.php';
require_once __DIR__ . '/includes/class-berlioz-crypto.php';
require_once __DIR__ . '/includes/class-berlioz-auth.php';
require_once __DIR__ . '/includes/class-berlioz-nonce-store.php';
require_once __DIR__ . '/includes/class-berlioz-db.php';
require_once __DIR__ . '/includes/class-berlioz-api-client.php';
require_once __DIR__ . '/includes/class-berlioz-settings.php';
require_once __DIR__ . '/includes/class-berlioz-inventory.php';
require_once __DIR__ . '/includes/class-berlioz-security.php';
require_once __DIR__ . '/includes/class-berlioz-exporter.php';
require_once __DIR__ . '/includes/class-berlioz-cache.php';
require_once __DIR__ . '/includes/class-berlioz-health-check.php';
require_once __DIR__ . '/includes/class-berlioz-changeset-applier.php';
require_once __DIR__ . '/includes/class-berlioz-error-capture.php';
require_once __DIR__ . '/includes/class-berlioz-ip-block.php';
require_once __DIR__ . '/includes/class-berlioz-integrity.php';
require_once __DIR__ . '/includes/class-berlioz-upgrader.php';
require_once __DIR__ . '/includes/class-berlioz-core-upgrade.php';
require_once __DIR__ . '/includes/class-berlioz-backoffice.php';
require_once __DIR__ . '/includes/class-berlioz-sitemap.php';
require_once __DIR__ . '/includes/class-berlioz-browser-beacon.php';
require_once __DIR__ . '/includes/class-berlioz-rest.php';
require_once __DIR__ . '/includes/class-berlioz-admin.php';
require_once __DIR__ . '/includes/class-berlioz-plugin.php';

register_activation_hook(__FILE__, array('Berlioz_Plugin', 'activate'));
register_deactivation_hook(__FILE__, array('Berlioz_Plugin', 'deactivate'));

Berlioz_Plugin::boot();
