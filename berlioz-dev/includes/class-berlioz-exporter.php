<?php
/**
 * Berlioz Dev — export de snapshots (code + base) par étapes, résistant aux
 * timeouts des hébergements mutualisés. Reprise fidèle de BerliozExporter
 * (module PrestaShop) : même machine à états, mêmes réponses.
 *
 * Machine à états persistée en JSON dans le répertoire de données (exports/),
 * pilotée par des appels répétés `export_step {export_kind, snapshot_id,
 * upload_urls[]}`. Chaque appel travaille dans un budget de temps borné puis
 * répond {done:false, progress, next_hint} jusqu'à {done:true, manifest}.
 *
 * - Code : parcours de ABSPATH (+ WP_CONTENT_DIR s'il est hors de ABSPATH,
 *   exporté sous « wp-content/ »), exclusions configurables, parts ZIP
 *   d'environ <= 50 Mo, uploadées en PUT présigné, sha256.
 * - Base : dump SQL pur PHP (pas de mysqldump), CREATE TABLE + INSERT par lots
 *   adaptatifs, pagination keyset quand la table a une clé primaire
 *   mono-colonne entière ou texte (repli LIMIT offset sinon). Les tables
 *   exclues sont recréées VIDES (structure seule). Les parts .sql.gz
 *   accumulent plusieurs tables/appels (un membre gzip déterministe par
 *   appel, membres concaténés) jusqu'à ~50 Mo compressés.
 *
 * Idempotence : la position « commitée » n'avance qu'après upload réussi ;
 * un appel en échec se rejoue sans corruption. Pour la base, la part en cours
 * est journalisée membre par membre : un tmp disparu ou tronqué est
 * reconstruit à l'identique depuis la position commitée.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Exporter
{
    const DEFAULT_BUDGET = 18;
    const MIN_BUDGET = 5;
    const MAX_BUDGET = 25;

    /** Version du format d'état ; un état d'une autre version est réinitialisé. */
    const STATE_VERSION = 1;

    const CODE_PART_MAX_BYTES = 52428800;
    const DB_PART_TARGET_COMPRESSED = 52428800;
    const DB_PART_MAX_UNCOMPRESSED = 536870912;
    const DB_BATCH_ROWS = 500;
    const DB_BATCH_MIN = 200;
    const DB_BATCH_MAX = 5000;
    const DB_BATCH_TARGET_BYTES = 2097152;

    /** Plafond dur par instruction INSERT (garde-fou max_allowed_packet). */
    const DB_INSERT_MAX_BYTES = 4194304;

    const DB_TRAILER_SQL = "\nSET FOREIGN_KEY_CHECKS=1;\n";

    /** Exclusions de code par défaut (préfixes relatifs à ABSPATH ; « * » final = préfixe de nom). */
    const DEFAULT_CODE_EXCLUDES = array(
        'wp-content/uploads',
        'wp-content/cache',
        'wp-content/upgrade',
        'wp-content/upgrade-temp-backup',
        'wp-content/backups*',
        'wp-content/ai1wm-backups',
        'wp-content/updraft',
        'wp-content/uploads/berlioz-dev',
        'wp-content/debug.log',
        '.git',
        'node_modules',
    );

    /** Répertoires ignorés quel que soit leur emplacement. */
    const EXCLUDED_DIR_NAMES = array('.git', '.svn', 'node_modules');

    /**
     * Tables recréées vides (nom sans préfixe, comparé sans la casse, et
     * aussi après le « N_ » d'un site de réseau) : journaux, sessions et
     * statistiques volumineux et reconstructibles.
     */
    const DEFAULT_DB_EXCLUDES = array(
        'woocommerce_sessions',
        'wc_sessions',
        'actionscheduler_logs',
        'wfHits',
        'wfLogins',
        'wfBlockedIPLog',
        'wfLiveTrafficHuman',
        'redirection_404',
        'redirection_logs',
        'yoast_seo_links',
    );

    /** @var string */
    private $rootDir;

    /** @var string */
    private $workDir;

    /** @var string|null WP_CONTENT_DIR hors ABSPATH */
    private $contentDir;

    /** @var float */
    private $startedAt = 0.0;

    /** @var int */
    private $budget = self::DEFAULT_BUDGET;

    /** @var int */
    private $urlCursor = 0;

    /** Seuils surchargeables (tests). */
    public $dbPartTargetCompressed = self::DB_PART_TARGET_COMPRESSED;
    public $dbPartMaxUncompressed = self::DB_PART_MAX_UNCOMPRESSED;
    public $codePartMaxBytes = self::CODE_PART_MAX_BYTES;

    /** @var callable fonction d'upload (url, fichier) => {ok, status, error} */
    public $uploader = array('Berlioz_Api_Client', 'upload_file');

    public function __construct($rootDir = null, $workDir = null, $contentDir = false)
    {
        $this->rootDir = rtrim($rootDir !== null ? $rootDir : Berlioz_Util::root(), '/');
        $this->workDir = rtrim($workDir !== null ? $workDir : Berlioz_Util::data_dir(), '/');
        $this->contentDir = ($contentDir === false) ? Berlioz_Util::external_content_dir() : $contentDir;
    }

    /**
     * Une étape d'export. $client (Berlioz_Api_Client|null) sert à récupérer
     * la configuration des exclusions au démarrage.
     */
    public function step(array $params, $client = null)
    {
        $kind = isset($params['export_kind']) ? (string) $params['export_kind'] : '';
        if (!in_array($kind, array('code', 'db'), true)) {
            return array('done' => false, 'error' => 'invalid_export_kind', 'status' => 400);
        }
        $snapshotId = Berlioz_Util::sanitize_id(isset($params['snapshot_id']) ? (string) $params['snapshot_id'] : '');
        if ($snapshotId === '') {
            return array('done' => false, 'error' => 'invalid_snapshot_id', 'status' => 400);
        }
        $this->budget = max(self::MIN_BUDGET, min(self::MAX_BUDGET, (int) (isset($params['budget_seconds']) ? $params['budget_seconds'] : self::DEFAULT_BUDGET)));
        $this->startedAt = microtime(true);
        $this->urlCursor = 0;
        @set_time_limit($this->budget + 90);

        $this->ensure_dirs();
        $this->purge_old_states();

        $statePath = $this->workDir . '/exports/' . $snapshotId . '_' . $kind . '.json';
        $lock = @fopen($statePath . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }

            return array('done' => false, 'progress' => null, 'next_hint' => 'busy_retry_later');
        }

        try {
            $state = $this->load_state($statePath, $snapshotId, $kind);
            if ($state['phase'] === 'done') {
                return array('done' => true, 'manifest' => $state['manifest']);
            }
            $result = ($kind === 'code')
                ? $this->step_code($state, $params, $statePath, $client)
                : $this->step_db($state, $params, $statePath, $client);
            $this->save_state($statePath, $state);

            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Export du code                                                      */
    /* ------------------------------------------------------------------ */

    private function step_code(array &$state, array $params, $statePath, $client)
    {
        if ($state['phase'] === 'scan') {
            $this->scan_code($state, $client);
            $this->save_state($statePath, $state);
        }

        while ($state['phase'] === 'parts' && $this->time_left() > 1.0) {
            if ($state['pending'] !== null && !is_file($state['pending']['file'])) {
                $state['pending'] = null; // reconstruite depuis la position commitée
            }
            if ($state['pending'] === null) {
                $built = $this->build_code_part($state);
                $this->save_state($statePath, $state);
                if (!$built) {
                    break;
                }
            }
            $url = $this->pick_url($params, (int) $state['pending']['index']);
            if ($url === null) {
                return $this->pending_response($state, 'need_upload_urls');
            }
            $upload = call_user_func($this->uploader, $url, $state['pending']['file']);
            if (empty($upload['ok'])) {
                return $this->pending_response($state, 'retry_upload', 'upload failed: http ' . (int) $upload['status'] . ' ' . (string) $upload['error']);
            }
            $this->commit_code_part($state);
            $this->save_state($statePath, $state);
        }

        if ($state['phase'] === 'done') {
            $state['manifest'] = $this->code_manifest($state);

            return array('done' => true, 'manifest' => $state['manifest']);
        }

        return $this->pending_response($state, 'call_again');
    }

    /** Chemin absolu d'un chemin relatif du snapshot. */
    private function abs_for($rel)
    {
        if ($this->contentDir !== null && strpos($rel, 'wp-content/') === 0) {
            return $this->contentDir . '/' . substr($rel, strlen('wp-content/'));
        }

        return $this->rootDir . '/' . $rel;
    }

    /**
     * Liste des fichiers (une ligne « chemin\ttaille »), exclusions
     * appliquées. Parcours itératif. Avec un dossier de contenu externe, le
     * wp-content éventuel sous ABSPATH est ignoré et le vrai est parcouru sous
     * le préfixe « wp-content ».
     */
    private function scan_code(array &$state, $client)
    {
        $excludes = $this->fetch_excludes($client, 'code_excludes', self::DEFAULT_CODE_EXCLUDES);
        $dataRel = $this->data_dir_rel();
        foreach (array('wp-content/uploads/berlioz-dev', $dataRel) as $mandatory) {
            if ($mandatory !== null && !in_array($mandatory, $excludes, true)) {
                $excludes[] = $mandatory;
            }
        }
        $listFile = $this->workDir . '/exports/' . $state['snapshot_id'] . '_code.list';
        $fh = fopen($listFile, 'wb');
        if ($fh === false) {
            throw new RuntimeException('Impossible de créer la liste de fichiers');
        }
        $totalFiles = 0;
        $totalBytes = 0;
        $roots = array(array($this->rootDir, ''));
        if ($this->contentDir !== null) {
            $roots[] = array($this->contentDir, 'wp-content');
        }
        foreach ($roots as $rootDef) {
            list($base, $prefix) = $rootDef;
            $stack = array('');
            while ($stack !== array()) {
                $relDir = array_pop($stack);
                $absDir = ($relDir === '') ? $base : $base . '/' . $relDir;
                $items = @scandir($absDir);
                if ($items === false) {
                    continue;
                }
                foreach ($items as $item) {
                    if ($item === '.' || $item === '..') {
                        continue;
                    }
                    $relLocal = ($relDir === '') ? $item : $relDir . '/' . $item;
                    $rel = ($prefix === '') ? $relLocal : $prefix . '/' . $relLocal;
                    if ($prefix === '' && $this->contentDir !== null && $rel === 'wp-content') {
                        continue; // remplacé par le dossier de contenu externe
                    }
                    if (Berlioz_Util::is_excluded($rel, $item, $excludes, self::EXCLUDED_DIR_NAMES)) {
                        continue;
                    }
                    $abs = $absDir . '/' . $item;
                    if (is_link($abs)) {
                        continue; // évite boucles et sorties de racine
                    }
                    if (is_dir($abs)) {
                        $stack[] = $relLocal;
                    } elseif (is_file($abs)) {
                        $size = @filesize($abs);
                        $size = ($size === false) ? 0 : (int) $size;
                        fwrite($fh, $rel . "\t" . $size . "\n");
                        ++$totalFiles;
                        $totalBytes += $size;
                    }
                }
            }
        }
        fclose($fh);

        $state['excludes'] = $excludes;
        $state['list_file'] = $listFile;
        $state['list_size'] = (int) filesize($listFile);
        $state['list_pos'] = 0;
        $state['total_files'] = $totalFiles;
        $state['total_bytes'] = $totalBytes;
        $state['offset'] = 0;
        $state['phase'] = ($totalFiles > 0) ? 'parts' : 'done';
    }

    /** Dossier de données relatif à ABSPATH (toujours exclu), ou null. */
    private function data_dir_rel()
    {
        $work = realpath($this->workDir);
        $root = realpath($this->rootDir);
        if ($work !== false && $root !== false && strpos($work . '/', $root . '/') === 0) {
            return substr($work, strlen($root) + 1);
        }
        if ($work !== false && $this->contentDir !== null && strpos($work . '/', $this->contentDir . '/') === 0) {
            return 'wp-content/' . substr($work, strlen($this->contentDir) + 1);
        }

        return null;
    }

    /**
     * Construit la prochaine part ZIP depuis la position commitée (rien n'est
     * commité ici : tout va dans state.pending).
     *
     * @return bool false si plus rien à archiver (phase -> done)
     */
    private function build_code_part(array &$state)
    {
        $fh = fopen($state['list_file'], 'rb');
        if ($fh === false) {
            throw new RuntimeException('Liste de fichiers introuvable, relancer l\'export');
        }
        fseek($fh, (int) $state['list_pos']);

        $partIndex = (int) $state['part_index'];
        $partName = $state['snapshot_id'] . '_code_part' . $partIndex . '.zip';
        $partPath = $this->workDir . '/tmp/' . $partName;
        @unlink($partPath);

        if (!class_exists('ZipArchive')) {
            fclose($fh);
            throw new RuntimeException('Extension PHP zip indisponible');
        }
        $zip = new ZipArchive();
        if ($zip->open($partPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            fclose($fh);
            throw new RuntimeException('Impossible de créer l\'archive ' . $partName);
        }

        $buildDeadline = $this->startedAt + max(3.0, $this->budget * 0.6);
        $bytes = 0;
        $count = 0;
        $pos = (int) $state['list_pos'];
        $firstFile = null;
        $lastFile = null;
        while (($line = fgets($fh)) !== false) {
            $line = rtrim($line, "\n");
            if ($line === '') {
                $pos = ftell($fh);
                continue;
            }
            $tab = strrpos($line, "\t");
            $rel = ($tab !== false) ? substr($line, 0, $tab) : $line;
            $size = ($tab !== false) ? (int) substr($line, $tab + 1) : 0;
            $abs = $this->abs_for($rel);
            if (is_file($abs)) {
                $zip->addFile($abs, $rel);
                $bytes += $size;
                ++$count;
                $firstFile = ($firstFile !== null) ? $firstFile : $rel;
                $lastFile = $rel;
            }
            $pos = ftell($fh);
            if ($bytes >= $this->codePartMaxBytes || microtime(true) >= $buildDeadline) {
                break;
            }
        }
        fclose($fh);

        if ($count === 0) {
            $zip->close();
            @unlink($partPath);
            $state['phase'] = 'done';
            @unlink($state['list_file']);

            return false;
        }

        $zip->close();

        $state['pending'] = array(
            'index' => $partIndex,
            'name' => $partName,
            'file' => $partPath,
            'files' => $count,
            'size' => (int) filesize($partPath),
            'sha256' => hash_file('sha256', $partPath),
            'source_bytes' => $bytes,
            'first_file' => $firstFile,
            'last_file' => $lastFile,
            'next_list_pos' => $pos,
            'next_offset' => (int) $state['offset'] + $count,
        );

        return true;
    }

    private function commit_code_part(array &$state)
    {
        $p = $state['pending'];
        $state['parts'][] = array(
            'index' => $p['index'],
            'name' => $p['name'],
            'files' => $p['files'],
            'size' => $p['size'],
            'sha256' => $p['sha256'],
            'first_file' => $p['first_file'],
            'last_file' => $p['last_file'],
        );
        $state['list_pos'] = $p['next_list_pos'];
        $state['offset'] = $p['next_offset'];
        ++$state['part_index'];
        @unlink($p['file']);
        $state['pending'] = null;
        if ($state['offset'] >= $state['total_files'] || $state['list_pos'] >= $state['list_size']) {
            $state['phase'] = 'done';
            @unlink($state['list_file']);
        }
    }

    private function code_manifest(array $state)
    {
        $version = class_exists('Berlioz_Inventory') && function_exists('get_bloginfo') ? Berlioz_Inventory::wp_version() : null;

        return array(
            'export_kind' => 'code',
            'snapshot_id' => $state['snapshot_id'],
            'format' => 'zip',
            'platform' => 'wordpress',
            'root' => basename($this->rootDir),
            'content_dir_external' => $this->contentDir !== null,
            'total_files' => (int) $state['total_files'],
            'total_source_bytes' => (int) $state['total_bytes'],
            'parts' => $state['parts'],
            'excludes' => $state['excludes'],
            // Version du CODE au moment de l'export : la plateforme apparie un
            // snapshot code et un snapshot db de même version.
            'cms_version' => $version,
            'wordpress_version' => $version,
            'generated_at' => date('c'),
        );
    }

    /* ------------------------------------------------------------------ */
    /* Export de la base                                                   */
    /* ------------------------------------------------------------------ */

    private function step_db(array &$state, array $params, $statePath, $client)
    {
        if ($state['phase'] === 'scan') {
            $this->scan_db($state, $client);
            $this->save_state($statePath, $state);
        }

        while ($state['phase'] === 'parts' && $this->time_left() > 1.0) {
            if ($state['pending'] !== null) {
                $ready = $this->sync_db_part_file($state, $state['pending'], true);
                $this->save_state($statePath, $state);
                if (!$ready || $this->time_left() < 3.0) {
                    break;
                }
                $url = $this->pick_url($params, (int) $state['pending']['index']);
                if ($url === null) {
                    return $this->pending_response($state, 'need_upload_urls');
                }
                $upload = call_user_func($this->uploader, $url, $state['pending']['file']);
                if (empty($upload['ok'])) {
                    return $this->pending_response($state, 'retry_upload', 'upload failed: http ' . (int) $upload['status'] . ' ' . (string) $upload['error']);
                }
                $this->commit_db_part($state);
                $this->save_state($statePath, $state);
                continue;
            }
            $this->accumulate_db_part($state);
            $this->save_state($statePath, $state);
            if ($state['pending'] === null) {
                break; // budget épuisé au milieu de la part : le tmp persiste
            }
        }

        if ($state['phase'] === 'done') {
            $state['manifest'] = $this->db_manifest($state);

            return array('done' => true, 'manifest' => $state['manifest']);
        }

        return $this->pending_response($state, 'call_again');
    }

    /**
     * Vrai si la table (nom sans préfixe) est à recréer vide. Comparaison sans
     * la casse ; le « N_ » des tables d'un site de réseau est ignoré.
     */
    public static function is_excluded_table($suffix, array $excludes)
    {
        $candidates = array(strtolower($suffix));
        if (preg_match('/^\d+_(.+)$/', $suffix, $m)) {
            $candidates[] = strtolower($m[1]);
        }
        foreach ($excludes as $exclude) {
            if (in_array(strtolower((string) $exclude), $candidates, true)) {
                return true;
            }
        }

        return false;
    }

    private function scan_db(array &$state, $client)
    {
        $db = Berlioz_Db::instance();
        $excludes = $this->fetch_excludes($client, 'db_exclude_tables', self::DEFAULT_DB_EXCLUDES);
        $rows = $db->executeS('SHOW TABLES');
        $estimates = array();
        try {
            $est = $db->executeS('SELECT TABLE_NAME AS t, TABLE_ROWS AS r FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()');
            foreach ((array) $est as $row) {
                $estimates[(string) $row['t']] = (int) $row['r'];
            }
        } catch (Throwable $e) {
            // Estimations facultatives (progression uniquement).
        }

        $pks = array();
        try {
            $cols = $db->executeS(
                "SELECT TABLE_NAME AS t, COLUMN_NAME AS c, DATA_TYPE AS d FROM information_schema.COLUMNS"
                . " WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_KEY = 'PRI'"
            );
            foreach ((array) $cols as $row) {
                $t = (string) $row['t'];
                if (array_key_exists($t, $pks)) {
                    $pks[$t] = false; // clé composite -> repli offset
                    continue;
                }
                $type = self::keyset_type((string) $row['d']);
                $pks[$t] = ($type !== null) ? array('col' => (string) $row['c'], 'type' => $type) : false;
            }
        } catch (Throwable $e) {
            $pks = array();
        }

        $prefix = $db->prefix();
        $tables = array();
        $excluded = array();
        foreach ((array) $rows as $row) {
            $name = (string) reset($row);
            if ($prefix !== '' && strpos($name, $prefix) !== 0) {
                continue; // tables hors installation WordPress
            }
            $suffix = ($prefix !== '') ? substr($name, strlen($prefix)) : $name;
            $structureOnly = self::is_excluded_table($suffix, $excludes);
            if ($structureOnly) {
                $excluded[] = $name;
            }
            $pkInfo = (isset($pks[$name]) && $pks[$name] !== false) ? $pks[$name] : null;
            $tables[] = array(
                'name' => $name,
                'est_rows' => isset($estimates[$name]) ? $estimates[$name] : 0,
                'rows' => null,
                'pk' => ($pkInfo !== null) ? $pkInfo['col'] : null,
                'pk_type' => ($pkInfo !== null) ? $pkInfo['type'] : null,
                'batch' => null,
                'structure_only' => $structureOnly,
            );
        }

        $state['excluded_tables'] = $excludes;
        $state['structure_only_tables'] = $excluded;
        $state['tables'] = $tables;
        $state['table_index'] = 0;
        $state['cursor'] = null;
        $state['headers_done'] = false;
        $state['part'] = null;
        $state['phase'] = ($tables !== array()) ? 'parts' : 'done';
    }

    /**
     * Poursuit l'accumulation de la part .sql.gz courante (un membre gzip par
     * appel). Finalisée à ~50 Mo compressés, au garde-fou de SQL brut, ou à la
     * fin des tables. Position = {ti, cursor, h}.
     */
    private function accumulate_db_part(array &$state)
    {
        if ($state['part'] === null) {
            $partIndex = (int) $state['part_index'];
            $partName = $state['snapshot_id'] . '_db_part' . $partIndex . '.sql.gz';
            $partPath = $this->workDir . '/tmp/' . $partName;
            @unlink($partPath);
            $state['part'] = array(
                'index' => $partIndex,
                'name' => $partName,
                'file' => $partPath,
                'file_size' => 0,
                'uncompressed' => 0,
                'members' => array(),
            );
        }
        if (!$this->sync_db_part_file($state, $state['part'], false)) {
            return;
        }
        if ($this->time_left() < 2.5) {
            return;
        }

        $part = &$state['part'];
        $fh = fopen($part['file'], 'c+b');
        if ($fh === false) {
            throw new RuntimeException('Impossible d\'ouvrir la part ' . $part['name']);
        }
        fseek($fh, 0, SEEK_END);

        $members = $part['members'];
        $pos = ($members !== array())
            ? $members[count($members) - 1]['end']
            : array('ti' => (int) $state['table_index'], 'cursor' => $state['cursor'], 'h' => (bool) $state['headers_done']);
        $deadline = $this->startedAt + $this->budget - 1.5;
        $res = $this->write_db_member($fh, $state, $pos, null, $deadline, $members === array(), (int) $part['index'], (int) $part['uncompressed']);

        if ($res['written'] === 0 && !$res['complete']) {
            ftruncate($fh, (int) $part['file_size']);
            fclose($fh);

            return;
        }

        $part['members'][] = array('end' => $res['pos'], 'size' => (int) ftell($fh), 'trailer' => false);
        $part['file_size'] = (int) ftell($fh);
        $part['uncompressed'] += $res['written'];
        foreach ($res['rows'] as $ti => $n) {
            $state['tables'][$ti]['rows'] = (int) (isset($state['tables'][$ti]['rows']) ? $state['tables'][$ti]['rows'] : 0) + $n;
        }

        $full = $part['file_size'] >= $this->dbPartTargetCompressed
            || $part['uncompressed'] >= $this->dbPartMaxUncompressed;
        if ($res['complete'] || $full) {
            $this->finalize_db_part($state, $fh, $res['pos']);
        } else {
            fclose($fh);
        }
    }

    private function finalize_db_part(array &$state, $fh, array $endPos)
    {
        $part = &$state['part'];
        $this->write_db_trailer_member($fh);
        $part['members'][] = array('end' => $endPos, 'size' => (int) ftell($fh), 'trailer' => true);
        $part['file_size'] = (int) ftell($fh);
        fclose($fh);
        unset($part);

        $p = $state['part'];
        clearstatcache(true, $p['file']);
        $state['pending'] = array(
            'index' => $p['index'],
            'name' => $p['name'],
            'file' => $p['file'],
            'file_size' => $p['file_size'],
            'size' => (int) filesize($p['file']),
            'sha256' => hash_file('sha256', $p['file']),
            'uncompressed_bytes' => (int) $p['uncompressed'] + strlen(self::DB_TRAILER_SQL),
            'members' => $p['members'],
            'next' => $endPos,
        );
        $state['part'] = null;
    }

    /**
     * Remet le tmp d'une part en cohérence avec ses membres journalisés
     * (tronque un membre partiel, rejoue les membres manquants à l'identique).
     *
     * @return bool false si le budget est épuisé avant la fin (rappeler)
     */
    private function sync_db_part_file(array &$state, array &$part, $isPending)
    {
        $file = (string) $part['file'];
        clearstatcache(true, $file);
        $fs = is_file($file) ? (int) filesize($file) : 0;
        if ($fs === (int) $part['file_size']) {
            return true;
        }

        $members = &$part['members'];
        $boundaries = array(0);
        foreach ($members as $m) {
            $boundaries[] = (int) $m['size'];
        }
        $done = 0;
        foreach ($boundaries as $i => $b) {
            if ($b <= $fs) {
                $done = $i;
            }
        }

        $fh = fopen($file, 'c+b');
        if ($fh === false) {
            throw new RuntimeException('Impossible de reconstruire la part ' . $part['name']);
        }
        ftruncate($fh, $boundaries[$done]);
        fseek($fh, 0, SEEK_END);

        $deadline = $this->startedAt + $this->budget - 1.5;
        $count = count($members);
        for ($i = $done; $i < $count; ++$i) {
            if ($i > $done && microtime(true) >= $deadline) {
                fclose($fh);

                return false;
            }
            if (!empty($members[$i]['trailer'])) {
                $this->write_db_trailer_member($fh);
            } else {
                $start = ($i === 0)
                    ? array('ti' => (int) $state['table_index'], 'cursor' => $state['cursor'], 'h' => (bool) $state['headers_done'])
                    : $members[$i - 1]['end'];
                $this->write_db_member($fh, $state, $start, $members[$i]['end'], INF, $i === 0, (int) $part['index'], 0);
            }
            if ((int) ftell($fh) !== (int) $members[$i]['size']) {
                $members[$i]['size'] = (int) ftell($fh);
            }
        }
        $part['file_size'] = ($members !== array()) ? (int) $members[$count - 1]['size'] : 0;
        fclose($fh);
        unset($members);

        if ($isPending) {
            clearstatcache(true, $file);
            $part['size'] = (int) filesize($file);
            $part['sha256'] = hash_file('sha256', $file);
        }

        return true;
    }

    /**
     * Écrit UN membre gzip : depuis $start jusqu'à $until (rejeu exact) ou
     * jusqu'au budget/seuils ($until = null). Déterministe.
     *
     * @return array{pos: array, written: int, rows: array, complete: bool}
     */
    private function write_db_member($fh, array &$state, array $start, $until, $deadline, $withHeader, $partIndex, $partUncompressed)
    {
        $db = Berlioz_Db::instance();
        $gz = self::gz_open();
        $written = 0;
        $write = static function ($sql) use ($fh, &$gz, &$written) {
            Berlioz_Exporter::gz_write($fh, $gz, $sql, false);
            $written += strlen($sql);
        };

        $ti = (int) $start['ti'];
        $cursor = isset($start['cursor']) ? $start['cursor'] : null;
        $h = (bool) $start['h'];

        if ($withHeader) {
            $charset = method_exists($db, 'charset') ? $db->charset() : 'utf8mb4';
            $write('-- Berlioz Dev snapshot ' . $state['snapshot_id'] . ' part ' . $partIndex . " (WordPress)\n"
                . 'SET NAMES ' . $charset . ";\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");
        }

        $n = count($state['tables']);
        $rows = array();
        $atUntil = static function () use (&$ti, &$cursor, &$h, $until) {
            return $until !== null
                && $ti === (int) $until['ti']
                && $cursor === (isset($until['cursor']) ? $until['cursor'] : null)
                && $h === (bool) $until['h'];
        };

        while ($ti < $n && !$atUntil()) {
            $table = (string) $state['tables'][$ti]['name'];
            $pk = isset($state['tables'][$ti]['pk']) ? $state['tables'][$ti]['pk'] : null;
            $pkType = isset($state['tables'][$ti]['pk_type']) ? $state['tables'][$ti]['pk_type'] : 'int';
            if (!$h) {
                $write('DROP TABLE IF EXISTS `' . $table . "`;\n");
                $create = $db->executeS('SHOW CREATE TABLE `' . $table . '`');
                if (is_array($create) && isset($create[0])) {
                    $row = $create[0];
                    $stmt = isset($row['Create Table']) ? $row['Create Table'] : (isset($row['Create View']) ? $row['Create View'] : null);
                    if ($stmt !== null) {
                        $write(str_replace("\n", ' ', (string) $stmt) . ";\n");
                    }
                }
                $h = true;
                if (!empty($state['tables'][$ti]['structure_only'])) {
                    // Table recréée vide : passage direct à la suivante.
                    ++$ti;
                    $cursor = null;
                    $h = false;
                }
                continue;
            }

            $first = ($cursor === null);
            $limit = $first ? self::DB_BATCH_ROWS : (int) (isset($state['tables'][$ti]['batch']) ? $state['tables'][$ti]['batch'] : self::DB_BATCH_ROWS);
            $batch = $db->executeS(self::batch_query($table, $pk, $pkType, $cursor, $limit));
            if (!is_array($batch) || $batch === array()) {
                ++$ti;
                $cursor = null;
                $h = false;
                continue;
            }

            $insert = self::build_insert($table, $batch);
            $write($insert);
            $batchCount = count($batch);
            $rows[$ti] = (isset($rows[$ti]) ? $rows[$ti] : 0) + $batchCount;
            if ($pk === null) {
                $cursor = (int) ($cursor !== null ? $cursor : 0) + $batchCount;
            } elseif ($pkType === 'str') {
                $cursor = (string) $batch[$batchCount - 1][$pk];
            } else {
                $cursor = (int) $batch[$batchCount - 1][$pk];
            }
            if ($first && (isset($state['tables'][$ti]['batch']) ? $state['tables'][$ti]['batch'] : null) === null) {
                $avg = max(1, (int) floor(strlen($insert) / $batchCount));
                $state['tables'][$ti]['batch'] = max(self::DB_BATCH_MIN, min(self::DB_BATCH_MAX, (int) floor(self::DB_BATCH_TARGET_BYTES / $avg)));
            }
            if ($batchCount < $limit) {
                ++$ti;
                $cursor = null;
                $h = false;
            }

            if ($until === null
                && ($partUncompressed + $written >= $this->dbPartMaxUncompressed
                    || (int) ftell($fh) >= $this->dbPartTargetCompressed
                    || microtime(true) >= $deadline)) {
                break;
            }
        }

        self::gz_write($fh, $gz, '', true);

        return array(
            'pos' => array('ti' => $ti, 'cursor' => $cursor, 'h' => $h),
            'written' => $written,
            'rows' => $rows,
            'complete' => $ti >= $n,
        );
    }

    /** Type de pagination keyset d'une clé primaire mono-colonne : 'int', 'str' ou null. */
    public static function keyset_type($dataType)
    {
        $d = strtolower((string) $dataType);
        if (in_array($d, array('tinyint', 'smallint', 'mediumint', 'int', 'bigint'), true)) {
            return 'int';
        }
        if (in_array($d, array('char', 'varchar'), true)) {
            return 'str';
        }

        return null;
    }

    /** Requête d'un lot : keyset si possible, sinon LIMIT offset. */
    public static function batch_query($table, $pk, $pkType, $cursor, $limit)
    {
        $limit = (int) $limit;
        if ($pk === null) {
            return 'SELECT * FROM `' . $table . '` LIMIT ' . (int) ($cursor !== null ? $cursor : 0) . ', ' . $limit;
        }
        $where = '';
        if ($cursor !== null) {
            $bound = ($pkType === 'str') ? self::sql_value((string) $cursor) : (string) (int) $cursor;
            $where = ' WHERE `' . $pk . '` > ' . $bound;
        }

        return 'SELECT * FROM `' . $table . '`' . $where . ' ORDER BY `' . $pk . '` ASC LIMIT ' . $limit;
    }

    private function write_db_trailer_member($fh)
    {
        $gz = self::gz_open();
        self::gz_write($fh, $gz, self::DB_TRAILER_SQL, true);
    }

    /** Compresseur gzip incrémental d'un membre (deflate_init, PHP >= 7). */
    public static function gz_open()
    {
        if (!function_exists('deflate_init')) {
            throw new RuntimeException('deflate_init indisponible (zlib)');
        }
        $ctx = deflate_init(ZLIB_ENCODING_GZIP, array('level' => 6));
        if ($ctx === false) {
            throw new RuntimeException('deflate_init indisponible');
        }

        return array('ctx' => $ctx);
    }

    public static function gz_write($fh, array &$gz, $data, $finish)
    {
        fwrite($fh, (string) deflate_add($gz['ctx'], $data, $finish ? ZLIB_FINISH : ZLIB_NO_FLUSH));
    }

    private function commit_db_part(array &$state)
    {
        $p = $state['pending'];
        $state['parts'][] = array(
            'index' => $p['index'],
            'name' => $p['name'],
            'size' => $p['size'],
            'sha256' => $p['sha256'],
            'uncompressed_bytes' => $p['uncompressed_bytes'],
        );
        $state['table_index'] = (int) $p['next']['ti'];
        $state['cursor'] = isset($p['next']['cursor']) ? $p['next']['cursor'] : null;
        $state['headers_done'] = (bool) $p['next']['h'];
        ++$state['part_index'];
        @unlink($p['file']);
        $state['pending'] = null;
        if ($state['table_index'] >= count($state['tables'])) {
            $state['phase'] = 'done';
        }
    }

    private function db_manifest(array $state)
    {
        $tables = array();
        foreach ($state['tables'] as $t) {
            $entry = array('name' => $t['name'], 'rows' => (int) (isset($t['rows']) ? $t['rows'] : 0));
            if (!empty($t['structure_only'])) {
                $entry['structure_only'] = true;
            }
            $tables[] = $entry;
        }
        $shops = array();
        $version = null;
        $dbVersion = null;
        if (function_exists('get_option')) {
            try {
                $shops = Berlioz_Inventory::shops();
                $version = Berlioz_Inventory::wp_version();
                $dbVersion = (string) get_option('db_version');
            } catch (Throwable $e) {
                $shops = array();
            }
        }

        return array(
            'export_kind' => 'db',
            'snapshot_id' => $state['snapshot_id'],
            'format' => 'sql.gz',
            'platform' => 'wordpress',
            'db_prefix' => Berlioz_Db::instance()->prefix(),
            'tables' => $tables,
            'excluded_tables' => $state['excluded_tables'],
            'structure_only_tables' => isset($state['structure_only_tables']) ? $state['structure_only_tables'] : array(),
            'parts' => $state['parts'],
            'shops' => $shops,
            // Version de schéma de la base (option db_version) : doit
            // correspondre au code du snapshot apparié.
            'db_version' => $dbVersion,
            'cms_version' => $version,
            'wordpress_version' => $version,
            'generated_at' => date('c'),
        );
    }

    /**
     * INSERT multi-lignes échappé, découpé sous DB_INSERT_MAX_BYTES (une ligne
     * géante isolée forme sa propre instruction). Toutes les valeurs non NULL
     * sont quotées.
     */
    public static function build_insert($table, array $rows)
    {
        $columns = array_keys($rows[0]);
        $cols = '`' . implode('`, `', $columns) . '`';
        $prefix = 'INSERT INTO `' . $table . '` (' . $cols . ') VALUES ';
        $prefixLen = strlen($prefix);

        $out = '';
        $tuples = array();
        $curLen = 0;
        foreach ($rows as $row) {
            $vals = array();
            foreach ($columns as $col) {
                $vals[] = self::sql_value($row[$col]);
            }
            $tuple = '(' . implode(',', $vals) . ')';
            $addLen = strlen($tuple) + ($tuples === array() ? 0 : 1);
            if ($tuples !== array() && $prefixLen + $curLen + $addLen + 2 > self::DB_INSERT_MAX_BYTES) {
                $out .= $prefix . implode(',', $tuples) . ";\n";
                $tuples = array();
                $curLen = 0;
                $addLen = strlen($tuple);
            }
            $tuples[] = $tuple;
            $curLen += $addLen;
        }
        if ($tuples !== array()) {
            $out .= $prefix . implode(',', $tuples) . ";\n";
        }

        return $out;
    }

    /** Littéral SQL MySQL, échappement de type mysqldump. */
    public static function sql_value($value)
    {
        if ($value === null) {
            return 'NULL';
        }
        $search = array('\\', "\0", "\n", "\r", "'", '"', "\x1a");
        $replace = array('\\\\', '\\0', '\\n', '\\r', "\\'", '\\"', '\\Z');

        return "'" . str_replace($search, $replace, (string) $value) . "'";
    }

    /* ------------------------------------------------------------------ */
    /* Utilitaires                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * URL présignée d'une part : objet {index: url} ou liste consommée
     * séquentiellement dans l'appel.
     */
    private function pick_url(array $params, $partIndex)
    {
        $urls = isset($params['upload_urls']) ? $params['upload_urls'] : array();
        if (!is_array($urls) || $urls === array()) {
            return null;
        }
        if (array_keys($urls) === range(0, count($urls) - 1)) {
            $url = isset($urls[$this->urlCursor]) ? $urls[$this->urlCursor] : null;
            if ($url !== null) {
                ++$this->urlCursor;
            }

            return is_string($url) ? $url : null;
        }
        $url = isset($urls[$partIndex]) ? $urls[$partIndex] : (isset($urls[(string) $partIndex]) ? $urls[(string) $partIndex] : null);

        return is_string($url) ? $url : null;
    }

    private function pending_response(array $state, $hint, $error = '')
    {
        $resp = array(
            'done' => false,
            'progress' => $this->progress($state),
            'next_hint' => $hint,
            'part_index' => (int) $state['part_index'],
        );
        if ($error !== '') {
            $resp['error'] = $error;
        }

        return $resp;
    }

    private function progress(array $state)
    {
        $pct = 0.0;
        if ($state['kind'] === 'code' && (int) $state['total_files'] > 0) {
            $pct = 100.0 * (int) $state['offset'] / (int) $state['total_files'];
        } elseif ($state['kind'] === 'db' && count($state['tables']) > 0) {
            $ti = (int) $state['table_index'];
            $members = isset($state['part']['members']) ? $state['part']['members'] : array();
            if ($members !== array()) {
                $ti = (int) $members[count($members) - 1]['end']['ti'];
            } elseif (isset($state['pending']['next']['ti'])) {
                $ti = (int) $state['pending']['next']['ti'];
            }
            $pct = 100.0 * $ti / count($state['tables']);
        }

        return array(
            'percent' => round(min(99.9, $pct), 1),
            'phase' => (string) $state['phase'],
            'parts_uploaded' => count($state['parts']),
        );
    }

    private function fetch_excludes($client, $key, array $defaults)
    {
        if ($client instanceof Berlioz_Api_Client) {
            try {
                $config = $client->get_connector_config();
                if ($config['ok'] && is_array($config['body']) && isset($config['body'][$key]) && is_array($config['body'][$key])) {
                    return array_values(array_map('strval', $config['body'][$key]));
                }
            } catch (Throwable $e) {
                // Défauts si la plateforme est indisponible.
            }
        }

        return $defaults;
    }

    private function load_state($statePath, $snapshotId, $kind)
    {
        if (is_file($statePath)) {
            $decoded = json_decode((string) file_get_contents($statePath), true);
            if (is_array($decoded)
                && (isset($decoded['snapshot_id']) ? $decoded['snapshot_id'] : '') === $snapshotId
                && (int) (isset($decoded['state_version']) ? $decoded['state_version'] : 0) === self::STATE_VERSION) {
                return $decoded;
            }
        }

        return array(
            'state_version' => self::STATE_VERSION,
            'snapshot_id' => $snapshotId,
            'kind' => $kind,
            'phase' => 'scan',
            'created_at' => date('c'),
            'part_index' => 0,
            'parts' => array(),
            'pending' => null,
            'manifest' => null,
            'list_file' => null,
            'list_size' => 0,
            'list_pos' => 0,
            'total_files' => 0,
            'total_bytes' => 0,
            'offset' => 0,
            'excludes' => array(),
            'tables' => array(),
            'table_index' => 0,
            'cursor' => null,
            'headers_done' => false,
            'part' => null,
            'excluded_tables' => array(),
            'structure_only_tables' => array(),
        );
    }

    private function save_state($statePath, array $state)
    {
        file_put_contents($statePath, json_encode($state, JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    private function time_left()
    {
        return $this->budget - (microtime(true) - $this->startedAt);
    }

    private function ensure_dirs()
    {
        foreach (array($this->workDir, $this->workDir . '/exports', $this->workDir . '/tmp') as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
        }
        Berlioz_Util::protect_dir($this->workDir);
    }

    /** Supprime les états et fichiers temporaires de plus de 7 jours. */
    private function purge_old_states()
    {
        $limit = time() - 7 * 86400;
        foreach (array('exports', 'tmp') as $sub) {
            foreach ((array) @glob($this->workDir . '/' . $sub . '/*') as $file) {
                if (is_file($file) && (int) @filemtime($file) < $limit) {
                    @unlink($file);
                }
            }
        }
    }
}
