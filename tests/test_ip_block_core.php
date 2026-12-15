<?php
/**
 * Blocage d'IP (bloc « # BEGIN Berlioz IP » du .htaccess, à côté du bloc
 * WordPress), redirection externe du scan d'intégrité, et politique de
 * choix de version de la mise à jour du cœur (même branche par défaut).
 * Exécution : php tests/test_ip_block_core.php
 */
require __DIR__ . '/bootstrap.php';
berlioz_require('util');
berlioz_require('ip-block');
berlioz_require('integrity');
berlioz_require('core-upgrade');

/* ---------------- IP ---------------- */

check('IPv4', Berlioz_Ip_Block::normalize(' 203.0.113.7 ') === '203.0.113.7');
check('IPv6 canonique', Berlioz_Ip_Block::normalize('2001:DB8:0:0::1') === '2001:db8::1');
check('CIDR', Berlioz_Ip_Block::normalize('198.51.100.0/24') === '198.51.100.0/24');
check('/0 refusé', Berlioz_Ip_Block::normalize('0.0.0.0/0') === null);
check('injection refusée', Berlioz_Ip_Block::normalize("1.2.3.4\nRequire all denied") === null);

$wp = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\n</IfModule>\n# END WordPress\n";
$root = rtrim(ABSPATH, '/');
file_put_contents($root . '/.htaccess', $wp);
$backups = $root . '/bk';
$r = Berlioz_Ip_Block::run(array('add' => array('203.0.113.7', '2001:db8::1', 'x')), $root, $backups, 'Apache/2.4');
$content = file_get_contents($root . '/.htaccess');
check('blocage appliqué', $r['success'] && $r['blocked'] === array('203.0.113.7', '2001:db8::1') && $r['rejected'] === array('x') && $r['applies'] === true);
check('bloc en tête, bloc WordPress intact', strpos($content, '# BEGIN Berlioz IP') === 0 && substr($content, -strlen($wp)) === $wp);
check('sha256 renvoyé', $r['sha256'] === hash('sha256', $content));
check('sauvegarde du .htaccess', count(glob($backups . '/htaccess-*.bak')) === 1);
$r = Berlioz_Ip_Block::run(array(), $root, $backups, 'nginx/1.25');
check('lecture seule + nginx : applies=false', $r['blocked'] === array('203.0.113.7', '2001:db8::1') && $r['applies'] === false);
$r = Berlioz_Ip_Block::run(array('remove' => array('203.0.113.7', '2001:db8::1')), $root, $backups, 'Apache');
check('liste vide : bloc retiré, fichier d\'origine', file_get_contents($root . '/.htaccess') === $wp);

/* ---------------- Redirection externe ---------------- */

check('redirection vers un domaine étranger', Berlioz_Integrity::external_redirect_host("RewriteRule ^(.*)$ https://spam.example/$1 [R=301,L]", array('monsite.fr')) === 'spam.example');
check('redirection vers le site lui-même', Berlioz_Integrity::external_redirect_host("Redirect 301 /a https://www.monsite.fr/b", array('monsite.fr')) === null);
check('hôte calculé ignoré', Berlioz_Integrity::external_redirect_host("RewriteRule ^ https://%{HTTP_HOST}/x", array()) === null);
check('ErrorDocument externe', Berlioz_Integrity::external_redirect_host("ErrorDocument 404 https://spam.example/", array('monsite.fr')) === 'spam.example');

/* ---------------- Directives dangereuses ---------------- */

$wpRules = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteBase /\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . /index.php [L]\n</IfModule>\n# END WordPress\n";
check('.htaccess de WordPress : rien', Berlioz_Integrity::htaccess_risk($wpRules) === null);
check('Wordfence', Berlioz_Integrity::htaccess_risk("# Wordfence WAF\n<IfModule mod_php7.c>\nphp_value auto_prepend_file '/home/x/public_html/wordfence-waf.php'\n</IfModule>\n<Files \".user.ini\">\nRequire all denied\n</Files>\n") === null);
check('cPanel : PHP 8.1 par défaut', Berlioz_Integrity::htaccess_risk("AddHandler application/x-httpd-ea-php81 .php .php8 .phtml\n") === null);
check('uploads protégés', Berlioz_Integrity::htaccess_risk("<Files *.php>\ndeny from all\n</Files>\n") === null);
check('robots indésirables bloqués', Berlioz_Integrity::htaccess_risk("RewriteCond %{HTTP_USER_AGENT} (Baiduspider|YandexBot) [NC]\nRewriteRule .* - [F,L]\n") === null);
check('images exécutées comme du PHP', Berlioz_Integrity::htaccess_risk("AddType application/x-httpd-php .gif\n") === 'php_handler');
check('SetHandler PHP sur tout le dossier', Berlioz_Integrity::htaccess_risk("SetHandler application/x-httpd-php\n") === 'php_handler');
check('auto_prepend_file', Berlioz_Integrity::htaccess_risk("php_value auto_prepend_file /tmp/.x.php\n") === 'auto_prepend');
check('page cachée servie à Google', Berlioz_Integrity::htaccess_risk("RewriteCond %{HTTP_USER_AGENT} googlebot [NC]\nRewriteRule ^(.*)$ wp-content/uploads/s.php?p=$1 [L]\n") === 'cloaking');

/* ---------------- Choix de la version du cœur ---------------- */

$offer = function ($v, $response = 'upgrade') {
    return (object) array('current' => $v, 'response' => $response, 'locale' => 'fr_FR');
};
$offers = array($offer('6.9.1'), $offer('6.8.3', 'autoupdate'), $offer('6.8.2', 'autoupdate'), $offer('6.8.1', 'latest'));
check('branche', Berlioz_Core_Upgrade::branch('6.8.1') === '6.8' && Berlioz_Core_Upgrade::branch('7.0') === '7.0');
check('strict : plus haute de la même branche', Berlioz_Core_Upgrade::pick_offer($offers, '6.8.1', '', false)->current === '6.8.3');
check('strict : version d\'une autre branche refusée', Berlioz_Core_Upgrade::pick_offer($offers, '6.8.1', '6.9.1', false) === null);
check('majeure admise', Berlioz_Core_Upgrade::pick_offer($offers, '6.8.1', '', true)->current === '6.9.1');
check('version exacte demandée', Berlioz_Core_Upgrade::pick_offer($offers, '6.8.1', '6.8.2', false)->current === '6.8.2');
check('version non proposée', Berlioz_Core_Upgrade::pick_offer($offers, '6.8.1', '6.8.9', true) === null);
check('déjà à jour dans la branche', Berlioz_Core_Upgrade::pick_offer(array($offer('6.9.1')), '6.8.3', '', false) === null);
check('jamais de retour en arrière', Berlioz_Core_Upgrade::pick_offer(array($offer('6.8.2')), '6.8.3', '6.8.2', true) === null);

berlioz_finish();
