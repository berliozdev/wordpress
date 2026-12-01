<?php
/**
 * Dump SQL de l'export : échappement de type mysqldump, découpage des
 * INSERT, pagination keyset/offset, tables recréées vides, et export complet
 * par étapes (membres gzip concaténés, échec d'upload rejoué, tmp perdu
 * reconstruit à l'identique, aucune ligne perdue ni doublée).
 * Exécution : php tests/test_dump_escaping.php
 */
require __DIR__ . '/bootstrap.php';
berlioz_require('util');
berlioz_require('db');
berlioz_require('api-client');
berlioz_require('exporter');

/* ---------------- Échappement ---------------- */

check('NULL non quoté', Berlioz_Exporter::sql_value(null) === 'NULL');
check('nombre quoté', Berlioz_Exporter::sql_value(42) === "'42'");
check('chaîne vide', Berlioz_Exporter::sql_value('') === "''");
check('apostrophe', Berlioz_Exporter::sql_value("L'été") === "'L\\'été'");
check('guillemet', Berlioz_Exporter::sql_value('a"b') === "'a\\\"b'");
check('antislash échappé en premier', Berlioz_Exporter::sql_value('a\\\'b') === "'a\\\\\\'b'");
check('octet nul', Berlioz_Exporter::sql_value("a\0b") === "'a\\0b'");
check('retours ligne / chariot (une instruction par ligne)', Berlioz_Exporter::sql_value("a\nb\rc") === "'a\\nb\\rc'");
check('ctrl-Z', Berlioz_Exporter::sql_value("a\x1ab") === "'a\\Zb'");
check('UTF-8 intact', Berlioz_Exporter::sql_value('🎻 é') === "'🎻 é'");
$binary = random_bytes(256);
$lit = Berlioz_Exporter::sql_value($binary);
$decoded = strtr(substr($lit, 1, -1), array('\\\\' => '\\', '\\0' => "\0", '\\n' => "\n", '\\r' => "\r", "\\'" => "'", '\\"' => '"', '\\Z' => "\x1a"));
check('binaire : aller-retour exact', $decoded === $binary);
check('aucun saut de ligne brut dans un littéral binaire', strpos($lit, "\n") === false && strpos($lit, "\r") === false);

/* ---------------- INSERT ---------------- */

$ins = Berlioz_Exporter::build_insert('wp_t', array(array('id' => '1', 'v' => "a'b"), array('id' => '2', 'v' => null)));
check('INSERT multi-lignes', $ins === "INSERT INTO `wp_t` (`id`, `v`) VALUES ('1','a\\'b'),('2',NULL);\n", $ins);
$big = array();
for ($i = 0; $i < 30; ++$i) {
    $big[] = array('id' => (string) $i, 'v' => str_repeat('x', 300000));
}
$ins = Berlioz_Exporter::build_insert('wp_t', $big);
$stmts = array_filter(explode("\n", $ins));
$maxLen = max(array_map('strlen', $stmts));
check('INSERT découpé sous le plafond de 4 Mo', count($stmts) > 1 && $maxLen <= Berlioz_Exporter::DB_INSERT_MAX_BYTES, count($stmts) . ' instructions, max ' . $maxLen);
check('INSERT découpé : toutes les lignes', substr_count($ins, "('") === 30);
$giant = Berlioz_Exporter::build_insert('wp_t', array(array('id' => '1', 'v' => str_repeat('y', 5000000))));
check('ligne géante seule = une instruction', substr_count($giant, 'INSERT INTO') === 1);

/* ---------------- Pagination ---------------- */

check('keyset entier', Berlioz_Exporter::batch_query('wp_posts', 'ID', 'int', 120, 500) === 'SELECT * FROM `wp_posts` WHERE `ID` > 120 ORDER BY `ID` ASC LIMIT 500');
check('keyset premier lot', Berlioz_Exporter::batch_query('wp_posts', 'ID', 'int', null, 500) === 'SELECT * FROM `wp_posts` ORDER BY `ID` ASC LIMIT 500');
check('keyset texte échappé', Berlioz_Exporter::batch_query('wp_t', 'k', 'str', "o'b", 10) === "SELECT * FROM `wp_t` WHERE `k` > 'o\\'b' ORDER BY `k` ASC LIMIT 10");
check('repli offset', Berlioz_Exporter::batch_query('wp_t', null, null, 1000, 200) === 'SELECT * FROM `wp_t` LIMIT 1000, 200');
check('types keyset', Berlioz_Exporter::keyset_type('BIGINT') === 'int' && Berlioz_Exporter::keyset_type('varchar') === 'str' && Berlioz_Exporter::keyset_type('datetime') === null);

/* ---------------- Tables recréées vides ---------------- */

