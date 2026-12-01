<?php
/**
 * Berlioz Dev — accès base de données, mince couche au-dessus de $wpdb.
 *
 * Même interface que le Db de PrestaShop utilisée par le module (executeS,
 * execute, getValue), ce qui permet de reprendre tel quel l'export et les
 * correctifs, et de les tester avec une base simulée (Berlioz_Db::set_instance).
 *
 * Différence volontaire avec $wpdb : une erreur SQL LÈVE une exception au lieu
 * de renvoyer false. Sans cela, un lot en échec serait pris pour la fin d'une
 * table pendant l'export (perte de lignes silencieuse).
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Db
{
    /** @var object|null instance courante (Berlioz_Db ou simulation) */
    private static $instance = null;

    public static function instance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /** Pour les tests : remplace l'accès base. */
    public static function set_instance($instance)
    {
        self::$instance = $instance;
    }

    /** Préfixe des tables de l'installation ($wpdb->base_prefix). */
    public function prefix()
    {
        global $wpdb;

        return isset($wpdb->base_prefix) ? (string) $wpdb->base_prefix : 'wp_';
    }

    /** Jeu de caractères de la connexion (pour l'en-tête du dump). */
    public function charset()
    {
        global $wpdb;
        $charset = (isset($wpdb->charset) && $wpdb->charset !== '') ? (string) $wpdb->charset : 'utf8mb4';

        return preg_match('/^[a-z0-9_]+$/i', $charset) ? $charset : 'utf8mb4';
    }

    /**
     * Lignes d'un SELECT / SHOW (tableaux associatifs).
     *
     * @return array
     */
    public function executeS($sql)
    {
        global $wpdb;
        $suppress = $wpdb->suppress_errors(true);
        $rows = $wpdb->get_results($sql, ARRAY_A);
        $error = (string) $wpdb->last_error;
        $wpdb->suppress_errors($suppress);
        if ($error !== '') {
            throw new RuntimeException('SQL : ' . $error);
        }
        // $wpdb garde le dernier résultat en mémoire : on le libère.
        $wpdb->flush();

        return is_array($rows) ? $rows : array();
    }

    /**
     * Instruction quelconque ; lève une exception en cas d'erreur.
     *
     * @return bool
     */
    public function execute($sql)
    {
        global $wpdb;
        $suppress = $wpdb->suppress_errors(true);
        $result = $wpdb->query($sql);
        $error = (string) $wpdb->last_error;
        $wpdb->suppress_errors($suppress);
        if ($result === false || $error !== '') {
            throw new RuntimeException('SQL : ' . ($error !== '' ? $error : 'échec'));
        }

        return true;
    }

    /** Première colonne de la première ligne, null si aucune. */
    public function getValue($sql)
    {
        global $wpdb;
        $suppress = $wpdb->suppress_errors(true);
        $value = $wpdb->get_var($sql);
        $error = (string) $wpdb->last_error;
        $wpdb->suppress_errors($suppress);
        if ($error !== '') {
            throw new RuntimeException('SQL : ' . $error);
        }

        return $value;
    }

    /** Échappement d'une chaîne pour un littéral entre apostrophes. */
    public function escape($value)
    {
        global $wpdb;

        return $wpdb->_real_escape((string) $value);
    }
}
