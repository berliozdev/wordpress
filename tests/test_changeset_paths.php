<?php
/**
 * Correctifs : validation des chemins (traversée, liens, fichiers protégés,
 * ../wp-config.php, dossier de contenu externe) et flot apply_changeset
 * (dérive, sauvegarde, retour arrière sur échec du health check, SQL).
 * Exécution : php tests/test_changeset_paths.php
 */
require __DIR__ . '/bootstrap.php';
berlioz_require('util');
berlioz_require('db');
berlioz_require('api-client');
berlioz_require('exporter');
berlioz_require('changeset-applier');

$root = rtrim(ABSPATH, '/');
mkdir($root . '/wp-content/plugins/demo', 0755, true);
mkdir($root . '/wp-content/uploads/berlioz-dev/abc', 0755, true);
mkdir($root . '/.git', 0755, true);
file_put_contents($root . '/wp-config.php', "<?php // config\n");
file_put_contents($root . '/index.php', "<?php // index\n");
file_put_contents($root . '/wp-content/plugins/demo/demo.php', "<?php // v1\n");
$outside = sys_get_temp_dir() . '/berlioz_outside_' . getmypid();
@mkdir($outside);
file_put_contents($outside . '/secret.txt', 'x');
symlink($outside, $root . '/wp-content/lien-dehors');
symlink($outside . '/secret.txt', $root . '/wp-content/fichier-lien.txt');

$v = function ($path, $allow = false, $content = null) use ($root) {
    return Berlioz_Changeset_Applier::validate_path($root, $path, $allow, $content, array('wp-content/uploads/berlioz-dev'));
};
$err = function ($path, $allow = false, $content = null) use ($v) {
    $r = $v($path, $allow, $content);

    return $r['ok'] ? 'ok' : $r['error'];
};

/* ---------------- Validation ---------------- */

check('chemin simple accepté', $err('wp-content/plugins/demo/demo.php') === 'ok');
check('nouveau fichier dans un nouveau dossier accepté', $err('wp-content/plugins/neuf/a/b.php') === 'ok');
check('chemin normalisé (doubles barres)', $v('wp-content//plugins/demo/demo.php')['rel'] === 'wp-content/plugins/demo/demo.php');
check('vide refusé', $err('') === 'empty_or_too_long');
check('octet nul refusé', $err("index.php\0.txt") === 'null_byte');
check('antislash refusé', $err('wp-content\\x.php') === 'backslash_forbidden');
check('absolu refusé', $err('/etc/passwd') === 'absolute_path_forbidden');
check('lecteur Windows refusé', $err('C:/x.php') === 'absolute_path_forbidden');
check('barre finale refusée', $err('wp-content/') === 'trailing_slash');
check('.. refusé', $err('wp-content/../../etc/passwd') === 'path_traversal');
check('. refusé', $err('./index.php') === 'path_traversal');
check('.git refusé', $err('.git/config') === 'forbidden_path');
check('.git en profondeur refusé', $err('wp-content/plugins/demo/.git/HEAD') === 'forbidden_path');
check('données du connecteur refusées', $err('wp-content/uploads/berlioz-dev/abc/x.json') === 'forbidden_path');
check('wp-config.php protégé', $err('wp-config.php') === 'protected_file');
check('wp-config.php admis avec allow_parameters', $err('wp-config.php', true) === 'ok');
check('../wp-config.php protégé sans allow_parameters', $err('../wp-config.php') === 'protected_file');
check('../wp-config.php refusé quand la config est dans ABSPATH', $err('../wp-config.php', true) === 'path_traversal');
check('lien symbolique vers l\'extérieur refusé (dossier)', $err('wp-content/lien-dehors/secret.txt') === 'outside_root');
check('cible lien symbolique refusée', $err('wp-content/fichier-lien.txt') === 'symlink_target');
check('trop long refusé', $err(str_repeat('a/', 2049) . 'x') === 'empty_or_too_long');

// wp-config.php un niveau au-dessus (emplacement admis par WordPress).
$parentRoot = sys_get_temp_dir() . '/berlioz_parent_' . getmypid();
mkdir($parentRoot . '/public', 0755, true);
file_put_contents($parentRoot . '/wp-config.php', "<?php // au-dessus\n");
$pv = Berlioz_Changeset_Applier::validate_path($parentRoot . '/public', '../wp-config.php', true);
check('../wp-config.php admis quand WordPress l\'utilise', $pv['ok'] && $pv['path'] === realpath($parentRoot) . '/wp-config.php', json_encode($pv));
file_put_contents($parentRoot . '/wp-settings.php', '<?php');
$pv = Berlioz_Changeset_Applier::validate_path($parentRoot . '/public', '../wp-config.php', true);
check('../wp-config.php refusé si le parent est une autre installation', !$pv['ok']);

