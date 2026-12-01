<?php
/**
 * Bloc security de l'inventaire : algorithme d'empreinte, connexions
 * (format compact du module PrestaShop), appareil, IP derrière un proxy,
 * fichiers sensibles à la racine ; et verdict du health check.
 * Exécution : php tests/test_security.php
 */
require __DIR__ . '/bootstrap.php';
berlioz_require('util');
berlioz_require('security');
berlioz_require('health-check');

/* ---------------- Empreintes ---------------- */

check('bcrypt WordPress 6.8+ ($wp$2y$)', Berlioz_Security::hash_algo('$wp$2y$10$abcdefghijklmnopqrstuuJ0zZ1') === 'bcrypt');
check('bcrypt brut', Berlioz_Security::hash_algo('$2y$10$abc') === 'bcrypt');
check('phpass', Berlioz_Security::hash_algo('$P$BqwertyuiopasdfghjklzxcvbnmQWE.') === 'phpass');
check('md5 hérité', Berlioz_Security::hash_algo('5f4dcc3b5aa765d61d8327deb882cf99') === 'md5');
check('argon2', Berlioz_Security::hash_algo('$argon2id$v=19$m=65536') === 'argon2');
check('autre', Berlioz_Security::hash_algo('plaintext') === 'other');
check('vide', Berlioz_Security::hash_algo('') === null);

/* ---------------- Connexions ---------------- */

$now = 1795990000;
$v = Berlioz_Security::add_visit(array(), 1, '203.0.113.5', 'Chrome · Windows', $now, true);
check('première connexion notée', $v['1|203.0.113.5']['n'] === 1 && $v['1|203.0.113.5']['d'] === array('Chrome · Windows'));
check('visite admin le même jour, même appareil : rien à écrire', Berlioz_Security::add_visit($v, 1, '203.0.113.5', 'Chrome · Windows', $now + 60, false) === null);
$v2 = Berlioz_Security::add_visit($v, 1, '203.0.113.5', 'Chrome · Windows', $now + 120, true);
check('nouvelle connexion le même jour : compteur +1', $v2['1|203.0.113.5']['n'] === 2);
$v3 = Berlioz_Security::add_visit($v2, 1, '203.0.113.5', 'Firefox · macOS', $now + 180, false);
check('nouvel appareil noté en tête', $v3['1|203.0.113.5']['d'] === array('Firefox · macOS', 'Chrome · Windows') && $v3['1|203.0.113.5']['n'] === 2);
$v4 = Berlioz_Security::add_visit($v3, 1, '203.0.113.5', 'Chrome · Windows', $now + 86400, false);
check('visite le lendemain : compteur +1', $v4['1|203.0.113.5']['n'] === 3);
$devices = $v4;
foreach (array('Edge · Windows', 'Safari · iOS', 'Opera · Linux') as $i => $d) {
    $devices = Berlioz_Security::add_visit($devices, 1, '203.0.113.5', $d, $now + 86500 + $i, false);
}
check('3 appareils au plus', count($devices['1|203.0.113.5']['d']) === 3);
$old = Berlioz_Security::add_visit($v, 2, '198.51.100.1', null, $now + 31 * 86400, true);
check('entrées de plus de 30 jours purgées', !isset($old['1|203.0.113.5']) && isset($old['2|198.51.100.1']));
$many = array();
for ($i = 0; $i < 120; ++$i) {
    $many = Berlioz_Security::add_visit($many, $i + 1, '192.0.2.1', null, $now + $i, true);
}
check('100 couples au plus, les plus récents', count($many) === 100 && isset($many['120|192.0.2.1']) && !isset($many['1|192.0.2.1']));
$fmt = Berlioz_Security::format_visits(array_slice($v4, 0, 1, true));
check('format des connexions', array_keys($fmt[0]) === array('employee_id', 'ip', 'count', 'last', 'devices') && $fmt[0]['employee_id'] === 1);

check('appareil : Chrome · Windows', Berlioz_Security::device_label('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36') === 'Chrome · Windows');
check('appareil : Safari · iOS', Berlioz_Security::device_label('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1') === 'Safari · iOS');
check('appareil : script', Berlioz_Security::device_label('curl/8.4.0') === 'Script · autre système');
check('appareil : vide', Berlioz_Security::device_label('') === null);

$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4';
check('IP publique directe : X-Forwarded-For ignoré', Berlioz_Security::client_ip() === '203.0.113.9');
$_SERVER['REMOTE_ADDR'] = '10.0.0.2';
$_SERVER['HTTP_X_FORWARDED_FOR'] = 'pas-une-ip, 198.51.100.7, 10.0.0.1';
check('derrière un proxy local : première IP valide de X-Forwarded-For', Berlioz_Security::client_ip() === '198.51.100.7');

/* ---------------- Fichiers sensibles ---------------- */

$root = rtrim(ABSPATH, '/');
mkdir($root . '/.git');
foreach (array('wp-config.php', 'index.php', 'readme.html', 'wp-config.php.bak', 'phpinfo.php', 'sauvegarde.sql.gz', 'site.zip', 'error_log') as $f) {
    file_put_contents($root . '/' . $f, 'x');
}
file_put_contents($root . '/wp-config-sample.php', "define('DB_NAME', 'database_name_here');");
$found = Berlioz_Security::sensitive_files($root);
sort($found);
check('fichiers sensibles repérés', $found === array('.git/', 'error_log', 'phpinfo.php', 'readme.html', 'sauvegarde.sql.gz', 'site.zip', 'wp-config.php.bak'), implode(', ', $found));
file_put_contents($root . '/wp-config-sample.php', "define('DB_NAME', 'prod_shop'); define('DB_PASSWORD', 'secret');");
check('wp-config-sample.php rempli = sensible', in_array('wp-config-sample.php', Berlioz_Security::sensitive_files($root), true));
check('dossier illisible -> null', Berlioz_Security::sensitive_files($root . '/absent') === null);

/* ---------------- Health check ---------------- */

check('page saine', Berlioz_Health_Check::evaluate('<html><body>Bonjour</body></html>', 200)['ok'] === true);
check('HTTP 500', Berlioz_Health_Check::evaluate('<html></html>', 500)['error'] === 'http status 500');
check('erreur critique (anglais)', !Berlioz_Health_Check::evaluate('<p>There has been a critical error on this website.</p>', 200)['ok']);
check('erreur critique (français)', !Berlioz_Health_Check::evaluate('<p>Il y a eu une erreur critique sur ce site.</p>', 500)['ok']);
check('Fatal error affichée', !Berlioz_Health_Check::evaluate("<br />\n<b>Fatal error</b>:  Uncaught Error", 200)['ok']);
check('connexion base impossible', !Berlioz_Health_Check::evaluate('<h1>Error establishing a database connection</h1>', 200)['ok']);
check('article parlant d\'erreur fatale : pas de faux positif', Berlioz_Health_Check::evaluate('<p>Comment corriger une erreur fatale dans PHP ?</p>', 200)['ok']);
check('échec réseau', Berlioz_Health_Check::evaluate(false, 0, 'timeout')['error'] === 'timeout');

berlioz_finish();
