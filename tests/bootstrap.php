<?php
/**
 * Amorce commune des tests autonomes (aucune dépendance WordPress) :
 * racine temporaire tenant lieu de ABSPATH, fonction check(), base simulée.
 *
 * Chaque test s'exécute seul : php tests/test_xxx.php (ou tests/run.sh).
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

$GLOBALS['berlioz_test_root'] = sys_get_temp_dir() . '/berlioz_wp_test_' . getmypid() . '_' . bin2hex(random_bytes(3));
mkdir($GLOBALS['berlioz_test_root'] . '/wp-content', 0755, true);
define('ABSPATH', $GLOBALS['berlioz_test_root'] . '/');
if (!defined('WP_CONTENT_DIR')) {
    define('WP_CONTENT_DIR', $GLOBALS['berlioz_test_root'] . '/wp-content');
}
define('BERLIOZ_DEV_VERSION', '1.0.0');

$GLOBALS['berlioz_failures'] = 0;

function check($name, $ok, $detail = '')
{
    if ($ok) {
        echo "ok: {$name}\n";
    } else {
        ++$GLOBALS['berlioz_failures'];
        echo "ÉCHEC: {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function berlioz_require($class)
{
    require_once __DIR__ . '/../berlioz-dev/includes/class-berlioz-' . $class . '.php';
}

function berlioz_finish()
{
    exec('rm -rf ' . escapeshellarg($GLOBALS['berlioz_test_root']));
    $f = $GLOBALS['berlioz_failures'];
    echo $f === 0 ? "\nTous les tests passent.\n" : "\n{$f} échec(s).\n";
    exit($f === 0 ? 0 : 1);
}

/**
 * Base simulée : tables en mémoire, interprète les requêtes de l'export et
 * des correctifs (SHOW TABLES, information_schema, SHOW CREATE TABLE,
 * SELECT par lots keyset/offset, UPDATE simples, rejeu de dump).
 */
class Berlioz_Fake_Db
{
    public $tables = array();
    public $queries = array();
    public $executed = array();
    public $prefix = 'wp_';
    /** @var callable|null fonction (sql) => bool, pour execute() */
    public $onExecute = null;

    public function prefix()
    {
        return $this->prefix;
    }

    public function charset()
    {
        return 'utf8mb4';
    }

    public function getValue($sql)
    {
        $rows = $this->executeS($sql);

        return $rows ? reset($rows[0]) : null;
    }

    public function execute($sql)
    {
        $this->executed[] = $sql;
        if ($this->onExecute !== null) {
            return call_user_func($this->onExecute, $sql, $this);
        }

        return true;
    }

    public function executeS($sql)
    {
        $this->queries[] = $sql;
        if ($sql === 'SHOW TABLES') {
            $out = array();
            foreach (array_keys($this->tables) as $name) {
                $out[] = array('Tables_in_db' => $name);
            }

            return $out;
        }
        if (preg_match("/^SHOW TABLES LIKE '(.+)'$/", $sql, $m)) {
            $name = str_replace('\\_', '_', $m[1]);

            return isset($this->tables[$name]) ? array(array('t' => $name)) : array();
        }
        if (strpos($sql, 'information_schema.TABLES') !== false) {
            $out = array();
            foreach ($this->tables as $name => $t) {
                $out[] = array('t' => $name, 'r' => count($t['rows']), 's' => 1000);
            }

            return $out;
        }
        if (strpos($sql, 'information_schema.COLUMNS') !== false) {
            $out = array();
            foreach ($this->tables as $name => $t) {
                foreach ($t['pk'] as $col => $type) {
                    $out[] = array('t' => $name, 'c' => $col, 'd' => $type);
                }
            }

            return $out;
        }
        if (preg_match('/^SHOW CREATE TABLE `([^`]+)`/', $sql, $m)) {
            return array(array('Table' => $m[1], 'Create Table' => "CREATE TABLE `" . $m[1] . "` (\n  x int\n)"));
        }
        if (!preg_match('/^SELECT \* FROM `([^`]+)`(.*)$/', $sql, $m)) {
            throw new RuntimeException('requête inattendue : ' . $sql);
        }
        $rows = $this->tables[$m[1]]['rows'];
        $rest = $m[2];
        if (preg_match("/^ WHERE `([^`]+)` > (?:'((?:[^'\\\\]|\\\\.)*)'|(-?\\d+)) ORDER BY `[^`]+` ASC LIMIT (\\d+)$/", $rest, $k)) {
            $col = $k[1];
            $bound = ($k[2] !== '') ? stripslashes($k[2]) : (int) $k[3];
            $rows = array_values(array_filter($rows, function ($r) use ($col, $bound) {
                return is_int($bound) ? (int) $r[$col] > $bound : strcmp((string) $r[$col], $bound) > 0;
            }));

            return array_slice(self::sorted($rows, $col), 0, (int) $k[4]);
        }
        if (preg_match('/^ ORDER BY `([^`]+)` ASC LIMIT (\d+)$/', $rest, $k)) {
            return array_slice(self::sorted($rows, $k[1]), 0, (int) $k[2]);
        }
        if (preg_match('/^ LIMIT (\d+), (\d+)$/', $rest, $k)) {
            return array_slice($rows, (int) $k[1], (int) $k[2]);
        }
        throw new RuntimeException('requête inattendue : ' . $sql);
    }

    private static function sorted(array $rows, $col)
    {
        usort($rows, function ($a, $b) use ($col) {
            return is_numeric($a[$col]) && is_numeric($b[$col]) ? (int) $a[$col] - (int) $b[$col] : strcmp((string) $a[$col], (string) $b[$col]);
        });

        return $rows;
    }
}