// Dossier de contenu externe (Bedrock) : wp-content/… -> WP_CONTENT_DIR.
$bedrock = sys_get_temp_dir() . '/berlioz_bedrock_' . getmypid();
mkdir($bedrock . '/web/wp', 0755, true);
mkdir($bedrock . '/web/app/plugins/x', 0755, true);
file_put_contents($bedrock . '/web/app/plugins/x/x.php', '<?php');
$bv = Berlioz_Changeset_Applier::validate_path($bedrock . '/web/wp', 'wp-content/plugins/x/x.php', false, $bedrock . '/web/app');
check('contenu externe : chemin résolu dans WP_CONTENT_DIR', $bv['ok'] && $bv['path'] === realpath($bedrock . '/web/app') . '/plugins/x/x.php', json_encode($bv));
$bv = Berlioz_Changeset_Applier::validate_path($bedrock . '/web/wp', 'wp-content/../../x.php', false, $bedrock . '/web/app');
check('contenu externe : traversée refusée', !$bv['ok']);

/* ---------------- patch_block ---------------- */

$wpHtaccess = "# BEGIN WordPress\nRewriteEngine On\n# END WordPress\n";
$patched = Berlioz_Changeset_Applier::patch_block($wpHtaccess, "Header set X-A 1");
check('patch_block : bloc inséré en tête', strpos($patched, "# BEGIN Berlioz\nHeader set X-A 1\n# END Berlioz\n\n# BEGIN WordPress") === 0);
$again = Berlioz_Changeset_Applier::patch_block($patched, "Header set X-A 2");
check('patch_block : remplacé sur place (idempotent)', substr_count($again, '# BEGIN Berlioz') === 1 && strpos($again, 'X-A 2') !== false && strpos($again, '# BEGIN WordPress') !== false);
check('patch_block : bloc IP non confondu', strpos(Berlioz_Changeset_Applier::patch_block("# BEGIN Berlioz IP\nx\n# END Berlioz IP\n", 'y'), "# BEGIN Berlioz IP") !== false);

/* ---------------- apply_changeset ---------------- */

$db = new Berlioz_Fake_Db();
$db->tables['wp_options'] = array('pk' => array('option_id' => 'bigint'), 'rows' => array(
    array('option_id' => '1', 'option_name' => 'blogname', 'option_value' => "Site d'origine"),
));
Berlioz_Db::set_instance($db);

$backups = $root . '/wp-content/uploads/berlioz-dev/abc/backups';
$health = array('ok' => true);
$applier = new Berlioz_Changeset_Applier($root, $backups, null, array('wp-content/uploads/berlioz-dev'));
$applier->healthCheck = function () use (&$health) {
    return $health;
};
$cleared = 0;
$applier->cacheClearer = function () use (&$cleared) {
    ++$cleared;
};

$demo = $root . '/wp-content/plugins/demo/demo.php';
$sha = hash_file('sha256', $demo);

$r = $applier->apply(array('changeset_id' => 'cs1', 'files' => array(
    array('path' => 'wp-content/plugins/demo/demo.php', 'action' => 'replace', 'sha256_before' => str_repeat('0', 64), 'content_b64' => base64_encode('x')),
)));
check('dérive -> 409 drift_detected', $r['status'] === 409 && $r['error'] === 'drift_detected' && $r['files'][0]['actual_sha256'] === $sha);
check('dérive : rien d\'écrit', file_get_contents($demo) === "<?php // v1\n");

$r = $applier->apply(array('changeset_id' => 'cs2', 'files' => array(
    array('path' => 'index.php', 'action' => 'create', 'content_b64' => base64_encode('x')),
)));
check('create sur fichier existant -> 409', $r['status'] === 409 && $r['files'][0]['error'] === 'file_already_exists');

$r = $applier->apply(array('changeset_id' => '../evil', 'files' => array()));
check('identifiant de changeset invalide -> 400', $r['status'] === 400 && $r['error'] === 'invalid_changeset_id');

$r = $applier->apply(array('changeset_id' => 'cs3', 'files' => array(
    array('path' => 'wp-content/plugins/demo/demo.php', 'action' => 'replace', 'sha256_before' => $sha, 'content_b64' => '%%%'),
)));
check('base64 invalide -> 400 avant toute écriture', $r['status'] === 400 && $r['error'] === 'invalid_base64' && file_get_contents($demo) === "<?php // v1\n");

// Application réussie : remplacement + création + SQL.
$r = $applier->apply(array(
    'changeset_id' => 'cs4',
    'files' => array(
        array('path' => 'wp-content/plugins/demo/demo.php', 'action' => 'replace', 'sha256_before' => strtoupper($sha), 'content_b64' => base64_encode("<?php // v2\n")),
        array('path' => 'wp-content/plugins/demo/inc/nouveau.php', 'action' => 'create', 'content_b64' => base64_encode("<?php // neuf\n")),
    ),
    'sql' => array("UPDATE `wp_options` SET option_value='Corrigé' WHERE option_name='blogname'"),
));
check('application réussie', $r['ok'] === true && $r['status'] === 200 && $r['applied'] === array('files' => 2, 'sql' => 1), json_encode($r));
check('fichier remplacé', file_get_contents($demo) === "<?php // v2\n");
check('fichier créé', is_file($root . '/wp-content/plugins/demo/inc/nouveau.php'));
check('sauvegarde des fichiers', is_file($backups . '/cs4/files/wp-content/plugins/demo/demo.php'));
check('sauvegarde de la table touchée par le SQL', count(glob($backups . '/cs4/db/*_wp_options.sql')) === 1);
check('caches vidés', $cleared >= 1);
check('aucun .berlioz.tmp résiduel', glob($root . '/wp-content/plugins/demo/*.berlioz.tmp') === array());

