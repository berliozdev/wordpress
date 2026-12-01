<?php
/**
 * Remontée d'erreurs : découpage et analyse de wp-content/debug.log (piles
 * d'appels multi-lignes, erreurs de base, avertissements ignorés),
 * extension mise en cause, format d'ingestion, lecture incrémentale avec
 * position avancée sur succès seulement, 20 événements par passage.
 * Exécution : php tests/test_debug_log.php
 */
$logFile = sys_get_temp_dir() . '/berlioz_debug_' . getmypid() . '.log';
define('WP_DEBUG_LOG', $logFile);
require __DIR__ . '/bootstrap.php';
berlioz_require('util');
berlioz_require('api-client');
berlioz_require('security');
berlioz_require('error-capture');

$root = rtrim(ABSPATH, '/');
$log = <<<LOG
[29-Nov-2026 22:10:33 UTC] PHP Warning:  Undefined array key "x" in {$root}/wp-content/plugins/bavard/bavard.php on line 12
[29-Nov-2026 22:10:34 UTC] PHP Fatal error:  Uncaught Error: Call to undefined function foo() in {$root}/wp-content/plugins/ma-boutique/inc/panier.php:42
Stack trace:
#0 {$root}/wp-includes/class-wp-hook.php(324): ma_boutique_init('')
#1 {main}
  thrown in {$root}/wp-content/plugins/ma-boutique/inc/panier.php on line 42
[29-Nov-2026 22:10:35 UTC] PHP Deprecated:  Creation of dynamic property in {$root}/wp-content/themes/vieux/functions.php on line 3
[29-Nov-2026 22:10:36 Europe/Paris] WordPress database error Table 'wp.wp_absente' doesn't exist for query SELECT * FROM wp_absente made by require('wp-blog-header.php'), wp()
[29-Nov-2026 22:10:37 UTC] PHP Parse error:  syntax error, unexpected token "}" in {$root}/wp-content/themes/mon-theme/functions.php on line 88
[29-Nov-2026 22:10:38 UTC] PHP Fatal error:  Allowed memory size of 134217728 bytes exhausted (tried to allocate 20480 bytes) in {$root}/wp-includes/wp-db.php on line 2056

LOG;

/* ---------------- Découpage ---------------- */

$split = Berlioz_Error_Capture::split_entries($log, 0, true);
check('6 entrées (pile rattachée à son erreur)', count($split['entries']) === 6, (string) count($split['entries']));
check('pile d\'appels dans l\'entrée fatale', strpos($split['entries'][1]['text'], '#1 {main}') !== false && strpos($split['entries'][1]['text'], 'thrown in') !== false);
check('position de fin = taille', $split['end'] === strlen($log));

$partial = $log . '[29-Nov-2026 22:10:39 UTC] PHP Fatal error:  en cours d\'écri';
$split2 = Berlioz_Error_Capture::split_entries($partial, 0, true);
check('ligne incomplète laissée pour le passage suivant', count($split2['entries']) === 6 && $split2['end'] === strlen($log));

$cut = strpos($log, 'Stack trace:') + 5; // morceau coupé au milieu d'une pile, pas en fin de fichier
$split3 = Berlioz_Error_Capture::split_entries(substr($log, 0, $cut), 0, false);
check('morceau tronqué : entrée en cours non retenue', count($split3['entries']) === 1 && $split3['end'] === $split3['entries'][0]['end']);

$offsetSplit = Berlioz_Error_Capture::split_entries(substr($log, 100), 100, true);
check('positions absolues avec décalage', $offsetSplit['entries'][0]['start'] >= 100);

/* ---------------- Analyse ---------------- */

$parsed = array();
foreach ($split['entries'] as $entry) {
    $parsed[] = Berlioz_Error_Capture::parse_entry($entry['text']);
}
check('avertissement ignoré', $parsed[0] === null);
check('dépréciation ignorée', $parsed[2] === null);
$fatal = $parsed[1];
check('fatale : type et sévérité', $fatal['type'] === 'Fatal error' && $fatal['severity'] === 'fatal');
check('fatale : message sans la pile', $fatal['message'] === "Uncaught Error: Call to undefined function foo() in {$root}/wp-content/plugins/ma-boutique/inc/panier.php:42");
check('fatale : fichier et ligne', $fatal['file'] === $root . '/wp-content/plugins/ma-boutique/inc/panier.php' && $fatal['line'] === 42);
check('fatale : pile conservée', strpos((string) $fatal['trace'], '#0 ') !== false);
check('fatale : horodatage UTC', $fatal['timestamp'] === date('c', strtotime('29 Nov 2026 22:10:34 UTC')));
check('erreur de base retenue (sévérité error)', $parsed[3]['type'] === 'Database error' && $parsed[3]['severity'] === 'error');
check('erreur d\'analyse : « on line »', $parsed[4]['type'] === 'Parse error' && $parsed[4]['line'] === 88);
check('mémoire épuisée : fatale du cœur', $parsed[5]['severity'] === 'fatal' && Berlioz_Error_Capture::component_from_path($parsed[5]['file']) === 'core');
check('ligne sans date ignorée', Berlioz_Error_Capture::parse_entry('PHP Fatal error: x') === null);