$ex = Berlioz_Exporter::DEFAULT_DB_EXCLUDES;
check('table exclue sans la casse (wfhits)', Berlioz_Exporter::is_excluded_table('wfhits', $ex));
check('table exclue d\'un site de réseau (2_actionscheduler_logs)', Berlioz_Exporter::is_excluded_table('2_actionscheduler_logs', $ex));
check('table du cœur jamais exclue', !Berlioz_Exporter::is_excluded_table('options', $ex) && !Berlioz_Exporter::is_excluded_table('2_posts', $ex));

/* ---------------- Export complet par étapes ---------------- */

$db = new Berlioz_Fake_Db();
$posts = array();
for ($i = 1; $i <= 3000; ++$i) {
    $posts[] = array('ID' => (string) ($i * 2), 'post_content' => "Ligne $i\nL'été \"x\" \\ \0" . str_repeat('z', $i % 300), 'post_title' => null);
}
shuffle($posts);
$keys = array();
for ($i = 0; $i < 1500; ++$i) {
    $keys[] = array('k' => sprintf('k%05d', $i), 'v' => bin2hex(random_bytes(40)));
}
$keys[] = array('k' => "o'brien", 'v' => 'apostrophe dans la clé');
$comp = array();
for ($i = 0; $i < 900; ++$i) {
    $comp[] = array('a' => (string) intdiv($i, 10), 'b' => (string) ($i % 10), 'v' => 'c' . $i);
}
$db->tables = array(
    'wp_posts' => array('pk' => array('ID' => 'bigint'), 'rows' => $posts),
    'wp_strkey' => array('pk' => array('k' => 'varchar'), 'rows' => $keys),
    'wp_composite' => array('pk' => array('a' => 'int', 'b' => 'int'), 'rows' => $comp),
    'wp_wfHits' => array('pk' => array('id' => 'int'), 'rows' => array(array('id' => '1', 'ip' => 'x'))),
    'autre_table' => array('pk' => array(), 'rows' => array(array('x' => '1'))),
);
Berlioz_Db::set_instance($db);

$work = rtrim(ABSPATH, '/') . '/wp-content/uploads/berlioz-dev/k';
$exp = new Berlioz_Exporter(rtrim(ABSPATH, '/'), $work, null);
$exp->dbPartTargetCompressed = 60000;
$exp->dbPartMaxUncompressed = 400000;
$s3 = array();
$failNext = array(1 => true); // l'upload de la part 1 échoue une fois
$exp->uploader = function ($url, $file) use (&$s3, &$failNext) {
    $idx = (int) substr($url, strrpos($url, '/') + 1);
    if (!empty($failNext[$idx])) {
        unset($failNext[$idx]);

        return array('ok' => false, 'status' => 503, 'error' => 'simulé');
    }
    $s3[$idx] = file_get_contents($file);

    return array('ok' => true, 'status' => 200, 'error' => '');
};
// Comme la plateforme : à chaque appel, une liste d'URLs pour les parts à
// partir de part_index (liste consommée dans l'ordre au sein de l'appel).
$urlsFrom = function ($first) {
    $urls = array();
    for ($i = $first; $i < $first + 10; ++$i) {
        $urls[] = 'https://s3.test/' . $i;
    }

    return $urls;
};
$partIndex = 0;

$hints = array();
$result = null;
$rebuilt = false;
for ($n = 0; $n < 100; ++$n) {
    $result = $exp->step(array('export_kind' => 'db', 'snapshot_id' => 'snap_t', 'upload_urls' => $urlsFrom($partIndex), 'budget_seconds' => 5));
    if (!empty($result['done'])) {
        break;
    }
    $hints[] = $result['next_hint'];
    $partIndex = (int) $result['part_index'];
    if ($result['next_hint'] === 'retry_upload' && !$rebuilt) {
        // Le tmp de la part en attente disparaît (nettoyage hébergeur) : il
        // doit être reconstruit à l'identique depuis les membres journalisés.
        $state = json_decode(file_get_contents($work . '/exports/snap_t_db.json'), true);
        $pendingSha = $state['pending']['sha256'];
        unlink($state['pending']['file']);
        $rebuilt = true;
    }
}
check('export terminé', !empty($result['done']), json_encode($result));
check('échec d\'upload signalé retry_upload puis rejoué', in_array('retry_upload', $hints, true));
check('plusieurs parts', count($s3) >= 3, count($s3) . ' parts');
$manifest = $result['manifest'];
check('manifest : parts dans l\'ordre, sha256 conformes', array_map(function ($p) { return $p['index']; }, $manifest['parts']) === range(0, count($s3) - 1)
    && hash('sha256', $s3[1]) === $manifest['parts'][1]['sha256']);
