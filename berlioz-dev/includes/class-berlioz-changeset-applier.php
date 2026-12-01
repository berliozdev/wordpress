<?php
/**
 * Berlioz Dev — application de correctifs signés avec sauvegarde et retour
 * arrière. Reprise de BerliozChangesetApplier (module PrestaShop).
 *
 * Flot apply_changeset :
 *  1. validation stricte des chemins (realpath dans ABSPATH — ou dans
 *     WP_CONTENT_DIR externe pour « wp-content/… » —, pas de traversée,
 *     fichiers sensibles interdits sauf allow_parameters) ;
 *  2. vérification du sha256_before de CHAQUE fichier (dérive -> 409), sauf
 *     patch_block (bloc à marqueurs idempotent) ;
 *  3. contenus récupérés avant toute écriture ;
 *  4. sauvegarde des fichiers touchés + dump des tables touchées par le SQL ;
 *  5. application atomique (.tmp puis rename) ;
 *  6. SQL, vidage des caches, health check ;
 *  7. retour arrière automatique en cas d'échec.
 *
 * Conserve les 5 dernières sauvegardes.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Changeset_Applier
{
    const KEEP_BACKUPS = 5;

    /** Marqueurs du bloc géré par Berlioz (patch_block), identiques au module PrestaShop. */
    const BLOCK_BEGIN = '# BEGIN Berlioz';
    const BLOCK_END = '# END Berlioz';

    /** Fichiers sensibles interdits sauf allow_parameters=true. */
    const PROTECTED_FILES = array('wp-config.php');

    /** wp-config.php un niveau au-dessus de ABSPATH (emplacement admis par WordPress). */
    const PARENT_CONFIG = '../wp-config.php';

    /** Préfixes toujours interdits. */
    const FORBIDDEN_PREFIXES = array('.git', 'wp-content/uploads/berlioz-dev');

    const FILE_HASHES_MAX_PATHS = 100;

    /** @var string */
    private $rootDir;

    /** @var string */
    private $backupRoot;

    /** @var string|null */
    private $contentDir;

    /** @var string[] préfixes interdits supplémentaires (dossier de données réel) */
    private $extraForbidden;

    /** @var callable health check () => {ok, ...} */
    public $healthCheck = array('Berlioz_Health_Check', 'run');

    /** @var callable vidage des caches */
    public $cacheClearer = array('Berlioz_Cache', 'clear_all');

    public function __construct($rootDir = null, $backupRoot = null, $contentDir = false, array $extraForbidden = null)
    {
        $this->rootDir = rtrim($rootDir !== null ? $rootDir : Berlioz_Util::root(), '/');
        $this->backupRoot = rtrim($backupRoot !== null ? $backupRoot : Berlioz_Util::data_dir('backups'), '/');
        $this->contentDir = ($contentDir === false) ? Berlioz_Util::external_content_dir() : $contentDir;
        $this->extraForbidden = ($extraForbidden !== null) ? $extraForbidden : array(Berlioz_Util::data_dir_rel());
    }

    /**
     * Valide un chemin relatif fourni par la plateforme (méthode pure).
     *
     * @param string|null $contentDir WP_CONTENT_DIR hors ABSPATH : les
     *        chemins « wp-content/… » y sont résolus
     *
     * @return array{ok: bool, path: ?string, rel: ?string, error: ?string}
     */
    public static function validate_path($rootDir, $relPath, $allowParameters = false, $contentDir = null, array $extraForbidden = array())
    {
        $fail = static function ($error) {
            return array('ok' => false, 'path' => null, 'rel' => null, 'error' => $error);
        };
        $relPath = (string) $relPath;

        if ($relPath === '' || strlen($relPath) > 4096) {
            return $fail('empty_or_too_long');
        }
        if (strpos($relPath, "\0") !== false) {
            return $fail('null_byte');
        }
        if (strpos($relPath, '\\') !== false) {
            return $fail('backslash_forbidden');
        }
        if ($relPath[0] === '/' || preg_match('/^[A-Za-z]:/', $relPath)) {
            return $fail('absolute_path_forbidden');
        }
        if (substr($relPath, -1) === '/') {
            return $fail('trailing_slash');
        }

        // Seule traversée admise : ../wp-config.php, l'emplacement alternatif
        // de la configuration prévu par WordPress, et seulement s'il est
        // réellement utilisé (pas de wp-config.php dans ABSPATH).
        if ($relPath === self::PARENT_CONFIG) {
            if (!$allowParameters) {
                return $fail('protected_file');
            }
            $rootReal = realpath($rootDir);
            if ($rootReal === false) {
                return $fail('root_not_found');
            }
            $parent = dirname($rootReal);
            if (is_file($rootReal . '/wp-config.php') || !is_file($parent . '/wp-config.php')
                || is_file($parent . '/wp-settings.php') || is_link($parent . '/wp-config.php')) {
                return $fail('path_traversal');
            }

            return array('ok' => true, 'path' => $parent . '/wp-config.php', 'rel' => self::PARENT_CONFIG, 'error' => null);
        }

        $segments = array();
        foreach (explode('/', $relPath) as $segment) {
            if ($segment === '') {
                continue;
            }
            if ($segment === '.' || $segment === '..') {
                return $fail('path_traversal');
            }
            $segments[] = $segment;
        }
        if ($segments === array()) {
            return $fail('empty_path');
        }
        $normalized = implode('/', $segments);

        foreach (array_merge(self::FORBIDDEN_PREFIXES, $extraForbidden) as $prefix) {
            $prefix = trim((string) $prefix, '/');
            if ($prefix !== '' && ($normalized === $prefix || strpos($normalized, $prefix . '/') === 0)) {
                return $fail('forbidden_path');
            }
        }
        if (in_array('.git', $segments, true)) {
            return $fail('forbidden_path');
        }
        if (!$allowParameters && in_array($normalized, self::PROTECTED_FILES, true)) {
            return $fail('protected_file');
        }

        // Dossier de contenu externe (Bedrock) : « wp-content/x » -> WP_CONTENT_DIR/x.
        $base = $rootDir;
        $inner = $normalized;
        if ($contentDir !== null && strpos($normalized, 'wp-content/') === 0) {
            $base = $contentDir;
            $inner = substr($normalized, strlen('wp-content/'));
        }

        $baseReal = realpath($base);
        if ($baseReal === false) {
            return $fail('root_not_found');
        }
        $baseReal = rtrim($baseReal, '/');
        $candidate = $baseReal . '/' . $inner;

        // Garde anti-lien : l'ancêtre existant le plus profond doit résoudre
        // dans la racine, et la cible ne doit pas être un lien symbolique.
        $probe = dirname($candidate);
        while (!file_exists($probe)) {
            $parent = dirname($probe);
            if ($parent === $probe) {
                break;
            }
            $probe = $parent;
        }
        $probeReal = realpath($probe);
        if ($probeReal === false) {
            return $fail('unresolvable_parent');
        }
        $probeReal = rtrim($probeReal, '/');
        if ($probeReal !== $baseReal && strpos($probeReal . '/', $baseReal . '/') !== 0) {
            return $fail('outside_root');
        }
        if (is_link($candidate)) {
            return $fail('symlink_target');
        }
        if (file_exists($candidate)) {
            $candidateReal = realpath($candidate);
            if ($candidateReal === false
                || ($candidateReal !== $baseReal && strpos($candidateReal . '/', $baseReal . '/') !== 0)) {
                return $fail('outside_root');
            }
        }

        return array('ok' => true, 'path' => $candidate, 'rel' => $normalized, 'error' => null);
    }

    private function validate($relPath, $allowParameters = false)
    {
        return self::validate_path($this->rootDir, $relPath, $allowParameters, $this->contentDir, $this->extraForbidden);
    }

    /**
     * sha256 de fichiers du site (action file_hashes, lecture seule).
     */
    public function file_hashes(array $paths)
    {
        if ($paths === array() || count($paths) > self::FILE_HASHES_MAX_PATHS) {
            return array('ok' => false, 'status' => 400, 'error' => 'invalid_paths');
        }
        $files = array();
        foreach ($paths as $path) {
            $path = (string) $path;
            $validated = $this->validate($path);
            if (!$validated['ok']) {
                $files[] = array('path' => $path, 'error' => $validated['error']);
                continue;
            }
            if (!is_file($validated['path'])) {
                $files[] = array('path' => $validated['rel'], 'exists' => false);
                continue;
            }
            $files[] = array(
                'path' => $validated['rel'],
                'exists' => true,
                'sha256' => hash_file('sha256', $validated['path']),
            );
        }

        return array('ok' => true, 'status' => 200, 'files' => $files);
    }

    /**
     * Pose le bloc Berlioz sur un contenu (méthode pure) : remplacé sur place
     * s'il existe, sinon inséré en tête (avant le bloc « # BEGIN WordPress »,
     * que WordPress régénère sans toucher au reste du fichier).
     */
    public static function patch_block($current, $blockInner)
    {
        $blockInner = trim((string) $blockInner, "\r\n");
        $block = self::BLOCK_BEGIN . "\n"
            . ($blockInner === '' ? '' : $blockInner . "\n")
            . self::BLOCK_END . "\n";
        $pattern = '/^[ \t]*' . preg_quote(self::BLOCK_BEGIN, '/')
            . '[ \t]*\r?$.*?^[ \t]*' . preg_quote(self::BLOCK_END, '/')
            . '[ \t]*\r?\n?/ms';
        if (preg_match($pattern, $current)) {
            return (string) preg_replace($pattern, $block, $current, 1);
        }
        if ($current === '') {
            return $block;
        }

        return $block . "\n" . $current;
    }

    /**
     * Applique un changeset :
     * {changeset_id, files: [{path, action, sha256_before, content_b64|download_url|block_b64}],
     *  sql: [...], clear_cache: bool, allow_parameters: bool}
     *
     * @return array réponse avec clé 'status' (code HTTP)
     */
    public function apply(array $changeset)
    {
        $id = Berlioz_Util::sanitize_id(isset($changeset['changeset_id']) ? (string) $changeset['changeset_id'] : '');
        if ($id === '') {
            return array('ok' => false, 'status' => 400, 'error' => 'invalid_changeset_id');
        }
        $files = isset($changeset['files']) ? $changeset['files'] : array();
        $sql = isset($changeset['sql']) ? $changeset['sql'] : array();
        if (!is_array($files) || !is_array($sql) || ($files === array() && $sql === array())) {
            return array('ok' => false, 'status' => 400, 'error' => 'empty_changeset');
        }
        $allowParameters = !empty($changeset['allow_parameters']);

        // 1. Chemins et actions.
        $ops = array();
        $errors = array();
        foreach ($files as $file) {
            $path = isset($file['path']) ? (string) $file['path'] : '';
            $action = isset($file['action']) ? (string) $file['action'] : '';
            if (!in_array($action, array('replace', 'create', 'delete', 'patch_block'), true)) {
                $errors[] = array('path' => $path, 'error' => 'invalid_action');
                continue;
            }
            $validated = $this->validate($path, $allowParameters);
            if (!$validated['ok']) {
                $errors[] = array('path' => $path, 'error' => $validated['error']);
                continue;
            }
            $ops[] = array(
                'rel' => $validated['rel'],
                'abs' => $validated['path'],
                'action' => $action,
                'sha256_before' => isset($file['sha256_before']) ? (string) $file['sha256_before'] : null,
                'content_b64' => isset($file['content_b64']) ? (string) $file['content_b64'] : null,
                'block_b64' => isset($file['block_b64']) ? (string) $file['block_b64'] : null,
                'download_url' => isset($file['download_url']) ? (string) $file['download_url'] : null,
                'content' => null,
            );
        }
        if ($errors !== array()) {
            return array('ok' => false, 'status' => 400, 'error' => 'invalid_files', 'files' => $errors);
        }

        // 2. Dérive.
        $drift = array();
        foreach ($ops as $op) {
            if ($op['action'] === 'patch_block') {
                continue;
            }
            if ($op['action'] === 'create') {
                if (file_exists($op['abs'])) {
                    $drift[] = array('path' => $op['rel'], 'error' => 'file_already_exists');
                }
                continue;
            }
            if (!is_file($op['abs'])) {
                $drift[] = array('path' => $op['rel'], 'error' => 'file_missing');
                continue;
            }
            $actual = hash_file('sha256', $op['abs']);
            if ($op['sha256_before'] === null || !hash_equals(strtolower((string) $op['sha256_before']), (string) $actual)) {
                $drift[] = array('path' => $op['rel'], 'error' => 'hash_mismatch', 'actual_sha256' => $actual);
            }
        }
        if ($drift !== array()) {
            return array('ok' => false, 'status' => 409, 'error' => 'drift_detected', 'files' => $drift);
        }

        // 3. Contenus récupérés AVANT toute modification.
        foreach ($ops as &$op) {
            if ($op['action'] === 'delete') {
                continue;
            }
            if ($op['action'] === 'patch_block') {
                if ($op['block_b64'] === null) {
                    return array('ok' => false, 'status' => 400, 'error' => 'missing_block', 'path' => $op['rel']);
                }
                $block = base64_decode($op['block_b64'], true);
                if ($block === false) {
                    return array('ok' => false, 'status' => 400, 'error' => 'invalid_base64', 'path' => $op['rel']);
                }
                $op['content'] = $block;
                continue;
            }
            if ($op['content_b64'] !== null) {
                $content = base64_decode($op['content_b64'], true);
                if ($content === false) {
                    return array('ok' => false, 'status' => 400, 'error' => 'invalid_base64', 'path' => $op['rel']);
                }
                $op['content'] = $content;
            } elseif ($op['download_url'] !== null) {
                $content = Berlioz_Api_Client::download($op['download_url']);
                if ($content === false) {
                    return array('ok' => false, 'status' => 502, 'error' => 'download_failed', 'path' => $op['rel']);
                }
                $op['content'] = $content;
            } else {
                return array('ok' => false, 'status' => 400, 'error' => 'missing_content', 'path' => $op['rel']);
            }
        }
        unset($op);

        // 4. Sauvegarde.
        $backupDir = $this->backupRoot . '/' . $id;
        if (is_dir($backupDir)) {
            Berlioz_Util::rrmdir($backupDir); // ré-application après retour arrière
        }
        $manifest = array('changeset_id' => $id, 'created_at' => date('c'), 'files' => array(), 'sql_tables' => array());
        try {
            @mkdir($backupDir . '/files', 0755, true);
            @mkdir($backupDir . '/db', 0755, true);
            Berlioz_Util::protect_dir($this->backupRoot);
            foreach ($ops as $op) {
                $existed = is_file($op['abs']);
                if ($existed) {
                    $dest = $backupDir . '/files/' . self::backup_name($op['rel']);
                    @mkdir(dirname($dest), 0755, true);
                    if (!copy($op['abs'], $dest)) {
                        throw new RuntimeException('backup copy failed: ' . $op['rel']);
                    }
                }
                $manifest['files'][] = array(
                    'path' => $op['rel'],
                    'existed' => $existed,
                    'sha256' => $existed ? hash_file('sha256', $op['abs']) : null,
                    'action' => $op['action'],
                );
            }
            foreach (self::extract_tables($sql) as $n => $table) {
                $this->dump_table_to_file($table, $backupDir . '/db/' . sprintf('%02d', $n) . '_' . $table . '.sql');
                $manifest['sql_tables'][] = $table;
            }
            file_put_contents($backupDir . '/manifest.json', json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        } catch (Throwable $e) {
            Berlioz_Util::rrmdir($backupDir);

            return array('ok' => false, 'status' => 500, 'error' => 'backup_failed', 'message' => $e->getMessage());
        }

        // 5. Application atomique.
        $filesApplied = 0;
        try {
            foreach ($ops as $op) {
                if ($op['action'] === 'delete') {
                    if (is_file($op['abs']) && !unlink($op['abs'])) {
                        throw new RuntimeException('unlink failed: ' . $op['rel']);
                    }
                } else {
                    $content = $op['content'];
                    if ($op['action'] === 'patch_block') {
                        $current = is_file($op['abs']) ? (string) file_get_contents($op['abs']) : '';
                        $content = self::patch_block($current, $content);
                    }
                    $dir = dirname($op['abs']);
                    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
                        throw new RuntimeException('mkdir failed: ' . $op['rel']);
                    }
                    $tmp = $op['abs'] . '.berlioz.tmp';
                    if (file_put_contents($tmp, $content, LOCK_EX) === false) {
                        throw new RuntimeException('write failed: ' . $op['rel']);
                    }
                    if (is_file($op['abs'])) {
                        $perms = @fileperms($op['abs']);
                        if ($perms !== false) {
                            @chmod($tmp, $perms & 0777);
                        }
                    }
                    if (!rename($tmp, $op['abs'])) {
                        @unlink($tmp);
                        throw new RuntimeException('rename failed: ' . $op['rel']);
                    }
                    Berlioz_Util::opcache_reset($op['abs']);
                }
                ++$filesApplied;
            }
        } catch (Throwable $e) {
            $this->restore_files($backupDir, $manifest);

            return array('ok' => false, 'status' => 500, 'error' => 'apply_failed', 'message' => $e->getMessage(), 'rolled_back' => true);
        }

        // 6. SQL.
        $sqlApplied = 0;
        foreach ($sql as $statement) {
            $statement = trim((string) $statement);
            if ($statement === '') {
                continue;
            }
            try {
                Berlioz_Db::instance()->execute($statement);
                ++$sqlApplied;
            } catch (Throwable $e) {
                $this->restore_files($backupDir, $manifest);
                $this->restore_db($backupDir);
                $this->clear_caches();

                return array(
                    'ok' => false,
                    'status' => 500,
                    'error' => 'sql_failed',
                    'statement_index' => $sqlApplied,
                    'message' => $e->getMessage(),
                    'rolled_back' => true,
                );
            }
        }

        // 7. Caches.
        if (!isset($changeset['clear_cache']) || $changeset['clear_cache']) {
            $this->clear_caches();
        }

        // 8. Health check.
        $health = call_user_func($this->healthCheck);
        if (empty($health['ok'])) {
            $rollbackReport = $this->rollback($id);

            return array(
                'ok' => false,
                'status' => 500,
                'error' => 'health_check_failed',
                'health' => $health,
                'rolled_back' => true,
                'rollback' => $rollbackReport,
            );
        }

        // 9. Purge des vieilles sauvegardes.
        $this->purge_old_backups();

        return array(
            'ok' => true,
            'status' => 200,
            'changeset_id' => $id,
            'applied' => array('files' => $filesApplied, 'sql' => $sqlApplied),
            'health' => $health,
            'rolled_back' => false,
        );
    }

    /** Restaure un changeset depuis sa sauvegarde. */
    public function rollback($changesetId)
    {
        $id = Berlioz_Util::sanitize_id((string) $changesetId);
        if ($id === '') {
            return array('ok' => false, 'status' => 400, 'error' => 'invalid_changeset_id');
        }
        $backupDir = $this->backupRoot . '/' . $id;
        $manifestPath = $backupDir . '/manifest.json';
        if (!is_file($manifestPath)) {
            return array('ok' => false, 'status' => 404, 'error' => 'backup_not_found');
        }
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        if (!is_array($manifest)) {
            return array('ok' => false, 'status' => 500, 'error' => 'corrupt_backup_manifest');
        }

        $fileReport = $this->restore_files($backupDir, $manifest);
        $dbReport = $this->restore_db($backupDir);
        $this->clear_caches();

        return array(
            'ok' => ($fileReport['errors'] === array() && $dbReport['errors'] === array()),
            'status' => 200,
            'changeset_id' => $id,
            'files_restored' => $fileReport['restored'],
            'files_deleted' => $fileReport['deleted'],
            'db_tables_restored' => $dbReport['restored'],
            'errors' => array_merge($fileReport['errors'], $dbReport['errors']),
        );
    }

    /* ------------------------------------------------------------------ */

    /** Nom du fichier de sauvegarde (../wp-config.php rangé à part). */
    private static function backup_name($rel)
    {
        return ($rel === self::PARENT_CONFIG) ? '__parent__/wp-config.php' : $rel;
    }

    private function restore_files($backupDir, array $manifest)
    {
        $restored = 0;
        $deleted = 0;
        $errors = array();
        foreach ((isset($manifest['files']) ? $manifest['files'] : array()) as $entry) {
            $rel = isset($entry['path']) ? (string) $entry['path'] : '';
            $validated = $this->validate($rel, true);
            if (!$validated['ok']) {
                $errors[] = array('path' => $rel, 'error' => 'invalid_backup_path');
                continue;
            }
            $abs = $validated['path'];
            if (!empty($entry['existed'])) {
                $src = $backupDir . '/files/' . self::backup_name($validated['rel']);
                if (!is_file($src)) {
                    $errors[] = array('path' => $rel, 'error' => 'backup_copy_missing');
                    continue;
                }
                @mkdir(dirname($abs), 0755, true);
                $tmp = $abs . '.berlioz.tmp';
                if (copy($src, $tmp) && rename($tmp, $abs)) {
                    Berlioz_Util::opcache_reset($abs);
                    ++$restored;
                } else {
                    @unlink($tmp);
                    $errors[] = array('path' => $rel, 'error' => 'restore_failed');
                }
            } elseif (is_file($abs)) {
                if (@unlink($abs)) {
                    Berlioz_Util::opcache_reset($abs);
                    ++$deleted;
                } else {
                    $errors[] = array('path' => $rel, 'error' => 'delete_failed');
                }
            }
        }

        return array('restored' => $restored, 'deleted' => $deleted, 'errors' => $errors);
    }

    /** Rejoue les dumps de tables (une instruction par ligne). */
    private function restore_db($backupDir)
    {
        $restored = 0;
        $errors = array();
        $dumps = (array) @glob($backupDir . '/db/*.sql');
        sort($dumps);
        foreach ($dumps as $dump) {
            try {
                self::replay_dump($dump);
                ++$restored;
            } catch (Throwable $e) {
                $errors[] = array('dump' => basename($dump), 'error' => $e->getMessage());
            }
        }

        return array('restored' => $restored, 'errors' => $errors);
    }

    /** Exécute un dump « une instruction par ligne ». */
    public static function replay_dump($dump)
    {
        $fh = fopen($dump, 'rb');
        if ($fh === false) {
            throw new RuntimeException('cannot open dump');
        }
        try {
            while (($line = fgets($fh)) !== false) {
                $statement = trim($line);
                if ($statement === '' || strpos($statement, '--') === 0) {
                    continue;
                }
                $statement = rtrim($statement, ';');
                if ($statement !== '') {
                    Berlioz_Db::instance()->execute($statement);
                }
            }
        } finally {
            fclose($fh);
        }
    }

    /** Dump complet d'une table, une instruction par ligne. */
    public static function dump_table_to_file($table, $destination)
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            throw new RuntimeException('invalid table name: ' . $table);
        }
        $db = Berlioz_Db::instance();
        $exists = $db->executeS("SHOW TABLES LIKE '" . str_replace('_', '\\_', $table) . "'");
        if (!is_array($exists) || $exists === array()) {
            return false; // table inexistante (ex : CREATE TABLE dans le changeset)
        }
        $fh = fopen($destination, 'wb');
        if ($fh === false) {
            throw new RuntimeException('cannot create table dump: ' . $table);
        }
        fwrite($fh, "SET FOREIGN_KEY_CHECKS=0;\n");
        fwrite($fh, 'DROP TABLE IF EXISTS `' . $table . "`;\n");
        $create = $db->executeS('SHOW CREATE TABLE `' . $table . '`');
        if (is_array($create) && isset($create[0])) {
            $stmt = isset($create[0]['Create Table']) ? $create[0]['Create Table'] : (isset($create[0]['Create View']) ? $create[0]['Create View'] : '');
            if ($stmt !== '') {
                fwrite($fh, str_replace("\n", ' ', (string) $stmt) . ";\n");
            }
        }
        $offset = 0;
        while (true) {
            $rows = $db->executeS('SELECT * FROM `' . $table . '` LIMIT ' . (int) $offset . ', ' . Berlioz_Exporter::DB_BATCH_ROWS);
            if (!is_array($rows) || $rows === array()) {
                break;
            }
            fwrite($fh, Berlioz_Exporter::build_insert($table, $rows));
            $offset += count($rows);
        }
        fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($fh);

        return true;
    }

    /** Tables touchées par des instructions SQL. */
    public static function extract_tables(array $statements)
    {
        $tables = array();
        foreach ($statements as $statement) {
            if (preg_match_all(
                '/(?:insert\s+(?:ignore\s+)?into|replace\s+into|update|delete\s+from|truncate\s+table|truncate|alter\s+table|drop\s+table(?:\s+if\s+exists)?)\s+`?([A-Za-z0-9_]+)`?/i',
                (string) $statement,
                $matches
            )) {
                foreach ($matches[1] as $table) {
                    $tables[$table] = $table;
                }
            }
        }

        return array_values($tables);
    }

    private function purge_old_backups()
    {
        $dirs = array();
        foreach ((array) @glob($this->backupRoot . '/*', GLOB_ONLYDIR) as $dir) {
            $dirs[$dir] = (int) @filemtime($dir);
        }
        arsort($dirs);
        $keep = array_slice(array_keys($dirs), 0, self::KEEP_BACKUPS);
        foreach (array_keys($dirs) as $dir) {
            if (!in_array($dir, $keep, true)) {
                Berlioz_Util::rrmdir($dir);
            }
        }
    }

    private function clear_caches()
    {
        try {
            call_user_func($this->cacheClearer);
        } catch (Throwable $e) {
            // Sans effet sur le résultat du correctif.
        }
    }
}
