<?php
/**
 * HMAC entrant (Berlioz_Auth) et chiffrement des secrets (Berlioz_Crypto).
 * Exécution : php tests/test_auth.php
 */
require __DIR__ . '/bootstrap.php';
berlioz_require('util');
berlioz_require('auth');
berlioz_require('crypto');
berlioz_require('nonce-store');

$secret = str_repeat('ab', 32);
$body = '{"action":"ping"}';
$now = 1795990000;
$ts = (string) $now;
$sig = hash_hmac('sha256', $ts . '.' . $body, $secret);

/* ---------------- HMAC ---------------- */

check('signature calculée = HMAC-SHA256(ts . "." . corps)', Berlioz_Auth::compute_signature($ts, $body, $secret) === $sig);
check('requête valide acceptée', Berlioz_Auth::verify($ts, $sig, $body, $secret, $now));
check('signature en majuscules et espaces acceptée', Berlioz_Auth::verify($ts, ' ' . strtoupper($sig) . ' ', $body, $secret, $now));
check('corps modifié refusé', !Berlioz_Auth::verify($ts, $sig, $body . ' ', $secret, $now));
check('mauvais secret refusé', !Berlioz_Auth::verify($ts, $sig, $body, str_repeat('cd', 32), $now));
check('secret vide refusé (aucun heartbeat encore)', !Berlioz_Auth::verify($ts, $sig, $body, '', $now));
check('en-têtes absents refusés', !Berlioz_Auth::verify(null, $sig, $body, $secret, $now) && !Berlioz_Auth::verify($ts, null, $body, $secret, $now));
check('horodatage à +300 s accepté', Berlioz_Auth::verify($ts, $sig, $body, $secret, $now + 300));
check('horodatage à +301 s refusé', !Berlioz_Auth::verify($ts, $sig, $body, $secret, $now + 301));
check('horodatage à -301 s refusé', !Berlioz_Auth::verify($ts, $sig, $body, $secret, $now - 301));
$tsBad = $ts . 'x';
check('horodatage non numérique refusé', !Berlioz_Auth::verify($tsBad, hash_hmac('sha256', $tsBad . '.' . $body, $secret), $body, $secret, $now));
check('horodatage négatif refusé', !Berlioz_Auth::verify('-1', hash_hmac('sha256', '-1.' . $body, $secret), $body, $secret, $now));
// Signature d'un autre horodatage rejouée avec l'horodatage courant.
$sigOld = hash_hmac('sha256', ($now - 1000) . '.' . $body, $secret);
check('signature rejouée avec un autre horodatage refusée', !Berlioz_Auth::verify($ts, $sigOld, $body, $secret, $now));
check('corps vide signé accepté', Berlioz_Auth::verify($ts, hash_hmac('sha256', $ts . '.', $secret), '', $secret, $now));

/* ---------------- Chiffrement ---------------- */

Berlioz_Crypto::set_key_material('cle-de-test-1');
$plain = 'bw_live_0123456789abcdef';
$enc = Berlioz_Crypto::encrypt($plain);
check('chiffré préfixé GCM', strpos($enc, Berlioz_Crypto::PREFIX_GCM) === 0, $enc);
check('ne contient pas la clé en clair', strpos($enc, $plain) === false);
check('aller-retour', Berlioz_Crypto::decrypt($enc) === $plain);
check('deux chiffrements différents (IV aléatoire)', Berlioz_Crypto::encrypt($plain) !== $enc);
$raw = base64_decode(substr($enc, strlen(Berlioz_Crypto::PREFIX_GCM)));
$raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);
check('chiffré altéré -> vide', Berlioz_Crypto::decrypt(Berlioz_Crypto::PREFIX_GCM . base64_encode($raw)) === '');
Berlioz_Crypto::set_key_material('cle-de-test-2');
check('sels changés -> vide (clé à ressaisir)', Berlioz_Crypto::decrypt($enc) === '');
Berlioz_Crypto::set_key_material('cle-de-test-1');
check('valeur sans préfixe relue telle quelle', Berlioz_Crypto::decrypt('bw_ancienne') === 'bw_ancienne');
check('vide reste vide', Berlioz_Crypto::encrypt('') === '' && Berlioz_Crypto::decrypt('') === '');

// Repli CBC + HMAC (forme relue même si GCM est disponible).
$iv = random_bytes(16);
$k = new ReflectionMethod('Berlioz_Crypto', 'key');
$k->setAccessible(true);
$cipher = openssl_encrypt($plain, 'aes-256-cbc', $k->invoke(null, 'enc'), OPENSSL_RAW_DATA, $iv);
$mac = hash_hmac('sha256', $iv . $cipher, $k->invoke(null, 'mac'), true);
$cbc = Berlioz_Crypto::PREFIX_CBC . base64_encode($iv . $mac . $cipher);
check('repli CBC relu', Berlioz_Crypto::decrypt($cbc) === $plain);
$badMac = Berlioz_Crypto::PREFIX_CBC . base64_encode($iv . str_repeat("\0", 32) . $cipher);
check('repli CBC : HMAC faux refusé', Berlioz_Crypto::decrypt($badMac) === '');

/* ---------------- Signature avec nonce (1.1.0) ---------------- */

$nonce = str_repeat('c', 32);
$sig2 = Berlioz_Auth::compute_signature_v2($ts, $nonce, $body, $secret);
check('signature avec nonce acceptée', Berlioz_Auth::verify_v2($ts, $nonce, $sig2, $body, $secret, $now));
check('nonce modifié refusé', !Berlioz_Auth::verify_v2($ts, str_repeat('d', 32), $sig2, $body, $secret, $now));
check('sans nonce refusé', !Berlioz_Auth::verify_v2($ts, null, $sig2, $body, $secret, $now));
check('ancienne signature sans nonce refusée', !Berlioz_Auth::verify_v2($ts, $nonce, $sig, $body, $secret, $now));
check('horodatage hors fenêtre refusé', !Berlioz_Auth::verify_v2($ts, $nonce, $sig2, $body, $secret, $now + 301));

$nonceDir = sys_get_temp_dir() . '/berlioz_wp_nonces_' . bin2hex(random_bytes(4));
mkdir($nonceDir, 0755, true);
$store = new Berlioz_Nonce_Store($nonceDir);
check('premier usage du nonce accepté', $store->claim($nonce, $now));
check('nonce rejoué refusé', !$store->claim($nonce, $now + 5));
touch($nonceDir . '/' . $nonce, $now - 1000);
$store->claim(str_repeat('e', 32), $now);
check('nonce expiré purgé', !file_exists($nonceDir . '/' . $nonce));

berlioz_finish();