/* ---------------- Extension mise en cause ---------------- */

check('extension', Berlioz_Error_Capture::component_from_path('/var/www/wp-content/plugins/woocommerce/includes/a.php') === 'plugin:woocommerce');
check('extension à fichier unique', Berlioz_Error_Capture::plugin_slug_from_path('/var/www/wp-content/plugins/hello.php') === 'hello');
check('must-use', Berlioz_Error_Capture::component_from_path('/var/www/wp-content/mu-plugins/outil.php') === 'mu-plugin:outil');
check('thème', Berlioz_Error_Capture::component_from_path('/var/www/wp-content/themes/astra/functions.php') === 'theme:astra');
check('Bedrock (app/plugins)', Berlioz_Error_Capture::plugin_slug_from_path('/srv/web/app/plugins/acf/acf.php') === 'acf');
check('cœur', Berlioz_Error_Capture::component_from_path('/var/www/wp-includes/load.php') === 'core');
check('inconnu', Berlioz_Error_Capture::component_from_path('/var/www/index.php') === null && Berlioz_Error_Capture::component_from_path('') === null);

/* ---------------- Événement d'ingestion ---------------- */

$event = Berlioz_Error_Capture::build_event(array_merge($fatal, array('source' => 'debug_log')));
check('microservice wordpress', $event['microservice'] === 'wordpress');
check('error_id wp_<16 hex>', (bool) preg_match('/^wp_[a-f0-9]{16}$/', $event['error_id']));
check('catégorie critical pour une fatale', $event['error_category'] === 'critical');
check('exception.type', $event['exception']['type'] === 'Fatal error');
check('contexte : extension, fichier, ligne, sévérité', $event['additional_context']['plugin'] === 'ma-boutique'
    && $event['additional_context']['line'] === 42 && $event['additional_context']['severity'] === 'fatal' && $event['additional_context']['blog_id'] === 1);
check('environnement : clés attendues', array_keys($event['environment']) === array('wordpress_version', 'php_version', 'shop_url'));
$same = Berlioz_Error_Capture::build_event(array_merge($fatal, array('source' => 'recovery_mode', 'type' => 'E_ERROR')));
check('même erreur vue par deux sources : même empreinte', $same['error_hash'] === $event['error_hash']);

/* ---------------- Lecture incrémentale ---------------- */

class Fake_Client extends Berlioz_Api_Client
{
    public $events = array();
    public $failAfter = null;

    public function __construct()
    {
        parent::__construct('https://plateforme.test', 'bw_test');
    }

    public function ingest(array $event)
    {
        if ($this->failAfter !== null && count($this->events) >= $this->failAfter) {
            return array('ok' => false, 'status' => 503, 'body' => null, 'error' => '');
        }
        $this->events[] = $event;

        return array('ok' => true, 'status' => 200, 'body' => null, 'error' => '');
    }
}

Berlioz_Util::set_data_dir($root . '/data');
mkdir($root . '/data', 0755, true);
file_put_contents($logFile, $log);

$client = new Fake_Client();
$client->failAfter = 2;
$r = Berlioz_Error_Capture::forward($client);
check('échec d\'envoi signalé', $r['failed'] === true && $r['sent'] === 2);
$offsets = json_decode(file_get_contents($root . '/data/errcap_offsets.json'), true);
$pos = reset($offsets)['pos'];
check('position arrêtée au début de l\'entrée non envoyée', $pos === $split['entries'][4]['start'], $pos . ' vs ' . $split['entries'][4]['start']);

$client->failAfter = null;
$r = Berlioz_Error_Capture::forward($client);
check('reprise : les 2 restantes envoyées, sans doublon', $r['sent'] === 2 && count($client->events) === 4);
$offsets = json_decode(file_get_contents($root . '/data/errcap_offsets.json'), true);
check('position en fin de fichier', reset($offsets)['pos'] === strlen($log));
$types = array_map(function ($e) { return $e['exception']['type']; }, $client->events);
check('ordre et types', $types === array('Fatal error', 'Database error', 'Parse error', 'Fatal error'), implode(',', $types));

$r = Berlioz_Error_Capture::forward($client);
check('rien de nouveau : aucun envoi', $r['sent'] === 0);

// Plafond de 20 événements par passage.
$many = '';
for ($i = 0; $i < 25; ++$i) {
    $many .= "[29-Nov-2026 23:00:00 UTC] PHP Fatal error:  Erreur numéro $i in {$root}/wp-content/plugins/p/p.php on line $i\n";
}
file_put_contents($logFile, $many, FILE_APPEND);
$r = Berlioz_Error_Capture::forward($client);
check('20 événements au plus par passage', $r['sent'] === 20);
$r = Berlioz_Error_Capture::forward($client);
check('le reste au passage suivant', $r['sent'] === 5);

// Journal vidé (rotation) : reprise au début.
file_put_contents($logFile, "[29-Nov-2026 23:10:00 UTC] PHP Fatal error:  Après rotation in {$root}/x.php on line 1\n");
$r = Berlioz_Error_Capture::forward($client);
check('journal tronqué : relu depuis le début', $r['sent'] === 1);

unlink($logFile);
berlioz_finish();