// Retour arrière à la demande : fichiers + rejeu du dump de table.
$db->executed = array();
$r = $applier->rollback('cs4');
check('rollback : fichier restauré', $r['ok'] && file_get_contents($demo) === "<?php // v1\n");
check('rollback : fichier créé supprimé', !is_file($root . '/wp-content/plugins/demo/inc/nouveau.php') && $r['files_deleted'] === 1);
$replayed = implode("\n", $db->executed);
check('rollback : dump rejoué (DROP, CREATE, INSERT échappé)', strpos($replayed, 'DROP TABLE IF EXISTS `wp_options`') !== false
    && strpos($replayed, "INSERT INTO `wp_options`") !== false && strpos($replayed, "'Site d\\'origine'") !== false, $replayed);
check('rollback inconnu -> 404', $applier->rollback('inconnu')['status'] === 404);

// Échec du health check -> retour arrière automatique.
$health = array('ok' => false, 'results' => array(array('status' => 500)));
$sha1 = hash_file('sha256', $demo);
$r = $applier->apply(array('changeset_id' => 'cs5', 'files' => array(
    array('path' => 'wp-content/plugins/demo/demo.php', 'action' => 'replace', 'sha256_before' => $sha1, 'content_b64' => base64_encode("<?php fatal();\n")),
    array('path' => 'wp-content/plugins/demo/autre.php', 'action' => 'create', 'content_b64' => base64_encode('x')),
)));
check('health KO -> 500 rolled_back', $r['status'] === 500 && $r['error'] === 'health_check_failed' && $r['rolled_back'] === true);
check('health KO -> fichiers d\'origine', file_get_contents($demo) === "<?php // v1\n" && !is_file($root . '/wp-content/plugins/demo/autre.php'));
$health = array('ok' => true);

// Échec SQL -> fichiers et tables restaurés.
$db->onExecute = function ($sql) {
    if (strpos($sql, 'CASSE') !== false) {
        throw new RuntimeException('SQL : syntaxe');
    }

    return true;
};
$r = $applier->apply(array(
    'changeset_id' => 'cs6',
    'files' => array(array('path' => 'wp-content/plugins/demo/demo.php', 'action' => 'replace', 'sha256_before' => $sha1, 'content_b64' => base64_encode('v3'))),
    'sql' => array("UPDATE wp_options SET option_value='a'", 'CASSE'),
));
check('SQL en échec -> sql_failed, index de l\'instruction', $r['error'] === 'sql_failed' && $r['statement_index'] === 1 && $r['rolled_back'] === true);
check('SQL en échec -> fichier restauré', file_get_contents($demo) === "<?php // v1\n");
$db->onExecute = null;

// Suppression d'un fichier et restauration.
$r = $applier->apply(array('changeset_id' => 'cs7', 'files' => array(
    array('path' => 'index.php', 'action' => 'delete', 'sha256_before' => hash_file('sha256', $root . '/index.php')),
)));
check('delete appliqué', $r['ok'] && !is_file($root . '/index.php'));
$applier->rollback('cs7');
check('delete annulé', is_file($root . '/index.php'));

// file_hashes
$fh = $applier->file_hashes(array('index.php', 'wp-config.php', 'absent.php', '../x'));
check('file_hashes', $fh['files'][0]['sha256'] === hash_file('sha256', $root . '/index.php')
    && $fh['files'][1]['error'] === 'protected_file' && $fh['files'][2]['exists'] === false && $fh['files'][3]['error'] === 'path_traversal');
check('file_hashes : plus de 100 chemins refusés', $applier->file_hashes(array_fill(0, 101, 'a'))['status'] === 400);

// Tables extraites des instructions SQL.
check('extract_tables', Berlioz_Changeset_Applier::extract_tables(array(
    "UPDATE `wp_options` SET a=1", 'INSERT IGNORE INTO wp_postmeta VALUES (1)', 'DELETE FROM wp_2_posts WHERE 1', 'ALTER TABLE wp_users ADD x int',
)) === array('wp_options', 'wp_postmeta', 'wp_2_posts', 'wp_users'));

exec('rm -rf ' . escapeshellarg($outside) . ' ' . escapeshellarg($parentRoot) . ' ' . escapeshellarg($bedrock));
berlioz_finish();
