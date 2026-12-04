<?php
/**
 * Berlioz Dev — vérification HMAC des requêtes entrantes de la plateforme.
 *
 * Schéma (identique au module PrestaShop 1.4.0) :
 *   X-Berlioz-Signature-V2 = HMAC-SHA256(timestamp . "." . nonce . "." . corpsBrut, secret de rappel)
 * avec X-Berlioz-Timestamp en secondes Unix, toléré à ±300 s, et
 * X-Berlioz-Nonce (32 hex) à usage unique : Berlioz_Nonce_Store refuse un
 * nonce déjà vu, une requête interceptée ne peut donc pas être rejouée.
 * L'ancienne signature sans nonce n'est plus acceptée par la REST. Le secret de
 * rappel est généré par le connecteur et transmis à la plateforme au
 * heartbeat (la plateforme ne stocke qu'un hash de la clé API et ne peut donc
 * pas signer avec).
 *
 * Classe volontairement pure (aucune dépendance WordPress), testée seule.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Auth
{
    /** Tolérance d'horloge par défaut, en secondes. */
    const TOLERANCE = 300;

    /** Signature attendue pour un couple timestamp / corps. */
    public static function compute_signature($timestamp, $rawBody, $secret)
    {
        return hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
    }

    /** Signature avec nonce : HMAC-SHA256(timestamp . "." . nonce . "." . corps). */
    public static function compute_signature_v2($timestamp, $nonce, $rawBody, $secret)
    {
        return hash_hmac('sha256', $timestamp . '.' . $nonce . '.' . $rawBody, $secret);
    }

    /**
     * Comme verify(), avec un nonce de 32 hex couvert par la signature. Son
     * unicité est vérifiée à part (Berlioz_Nonce_Store).
     */
    public static function verify_v2($timestamp, $nonce, $signature, $rawBody, $secret, $now = null, $tolerance = self::TOLERANCE)
    {
        if ($nonce === null || !preg_match('/^[0-9a-f]{32}$/', (string) $nonce)) {
            return false;
        }
        if ($timestamp === null || $signature === null || !is_string($secret) || $secret === '') {
            return false;
        }
        if (!self::fresh($timestamp, $now, $tolerance)) {
            return false;
        }
        $expected = self::compute_signature_v2((string) $timestamp, (string) $nonce, (string) $rawBody, $secret);

        return hash_equals($expected, strtolower(trim((string) $signature)));
    }

    private static function fresh($timestamp, $now, $tolerance)
    {
        $timestamp = (string) $timestamp;
        if (!preg_match('/^\d{1,20}$/', $timestamp)) {
            return false;
        }
        $now = ($now !== null) ? (int) $now : time();

        return abs($now - (int) $timestamp) <= $tolerance;
    }

    /**
     * Vrai uniquement si le timestamp est numérique et dans la fenêtre, et si
     * la signature correspond (comparaison à temps constant).
     *
     * @param string|null $timestamp en-tête X-Berlioz-Timestamp
     * @param string|null $signature en-tête X-Berlioz-Signature (hex)
     * @param string      $rawBody   corps brut de la requête
     * @param string      $secret    secret de rappel (64 hex)
     * @param int|null    $now       horloge injectable (tests)
     */
    public static function verify($timestamp, $signature, $rawBody, $secret, $now = null, $tolerance = self::TOLERANCE)
    {
        if ($timestamp === null || $signature === null || !is_string($secret) || $secret === '') {
            return false;
        }
        $timestamp = (string) $timestamp;
        if (!preg_match('/^\d{1,20}$/', $timestamp)) {
            return false;
        }
        $now = ($now !== null) ? (int) $now : time();
        if (abs($now - (int) $timestamp) > $tolerance) {
            return false;
        }
        $expected = self::compute_signature($timestamp, (string) $rawBody, $secret);

        return hash_equals($expected, strtolower(trim((string) $signature)));
    }
}
