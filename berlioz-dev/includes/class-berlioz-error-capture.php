<?php
/**
 * Berlioz Dev — remontée des erreurs PHP vers la plateforme (/api/v1/ingest),
 * pour alimenter Tanguy.
 *
 * Trois sources, toutes best effort (jamais casser le site) :
 *  1. erreurs fatales de la requête courante (register_shutdown_function +
 *     error_get_last) ;
 *  2. le gestionnaire d'erreur fatale de WordPress (filtre
 *     wp_php_error_message, mode de récupération) : même erreur, avec
 *     l'extension mise en cause ;
 *  3. lecture incrémentale du journal WP_DEBUG_LOG (wp-content/debug.log par
 *     défaut), position persistée.
 *
 * Les erreurs de la requête sont mises en file (fichier JSON du répertoire de
 * données) plutôt qu'envoyées sur-le-champ : aucun appel réseau dans une
 * page déjà en échec. La file et le journal sont vidés par forward() (au
 * plus toutes les 5 minutes, et par la tâche WP-Cron horaire) : 20 événements
 * maximum par passage, position avancée sur succès seulement.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Error_Capture
{
    /** Événements envoyés au plus par passage. */
    const MAX_EVENTS_PER_RUN = 20;

    /** Fenêtre de dédoublonnage d'une même empreinte (secondes). */
    const DEDUP_TTL = 600;

    /** Taille max de la file d'attente. */
    const MAX_QUEUE = 50;

    const MAX_MESSAGE = 4000;
    const MAX_TRACE = 6000;

    /** Journal trop gros à la première lecture : on part de la fin. */
    const FIRST_READ_MAX = 200000;

    /** Octets lus au plus par passage dans le journal. */
    const MAX_READ_BYTES = 2097152;

    /** Début d'entrée du journal PHP : « [29-Nov-2026 22:10:33 UTC] ». */
    const ENTRY_START = '/^\[\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2}(?: [A-Za-z0-9_\/+\-]+)?\]/';

    /** @var bool */
    private static $installed = false;

    /** @var bool erreur fatale constatée dans cette requête */
    private static $fatalSeen = false;

    /** @var array|null erreur déjà signalée par le gestionnaire WordPress */
    private static $wpHandled = null;

    /** Pose le gestionnaire de fin de requête et le filtre WordPress. */
    public static function install()
    {
        if (self::$installed) {
            return;
        }
        self::$installed = true;
        register_shutdown_function(array(__CLASS__, 'on_shutdown'));
        if (function_exists('add_filter')) {
            add_filter('wp_php_error_message', array(__CLASS__, 'on_wp_fatal'), 10, 2);
        }
    }

    public static function fatal_seen()
    {
        return self::$fatalSeen;
    }

    /** Types PHP fatals. */
    private static function fatal_types()
    {
        return array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR);
    }

    /** Nom de constante d'un type d'erreur PHP. */
    public static function type_name($type)
    {
        $map = array(
            E_ERROR => 'E_ERROR', E_PARSE => 'E_PARSE', E_CORE_ERROR => 'E_CORE_ERROR',
            E_COMPILE_ERROR => 'E_COMPILE_ERROR', E_USER_ERROR => 'E_USER_ERROR',
            E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR', E_WARNING => 'E_WARNING',
        );

        return isset($map[$type]) ? $map[$type] : 'E_' . (int) $type;
    }

    /**
     * Filtre wp_php_error_message : appelé par le gestionnaire de WordPress
     * avant l'affichage de « Il y a eu une erreur critique… ».
     */
    public static function on_wp_fatal($message, $error = null)
    {
        try {
            if (is_array($error) && isset($error['type'])) {
                self::$fatalSeen = true;
                self::$wpHandled = $error;
                $event = self::fatal_event($error, true);
                if ($event !== null) {
                    self::enqueue($event);
                }
            }
        } catch (Throwable $e) {
            // Jamais d'effet sur l'affichage.
        }

        return $message;
    }

    /** Fin de requête : met en file une éventuelle erreur fatale. */
    public static function on_shutdown()
    {
        try {
            $err = error_get_last();
            if (!is_array($err) || !in_array($err['type'], self::fatal_types(), true)) {
                return;
            }
            self::$fatalSeen = true;
            if (self::$wpHandled !== null && self::$wpHandled['message'] === $err['message']) {
                return; // déjà mise en file par le filtre WordPress
            }
            $event = self::fatal_event($err, false);
            if ($event !== null) {
                self::enqueue($event);
            }
        } catch (Throwable $e) {
            // Un gestionnaire de fin de requête ne doit jamais lever.
        }
    }

    /** Événement d'ingestion pour une erreur fatale de la requête. */
    private static function fatal_event(array $err, $recoveryMode)
    {
        if (!class_exists('Berlioz_Settings') || Berlioz_Settings::browser_token() === '') {
            return null; // connecteur non rattaché
        }
        $message = isset($err['message']) ? (string) $err['message'] : '';
        if ($message === '') {
            return null;
        }
        $file = isset($err['file']) ? (string) $err['file'] : '';
        $line = isset($err['line']) ? (int) $err['line'] : 0;
        $trace = null;
        $pos = strpos($message, "\nStack trace:");
        if ($pos !== false) {
            $trace = substr($message, $pos + 1);
            $message = substr($message, 0, $pos);
        }

        return self::build_event(array(
            'source' => $recoveryMode ? 'recovery_mode' : 'fatal',
            'type' => self::type_name((int) $err['type']),
            'message' => $message,
            'file' => $file,
            'line' => $line,
            'trace' => $trace,
            'severity' => 'fatal',
            'timestamp' => date('c'),
            'request' => self::request_context(),
            'recovery_mode' => (bool) $recoveryMode,
        ));
    }

    /* ------------------------------------------------------------------ */
    /* Journal de débogage                                                */
    /* ------------------------------------------------------------------ */

    /**
     * Découpe un morceau de debug.log en entrées. Une entrée commence par
     * « [date] » ; les lignes suivantes (pile d'appels) lui sont rattachées.
     * Méthode pure.
     *
     * @param string $chunk  contenu lu à partir de $offset
     * @param int    $offset position du début de $chunk dans le fichier
     * @param bool   $atEof  vrai si $chunk va jusqu'à la fin du fichier
     *
     * @return array{entries: array, end: int} entries = [{start, end, text}],
     *         end = position après la dernière entrée complète
     */
    public static function split_entries($chunk, $offset, $atEof)
    {
        $entries = array();
        $len = strlen($chunk);
        $pos = 0;
        $current = null;
        $end = $offset;
        while ($pos < $len) {
            $nl = strpos($chunk, "\n", $pos);
            if ($nl === false) {
                // Ligne incomplète (écriture en cours) : relue au passage
                // suivant. Si c'est le début d'une nouvelle entrée, la
                // précédente est forcément complète.
                if ($current !== null && preg_match(self::ENTRY_START, substr($chunk, $pos))) {
                    $entries[] = $current;
                    $end = $current['end'];
                    $current = null;
                }
                break;
            }
            $line = substr($chunk, $pos, $nl - $pos);
            $isStart = (bool) preg_match(self::ENTRY_START, $line);
            if ($isStart) {
                if ($current !== null) {
                    $entries[] = $current;
                    $end = $current['end'];
                }
                $current = array('start' => $offset + $pos, 'end' => $offset + $nl + 1, 'text' => rtrim($line, "\r"));
            } elseif ($current !== null) {
                $current['text'] .= "\n" . rtrim($line, "\r");
                $current['end'] = $offset + $nl + 1;
            } else {
                $end = $offset + $nl + 1; // reste d'une entrée déjà traitée
            }
            $pos = $nl + 1;
        }
        // La dernière entrée n'est sûre qu'en fin de fichier (sa pile d'appels
        // peut se poursuivre au-delà du morceau lu).
        if ($current !== null && $atEof && $pos >= $len) {
            $entries[] = $current;
            $end = $current['end'];
        } elseif ($current !== null && !$atEof && $entries === array()) {
            // Entrée plus grosse que le morceau lu : prise telle quelle pour
            // ne jamais bloquer la lecture.
            $entries[] = $current;
            $end = $current['end'];
        }

        return array('entries' => $entries, 'end' => $end);
    }

    /**
     * Analyse une entrée de debug.log. Ne retient que les erreurs : fatales,
     * d'analyse, récupérables, et les erreurs de base de données WordPress.
     * Avertissements, notices et dépréciations sont ignorés. Méthode pure.
     *
     * @return array|null {type, severity, message, file, line, trace, timestamp}
     */
    public static function parse_entry($text)
    {
        if (!preg_match('/^\[(?<date>[^\]]+)\]\s+(?<rest>.*)$/s', $text, $m)) {
            return null;
        }
        $rest = $m['rest'];
        $type = null;
        $severity = 'error';
        if (preg_match('/^PHP (?<kind>Fatal error|Parse error|Recoverable fatal error|Catchable fatal error):\s+(?<msg>.*)$/s', $rest, $k)) {
            $type = $k['kind'];
            $severity = 'fatal';
            $message = $k['msg'];
        } elseif (preg_match('/^WordPress database error\s+(?<msg>.*)$/s', $rest, $k)) {
            $type = 'Database error';
            $message = $k['msg'];
        } else {
            return null;
        }

        $trace = null;
        $pos = strpos($message, "\nStack trace:");
        if ($pos !== false) {
            $trace = substr($message, $pos + 1);
            $message = substr($message, 0, $pos);
        }
        $message = trim($message);
        $file = '';
        $line = 0;
        if (preg_match('/ in (\/[^\n]+?\.(?:php|phtml|inc))(?::(\d+)| on line (\d+))/', $message . "\n" . (string) $trace, $f)) {
            $file = $f[1];
            $line = (int) (isset($f[3]) && $f[3] !== '' ? $f[3] : $f[2]);
        }
        $ts = strtotime(str_replace('-', ' ', $m['date']));

        return array(
            'type' => $type,
            'severity' => $severity,
            'message' => $message,
            'file' => $file,
            'line' => $line,
            'trace' => $trace,
            'timestamp' => date('c', ($ts !== false) ? $ts : time()),
        );
    }

    /**
     * Extension mise en cause, déduite d'un chemin : « plugin:<slug> »,
     * « mu-plugin:<slug> », « theme:<slug> », « core » ou null. Méthode pure.
     */
    public static function component_from_path($file)
    {
        $file = str_replace('\\', '/', (string) $file);
        if ($file === '') {
            return null;
        }
        if (preg_match('#/(?:wp-content|app)/plugins/([^/]+)#', $file, $m)) {
            return 'plugin:' . preg_replace('/\.php$/', '', $m[1]);
        }
        if (preg_match('#/(?:wp-content|app)/mu-plugins/([^/]+)#', $file, $m)) {
            return 'mu-plugin:' . preg_replace('/\.php$/', '', $m[1]);
        }
        if (preg_match('#/(?:wp-content|app)/themes/([^/]+)#', $file, $m)) {
            return 'theme:' . $m[1];
        }
        if (preg_match('#/(?:wp-admin|wp-includes)/#', $file)) {
            return 'core';
        }

        return null;
    }

    /** Slug d'extension seul (pour additional_context.plugin). */
    public static function plugin_slug_from_path($file)
    {
        $component = self::component_from_path($file);
        if ($component === null || $component === 'core') {
            return $component;
        }

        return substr($component, strpos($component, ':') + 1);
    }

    /* ------------------------------------------------------------------ */
    /* Envoi                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Vide la file puis lit la suite du journal ; 20 événements au plus.
     * Position et file n'avancent que sur succès d'envoi.
     *
     * @return array{sent: int, failed: bool}
     */
    public static function forward(Berlioz_Api_Client $client)
    {
        $budget = self::MAX_EVENTS_PER_RUN;
        $sent = 0;

        // 1. File des erreurs fatales.
        $queue = self::read_state('queue');
        while ($queue !== array() && $budget > 0) {
            $event = $queue[0];
            if (!self::seen_recently($event['error_hash'])) {
                $res = $client->ingest($event);
                if (empty($res['ok'])) {
                    self::write_state('queue', $queue);

                    return array('sent' => $sent, 'failed' => true);
                }
                self::mark_seen($event['error_hash']);
                ++$sent;
                --$budget;
            }
            array_shift($queue);
        }
        self::write_state('queue', $queue);

        // 2. Journal de débogage.
        $path = class_exists('Berlioz_Security') ? Berlioz_Security::debug_log_path() : '';
        if ($budget <= 0 || $path === '' || !@is_file($path) || !@is_readable($path)) {
            return array('sent' => $sent, 'failed' => false);
        }
        $size = (int) @filesize($path);
        $offsets = self::read_state('offsets');
        $key = md5($path);
        $offset = isset($offsets[$key]['pos']) ? (int) $offsets[$key]['pos'] : null;
        if ($offset === null) {
            $offset = ($size > self::FIRST_READ_MAX) ? $size : 0;
        }
        if ($offset > $size) {
            $offset = 0; // journal vidé ou remplacé
        }
        if ($offset < $size) {
            $fh = @fopen($path, 'rb');
            if ($fh !== false) {
                fseek($fh, $offset);
                $chunk = (string) fread($fh, self::MAX_READ_BYTES);
                fclose($fh);
                $atEof = ($offset + strlen($chunk)) >= $size;
                $split = self::split_entries($chunk, $offset, $atEof);
                $newOffset = $split['end'];
                foreach ($split['entries'] as $entry) {
                    if ($budget <= 0) {
                        $newOffset = $entry['start'];
                        break;
                    }
                    $parsed = self::parse_entry($entry['text']);
                    if ($parsed === null) {
                        continue;
                    }
                    $event = self::build_event(array_merge($parsed, array('source' => 'debug_log')));
                    if (self::seen_recently($event['error_hash'])) {
                        continue;
                    }
                    $res = $client->ingest($event);
                    if (empty($res['ok'])) {
                        $newOffset = $entry['start']; // rejoué au passage suivant
                        $offsets[$key] = array('pos' => $newOffset, 'path' => $path);
                        self::write_state('offsets', $offsets);

                        return array('sent' => $sent, 'failed' => true);
                    }
                    self::mark_seen($event['error_hash']);
                    ++$sent;
                    --$budget;
                }
                $offset = $newOffset;
            }
        }
        $offsets[$key] = array('pos' => $offset, 'path' => $path);
        self::write_state('offsets', $offsets);

        return array('sent' => $sent, 'failed' => false);
    }

    /**
     * Événement au format de /api/v1/ingest (méthode pure hors contexte WP).
     *
     * @param array $d {source, type, message, file, line, trace?, severity, timestamp, request?, recovery_mode?}
     */
    public static function build_event(array $d)
    {
        $message = (string) $d['message'];
        $file = isset($d['file']) ? (string) $d['file'] : '';
        $line = isset($d['line']) ? (int) $d['line'] : 0;
        $type = (string) $d['type'];
        // Empreinte sans le type : la même erreur vue par le gestionnaire de
        // WordPress (E_ERROR) puis dans debug.log (« Fatal error ») est dédoublonnée.
        $hash = hash('sha256', (string) $d['severity'] . '|' . $message . '|' . $file . '|' . $line);
        $trace = isset($d['trace']) && $d['trace'] !== null ? substr((string) $d['trace'], 0, self::MAX_TRACE) : null;
        if ($trace === null && $file !== '') {
            $trace = $file . ':' . $line;
        }
        $wpVersion = isset($GLOBALS['wp_version']) ? (string) $GLOBALS['wp_version'] : null;
        $siteUrl = function_exists('home_url') ? (function_exists('is_multisite') && is_multisite() ? get_home_url(get_main_site_id(), '/') : home_url('/')) : '';

        $event = array(
            'timestamp' => isset($d['timestamp']) ? (string) $d['timestamp'] : date('c'),
            'error_id' => 'wp_' . substr($hash, 0, 16),
            'microservice' => 'wordpress',
            'error_category' => ($d['severity'] === 'fatal') ? 'critical' : 'error',
            'error_hash' => $hash,
            'exception' => array(
                'type' => $type,
                'message' => substr($message, 0, self::MAX_MESSAGE),
                'traceback' => $trace,
            ),
            'environment' => array(
                'wordpress_version' => $wpVersion,
                'php_version' => PHP_VERSION,
                'shop_url' => $siteUrl,
            ),
            'additional_context' => array(
                'blog_id' => function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1,
                'file' => $file,
                'line' => $line,
                'plugin' => self::plugin_slug_from_path($file),
                'component' => self::component_from_path($file),
                'severity' => (string) $d['severity'],
                'source' => (string) $d['source'],
                'recovery_mode' => !empty($d['recovery_mode']),
            ),
        );
        if (!empty($d['request'])) {
            $event['request'] = $d['request'];
        }

        return $event;
    }

    private static function request_context()
    {
        $host = isset($_SERVER['HTTP_HOST']) ? (string) $_SERVER['HTTP_HOST'] : '';
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $path = (string) strtok($uri, '?');

        return array(
            'method' => isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : 'CLI',
            // Pas de chaîne de requête : elle peut porter des données personnelles.
            'url' => $host !== '' ? $scheme . '://' . $host . $path : '',
            'path' => $path,
        );
    }

    /* ------------------------------------------------------------------ */
    /* État (file, positions, dédoublonnage)                              */
    /* ------------------------------------------------------------------ */

    private static function enqueue(array $event)
    {
        $queue = self::read_state('queue');
        foreach ($queue as $queued) {
            if ($queued['error_hash'] === $event['error_hash']) {
                return;
            }
        }
        $queue[] = $event;
        if (count($queue) > self::MAX_QUEUE) {
            $queue = array_slice($queue, -self::MAX_QUEUE);
        }
        self::write_state('queue', $queue);
    }

    private static function state_path($name)
    {
        return Berlioz_Util::data_dir() . '/errcap_' . $name . '.json';
    }

    private static function read_state($name)
    {
        $path = self::state_path($name);
        if (!is_file($path)) {
            return array();
        }
        $data = json_decode((string) @file_get_contents($path), true);

        return is_array($data) ? $data : array();
    }

    private static function write_state($name, array $data)
    {
        @file_put_contents(self::state_path($name), json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), LOCK_EX);
    }

    private static function seen_recently($hash)
    {
        $seen = self::read_state('seen');

        return isset($seen[$hash]) && (time() - (int) $seen[$hash]) < self::DEDUP_TTL;
    }

    private static function mark_seen($hash)
    {
        $seen = self::read_state('seen');
        $now = time();
        $seen[$hash] = $now;
        foreach ($seen as $h => $ts) {
            if (($now - (int) $ts) >= self::DEDUP_TTL) {
                unset($seen[$h]);
            }
        }
        self::write_state('seen', $seen);
    }
}