check('part reconstruite identique après perte du tmp', isset($pendingSha) && $pendingSha === $manifest['parts'][1]['sha256']);
check('tables hors préfixe ignorées', !in_array('autre_table', array_map(function ($t) { return $t['name']; }, $manifest['tables']), true));
check('table exclue marquée structure seule', $manifest['structure_only_tables'] === array('wp_wfHits'));
check('appel suivant : manifest renvoyé à l\'identique', $exp->step(array('export_kind' => 'db', 'snapshot_id' => 'snap_t'))['manifest'] === $manifest);

// Décompression des parts (membres gzip concaténés) et contrôle des lignes.
$sql = '';
foreach ($s3 as $idx => $data) {
    $tmp = $work . '/check_' . $idx . '.gz';
    file_put_contents($tmp, $data);
    $part = implode('', gzfile($tmp));
    check('part ' . $idx . ' : en-tête et fin de dump', strpos($part, 'SET FOREIGN_KEY_CHECKS=0;') !== false && substr($part, -strlen(Berlioz_Exporter::DB_TRAILER_SQL)) === Berlioz_Exporter::DB_TRAILER_SQL);
    $sql .= $part;
}
$count = function ($table) use ($sql) {
    $n = 0;
    foreach (explode("\n", $sql) as $line) {
        if (strpos($line, 'INSERT INTO `' . $table . '`') === 0) {
            $n += preg_match_all("/\\),\\(/", $line) + 1;
        }
    }

    return $n;
};
check('wp_posts : chaque ligne une seule fois (keyset entier)', $count('wp_posts') === 3000, (string) $count('wp_posts'));
check('wp_strkey : chaque ligne une seule fois (keyset texte)', $count('wp_strkey') === 1501, (string) $count('wp_strkey'));
check('wp_composite : chaque ligne une seule fois (offset)', $count('wp_composite') === 900, (string) $count('wp_composite'));
check('wp_wfHits recréée vide', strpos($sql, 'CREATE TABLE `wp_wfHits`') !== false && $count('wp_wfHits') === 0);
check('une instruction par ligne (CREATE sur une ligne)', strpos($sql, "CREATE TABLE `wp_posts` (   x int )") !== false);
preg_match_all("/'(\\d+)','Ligne /", $sql, $ids);
check('aucun ID en double', count($ids[1]) === 3000 && count(array_unique($ids[1])) === 3000);
check('valeur échappée présente telle quelle', strpos($sql, "Ligne 7\\nL\\'été \\\"x\\\" \\\\ \\0") !== false);
check('rows du manifest = lignes dumpées', $manifest['tables'][0]['rows'] + $manifest['tables'][1]['rows'] + $manifest['tables'][2]['rows'] === 3000 + 1501 + 900);

// Validation des paramètres.
check('export_kind invalide -> 400', $exp->step(array('export_kind' => 'x', 'snapshot_id' => 'a'))['status'] === 400);
check('snapshot_id invalide -> 400', $exp->step(array('export_kind' => 'db', 'snapshot_id' => '../a'))['status'] === 400);
$r = $exp->step(array('export_kind' => 'db', 'snapshot_id' => 'snap_sans_url', 'budget_seconds' => 5));
check('sans URL d\'upload -> need_upload_urls', isset($r['next_hint']) && $r['next_hint'] === 'need_upload_urls', json_encode($r));

/* ---------------- Export du code (exclusions) ---------------- */

$root = rtrim(ABSPATH, '/');
@mkdir($root . '/wp-content/uploads/2026', 0755, true);
@mkdir($root . '/wp-content/backups-dup-lite', 0755, true);
@mkdir($root . '/wp-content/plugins/p/node_modules', 0755, true);
file_put_contents($root . '/wp-config.php', '<?php');
file_put_contents($root . '/wp-content/uploads/2026/photo.jpg', 'jpg');
file_put_contents($root . '/wp-content/backups-dup-lite/site.zip', 'zip');
file_put_contents($root . '/wp-content/plugins/p/p.php', '<?php');
file_put_contents($root . '/wp-content/plugins/p/node_modules/x.js', 'x');
file_put_contents($root . '/wp-content/debug.log', 'log');
$code = array();
$exp->uploader = function ($url, $file) use (&$code) {
    $zip = new ZipArchive();
    $zip->open($file);
    for ($i = 0; $i < $zip->numFiles; ++$i) {
        $code[] = $zip->getNameIndex($i);
    }
    $zip->close();

    return array('ok' => true, 'status' => 200, 'error' => '');
};
$r = $exp->step(array('export_kind' => 'code', 'snapshot_id' => 'snap_code', 'upload_urls' => array('https://s3.test/c0'), 'budget_seconds' => 5));
sort($code);
check('code : export terminé', !empty($r['done']));
check('code : médias, sauvegardes, node_modules, debug.log et données exclus', $code === array('wp-config.php', 'wp-content/plugins/p/p.php'), implode(', ', $code));

berlioz_finish();
