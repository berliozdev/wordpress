# Berlioz Dev — extension WordPress (connecteur)

Connecteur installé chez le client pour la maintenance de sites par agent IA
(**Tanguy**). Pendant WordPress du module PrestaShop `berliozdev` : il parle
**exactement le même protocole** (mêmes endpoints plateforme, même HMAC,
même export par étapes, mêmes formats de réponse). Seuls diffèrent le contenu
de l'inventaire, les chemins protégés et les actions propres au CMS. Contrat
commun : `../WORDPRESS_CONTRAT.md`.

- **Cible** : WordPress **5.6 à 7.x** (essai réel sur 7.1.4 → 7.1.5), PHP
  **7.2 à 8.4** (essai réel en 8.1), multisite (configuration réseau).
- **Plateforme** : `https://api.berlioz.dev` (préfixe `/api/v1`).
- Aucune dépendance Composer, aucun `exec()`, aucun `mysqldump` : pensé pour
  l'hébergement mutualisé. Écritures de fichiers directes, comme le module ;
  `WP_Filesystem` n'est utilisé que par les Upgraders de WordPress (forcé en
  mode `direct` quand PHP peut écrire).

## Construction du zip

```bash
./build.sh            # ou PHP=/chemin/php ./build.sh
```

Produit `berlioz-dev.zip` (dossier `berlioz-dev/` à la racine du zip, chemin
attendu par l'installeur d'extensions et par `Plugin_Upgrader`) après un
`php -l` de chaque fichier. `php -l` ne vérifie que la version locale : avant
de livrer, contrôler aussi PHP 7.2 :

```bash
phpcs --standard=PHPCompatibility --runtime-set testVersion 7.2- berlioz-dev
```

## Tests

```bash
tests/run.sh          # ou PHP=/chemin/php tests/run.sh ; un test seul : php tests/test_auth.php
```

Tests autonomes (aucun WordPress, base simulée dans `tests/bootstrap.php`) :

| fichier | couvre |
|---|---|
| `test_auth.php` | HMAC entrant (fenêtre ±300 s, rejeu, casse), chiffrement GCM et repli CBC+HMAC |
| `test_changeset_paths.php` | validation des chemins (traversée, liens, `.git`, données, `wp-config.php`, `../wp-config.php`, contenu externe Bedrock), `patch_block`, dérive 409, sauvegarde, retour arrière sur échec du health check et du SQL, `file_hashes` |
| `test_dump_escaping.php` | échappement mysqldump (binaire compris), découpage des INSERT à 4 Mo, keyset entier/texte, offset, tables recréées vides, export complet par étapes (membres gzip concaténés, upload en échec rejoué, tmp perdu reconstruit à l'identique, ni perte ni doublon), exclusions de l'export du code |
| `test_debug_log.php` | découpage de `debug.log` (piles multi-lignes, ligne en cours d'écriture), analyse (fatales, analyse, base ; avertissements ignorés), extension mise en cause, format d'ingestion, position avancée sur succès seulement, 20 événements par passage, rotation |
| `test_security.php` | algorithmes d'empreinte (`$wp$2y$`, phpass, md5), connexions au format compact, appareil, IP derrière proxy, fichiers sensibles, verdict du health check |
| `test_ip_block_core.php` | bloc `# BEGIN Berlioz IP` à côté du bloc WordPress, redirection externe, politique de version du cœur |

## Installation

1. **Extensions → Ajouter → Téléverser** `berlioz-dev.zip`, activer (activation
   réseau en multisite : l'en-tête porte `Network: true`).
2. **Réglages → Berlioz Dev** (Réglages du réseau en multisite) : clé API
   `bw_...`, URL de plateforme préremplie.
3. **« Enregistrer et tester la connexion »** : heartbeat immédiat, résultat
   affiché.

L'activation génère le secret de rappel, le sous-dossier aléatoire des données
et planifie la tâche WP-Cron `berlioz_dev_heartbeat` (horaire).

### Options

Dans `wp_options` (en multisite : options de réseau, `get_site_option`) :
`berlioz_dev_api_key` et `berlioz_dev_callback_secret` (chiffrés),
`berlioz_dev_platform_url`, `berlioz_dev_last_heartbeat`,
`berlioz_dev_last_hb_status`, `berlioz_dev_last_errorscan`,
`berlioz_dev_browser_token` (sha256 de la clé, en clair), `berlioz_dev_data_key`
(sous-dossier aléatoire), `berlioz_dev_admin_ips` (connexions, format compact
du module). Méta utilisateur : `berlioz_dev_last_login`,
`berlioz_dev_password_changed`, `berlioz_dev_locked_roles` (pour
`unlock_user`).

### Chiffrement de la clé API et du secret de rappel

AES-256-GCM (`encg1:` + base64(iv 12 | tag 16 | chiffré)), repli AES-256-CBC +
HMAC-SHA256 (`encc1:`), clés dérivées par HMAC de `AUTH_KEY` et
`SECURE_AUTH_SALT` (à défaut `wp_salt('secure_auth')`). Sans OpenSSL : en
clair. Si les sels de `wp-config.php` changent : clé API à ressaisir, secret de
rappel régénéré et retransmis au heartbeat suivant.

## Fonctionnement

### Heartbeat + inventaire

`POST /api/v1/connector/heartbeat`, en-tête `X-Api-Key`, corps :

```json
{
  "connector_version": "1.0.0",
  "inventory": { "...": "..." },
  "callback": {
    "url": "https://site.example/?rest_route=/berlioz/v1/api",
    "secret": "<secret de rappel, 64 hex>"
  }
}
```

Déclenché par le trafic, **au plus 1×/heure** (action `shutdown`, après
`fastcgi_finish_request()` quand PHP-FPM est là : le visiteur n'attend pas),
créneau réservé avant l'envoi ; tâche WP-Cron horaire en secours. Rien ne part
pendant une requête en erreur fatale ni pendant une commande de la plateforme.

### Inventaire

Clés neutres (communes aux deux connecteurs) :

| clé | valeur |
|---|---|
| `connector` | `{name:"berlioz-dev", version, platform:"wordpress"}` |
| `platform` | `"wordpress"` |
| `cms_version`, `wordpress_version` | `get_bloginfo('version')` |
| `php_version`, `php_extensions`, `mysql_version` (`SELECT VERSION()`), `db_prefix` (`$wpdb->base_prefix`) | |
| `modules` | extensions `[{name:<slug>, file, title, version, active, network_active, mu, auto_update, update_available}]` ; slug = dossier, ou nom de fichier sans `.php` ; `active` = active sur au moins un site ; extensions *must-use* avec `mu:true` |
| `theme` | thème actif du site principal `{name:<slug>, title, version, parent}` |
| `themes` | `[{name, title, version, active, parent, auto_update, update_available}]` (`active` = en service sur un site, thème parent compris) |
| `shops` | `[{id_shop:<blog_id>, name, url, active}]` (actif = ni supprimé, ni archivé, ni spam) |
| `multishop` | `is_multisite()` |
| `shop_url` | `home_url` du site principal |
| `activity` **et** `activity_24h` | `{orders, customers, messages}` sur 24 h, même contenu sous les deux noms (le module PrestaShop envoie `activity_24h`) : commandes WooCommerce (HPOS ou `shop_order`, `null` sans WooCommerce actif), comptes créés, commentaires |
| `disk_free_bytes`, `disk_total_bytes`, `db_size_bytes`, `server`, `timestamp` | comme le module |
| `composer_lock` | gzip+base64 de `composer.lock` à la racine (ou 1–2 niveaux au-dessus s'il mentionne WordPress, cas Bedrock), sinon `null` |
| `security` | ci-dessous |

Clés propres à WordPress : `woocommerce` (`{version, active}` ou `null`),
`core_auto_updates` (`minor`/`major`/`disabled`), `update_core` (version
proposée ou `null`), `drop_ins` (`advanced-cache.php`, `object-cache.php`…),
`permalinks` (structure, `''` = liens simples).

#### Bloc `security`

- `admins` : administrateurs de tous les sites (50 au plus), super-admins,
  gestionnaires WooCommerce : `{id, email, firstname, lastname, login,
  profile:"administrator"|"super_admin"|"shop_manager", super_admin, active:true,
  registered, last_connection, password_changed, hash}` ; `hash` ∈ `bcrypt`
  (`$wp$2y$`, `$2y$`), `phpass`, `md5`, `argon2`, `other` ; jamais l'empreinte.
  `last_connection` / `password_changed` notés par le connecteur (`wp_login`,
  `after_password_reset`, `profile_update` si l'empreinte change,
  `wp_set_password`), `null` avant la première observation.
- `logins` : `[{employee_id, ip, count, last, devices}]`, 30 jours, 100 couples
  au plus, notés à `wp_login` **et** à chaque visite de l'administration par un
  administrateur (une écriture par jour et par couple : couvre les sessions
  « Se souvenir de moi »). IP = `REMOTE_ADDR`, ou première IP de
  `X-Forwarded-For` quand `REMOTE_ADDR` est privée (proxy local).
- `hardening` : `debug_mode`, `debug_display`, `debug_log`, `debug_log_public`
  (requête HEAD en boucle locale sur `wp-content/debug.log`), `display_errors`,
  `ssl_enabled`, `ssl_everywhere` (`force_ssl_admin()`), `file_edit`,
  `xmlrpc_enabled`, `user_enumeration` (`?author=<id>` redirige vers
  `/author/…`, ou `/wp/v2/users` public), `admin_username_admin`,
  `default_table_prefix`, `install_dir:false`, `sensitive_files`,
  `registration_open`, `default_role`, `registration_privileged`
  (inscriptions ouvertes avec un rôle autre que subscriber/customer). Les deux
  vérifications en boucle locale sont mises en cache 12 h (transient réseau).

### Remontée d'erreurs

`POST /api/v1/ingest`, un événement par erreur :

```json
{
  "timestamp": "...", "error_id": "wp_<16 hex>", "microservice": "wordpress",
  "error_category": "critical|error", "error_hash": "sha256",
  "exception": {"type": "Fatal error|E_ERROR|Parse error|Database error…", "message": "...", "traceback": "..."},
  "environment": {"wordpress_version": "...", "php_version": "...", "shop_url": "..."},
  "additional_context": {"blog_id": 1, "file": "...", "line": 42, "plugin": "<slug>",
    "component": "plugin:<slug>|mu-plugin:<slug>|theme:<slug>|core", "severity": "fatal|error",
    "source": "fatal|recovery_mode|debug_log", "recovery_mode": false},
  "request": {"method": "GET", "url": "https://site/chemin", "path": "/chemin"}
}
```

Sources : erreurs fatales de la requête (`register_shutdown_function`), le
gestionnaire d'erreur fatale de WordPress (filtre `wp_php_error_message`,
avec l'extension mise en cause), lecture incrémentale de `WP_DEBUG_LOG`
(fatales, erreurs d'analyse, erreurs de base ; avertissements, notices et
dépréciations ignorés). Les erreurs de la requête sont **mises en file**
(aucun appel réseau dans une page en échec) ; file et journal sont vidés au
plus toutes les 5 minutes et au heartbeat : **20 événements par passage**,
position avancée **sur succès seulement**, dédoublonnage 10 min. L'empreinte
ne dépend pas du type : la même fatale vue par le gestionnaire WordPress et
par `debug.log` n'est envoyée qu'une fois. Journal neuf de plus de 200 Ko : lu
à partir de la fin. La chaîne de requête n'est jamais envoyée.

### Capteur navigateur

Script inline en `wp_footer` (pages publiques seulement), identique au module :
erreurs JS, promesses rejetées, ressources en échec, même origine seulement,
10 envois par page, jeton = sha256 de la clé, vers `/api/v1/ingest-browser`.

## Point d'entrée plateforme

```
POST https://site/?rest_route=/berlioz/v1/api      (URL envoyée au heartbeat)
POST https://site/wp-json/berlioz/v1/api           (équivalent avec permaliens)
```

Joignable depuis n'importe quel site d'un réseau multisite (même secret).

### Sécurité (strictement appliquée)

HMAC identique au module : `X-Berlioz-Timestamp` (±300 s) et
`X-Berlioz-Signature = HMAC-SHA256(timestamp . "." . corpsBrut, secret de
rappel)`, `hash_equals`. La route REST a `permission_callback` à `true` :
l'authentification est le HMAC, vérifié sur le corps brut. Tout refus
(signature absente/fausse, horloge décalée, secret pas encore généré, GET)
reçoit **la réponse de WordPress pour une route inconnue**, à l'identique
(`rest_no_route`, 404, mêmes en-têtes, pas d'en-tête `Allow`). La route et son
espace de noms sont retirés de l'index `/wp-json/`, et `/wp-json/berlioz/v1`
répond 404.

Si une extension ferme l'API REST aux anonymes (`rest_authentication_errors`),
notre route reste ouverte aux requêtes **signées** ; un refus renvoie alors
l'erreur de cette extension, comme toute autre route (indiscernable).

Les commandes s'exécutent sans utilisateur connecté (ID 0), avec
`DONOTCACHEPAGE` posé, et renvoient le détail de l'exception en cas d'erreur
500 (requête authentifiée).

### Actions (champ JSON `action`)

| action | description |
|---|---|
| `ping` | `{ok, module_version, cms:"wordpress", cms_version, wp_version, php_version, shops[]}` |
| `inventory` | `{ok, inventory}` |
| `health` | `{ok, health:{ok, results[]}}` |
| `file_hashes` | `{paths[]}` (100 max) → `{ok, files:[{path, exists, sha256?} \| {path, error}]}` |
| `export_step` | export par étapes (ci-dessous) |
| `apply_changeset` | correctif (ci-dessous) |
| `rollback` | `{changeset_id}` → restauration d'un correctif ; ou `{backup_id}` → sauvegarde d'une mise à jour du cœur (`7.1.4_<ts>`), d'une extension/thème (`plugin_<slug>_<ts>`, `theme_<slug>_<ts>`) ou d'un correctif. Réponse `{ok, rolled_back, previous_version, version, …}` ; 404 `backup_not_found` |
| `block_ips` | `{add?, remove?}` → `{ok, success, blocked[], rejected[], sha256, server_software, applies}` (bloc `# BEGIN Berlioz IP` en tête du `.htaccess` de `get_home_path()`, `applies=false` hors Apache/LiteSpeed) |
| `integrity_scan` | ci-dessous |
| `upgrade_module` | ci-dessous |
| `core_upgrade_probe` / `core_upgrade_run` / `core_upgrade_status` | ci-dessous (actions directes ; aussi acceptées comme `backoffice_op`) |
| `backoffice_op` | `{op, params}` ci-dessous |
| `sitemap_setup` / `sitemap_status` | statut du sitemap (ci-dessous) |

### Export par étapes (`export_step`)

Reprise fidèle de `BerliozExporter` : même machine à états (JSON dans
`exports/` du dossier de données), mêmes paramètres
`{export_kind:"code"|"db", snapshot_id, upload_urls, budget_seconds}` (5–25 s,
18 par défaut), mêmes réponses `{done:false, progress:{percent, phase,
parts_uploaded}, next_hint, part_index}` / `{done:true, manifest}`, mêmes
`next_hint` (`call_again`, `need_upload_urls`, `retry_upload`,
`busy_retry_later`), même verrou `flock`, même idempotence (position commitée
après upload seulement), même accumulation des parts `.sql.gz` en membres gzip
concaténés journalisés (tmp perdu reconstruit à l'identique), même keyset
(entier ou texte), mêmes lots adaptatifs, même plafond de 4 Mo par INSERT.
`upload_urls` : liste consommée dans l'ordre au sein de l'appel (fournir les
URLs à partir de `part_index`), ou objet `{index: url}` aux clés non
contiguës depuis 0.

**Code** : racine `ABSPATH`. Si `WP_CONTENT_DIR` est hors de `ABSPATH`
(Bedrock), il est exporté sous `wp-content/` (et le `wp-content` éventuel de
`ABSPATH` ignoré) ; le manifest le signale (`content_dir_external`).
Exclusions par défaut (surchargées par `code_excludes` de
`GET /api/v1/connector/config`, un `*` final valant préfixe de nom) :
`wp-content/uploads`, `wp-content/cache`, `wp-content/upgrade`,
`wp-content/upgrade-temp-backup`, `wp-content/backups*`,
`wp-content/ai1wm-backups`, `wp-content/updraft`,
`wp-content/uploads/berlioz-dev`, `wp-content/debug.log`, `.git`,
`node_modules` (+ `.git`/`.svn`/`node_modules` à toute profondeur, liens
ignorés). Le dossier de données est toujours exclu. Manifest code :
`{export_kind, snapshot_id, format:"zip", platform:"wordpress", root,
content_dir_external, total_files, total_source_bytes, parts[], excludes,
cms_version, wordpress_version, generated_at}`.

**Base** : tables portant `$wpdb->base_prefix` (sites du réseau compris).
Tables **recréées vides** (structure seule ; noms sans préfixe, sans la casse,
aussi après le `N_` d'un site de réseau ; surchargées par `db_exclude_tables`) :
`woocommerce_sessions`, `wc_sessions`, `actionscheduler_logs`, `wfHits`,
`wfLogins`, `wfBlockedIPLog`, `wfLiveTrafficHuman`, `redirection_404`,
`redirection_logs`, `yoast_seo_links`. En-tête `SET NAMES <charset de $wpdb>`.
Une erreur SQL lève une exception (jamais prise pour une fin de table). Manifest
base : `{export_kind, snapshot_id, format:"sql.gz", platform, db_prefix,
tables:[{name, rows, structure_only?}], excluded_tables,
structure_only_tables, parts[], shops, db_version (option db_version),
cms_version, wordpress_version, generated_at}`.

## Correctifs (`apply_changeset`)

Même charge utile et mêmes réponses que le module
(`{ok, applied:{files,sql}, health, rolled_back}`, 409 `drift_detected`, 400
`invalid_files` / `invalid_base64` / `missing_content`, 502
`download_failed`, 500 + `rolled_back:true`), actions `replace`, `create`,
`delete`, `patch_block` (bloc `# BEGIN Berlioz` / `# END Berlioz` posé en tête
du fichier, sans contrôle sha256).

1. **Chemins** relatifs à `ABSPATH` (`wp-content/…` résolu dans
   `WP_CONTENT_DIR` externe), aucun `..`/`.`, ni absolu, ni antislash, ni octet
   nul, ancêtre existant résolu dans la racine, cible non lien. Interdits :
   `.git` (toute profondeur), `wp-content/uploads/berlioz-dev/` (et le dossier
   de données réel), `wp-config.php` sauf `allow_parameters: true`. Seule
   traversée admise : `../wp-config.php`, avec `allow_parameters: true`, et
   seulement si WordPress l'utilise (pas de `wp-config.php` dans `ABSPATH`,
   pas de `wp-settings.php` dans le parent).
2. **Dérive** : `sha256_before` sur chaque fichier (casse indifférente).
3. **Contenus** récupérés avant toute écriture (`content_b64` ou
   `download_url`, 50 Mo).
4. **Sauvegarde** dans `backups/<changeset_id>/` (fichiers + dump des tables
   touchées par le SQL).
5. **Écriture atomique** (`.berlioz.tmp` + `rename`, droits conservés,
   opcache invalidé).
6. **SQL** via `$wpdb` (échec ⇒ fichiers et tables restaurés).
7. **Caches** (`clear_cache`, vrai par défaut) : `wp_cache_flush`,
   `opcache_reset`, WP Rocket, W3 Total Cache, LiteSpeed Cache, WP Super Cache,
   Autoptimize, WP Fastest Cache, SiteGround Optimizer, Breeze.
8. **Health check** : accueil de chaque site actif (10 au plus) +
   `wp-login.php`, HTTP 200 et aucun motif d'erreur (« There has been a
   critical error… » et traductions fr/de/es, `Fatal error`, connexion base
   impossible), URL suffixée de `berlioz_health=<ts>` pour contourner les
   caches de page. Page de connexion déplacée (404/403 sans motif d'erreur) :
   pas un échec (`hidden:true`). Échec ⇒ retour arrière automatique.

5 dernières sauvegardes conservées.

## Mises à jour

### Extensions et thèmes (`upgrade_module`)

Charge utile : `{module, kind:"plugin"|"theme", version?, download_url?,
sha256?}`, noms du module PrestaShop acceptés (`module_name`, `zip_url`,
`expected_version`).

- avec `download_url` : **sha256 obligatoire** et vérifié, racine du zip =
  dossier du slug, puis `Plugin_Upgrader::install` / `Theme_Upgrader::install`
  en mode remplacement ;
- sans : mise à jour wordpress.org (`::upgrade`), `version` devant être celle
  proposée (409 `version_mismatch` / `no_update_available`).

Dossier sauvegardé avant (`upgrade-backups/`, 3 conservées), version contrôlée
après, health check, retour arrière automatique (dossier remis, état
d'activation rétabli sans charger le code). L'extension n'est jamais
désactivée pendant la mise à jour (chemin des mises à jour automatiques de
WordPress : mode maintenance le temps de la copie) — la réactiver dans la même
requête provoquerait « Cannot redeclare ». Mise à jour du connecteur lui-même :
santé vérifiée au heartbeat suivant.

Réponse : toujours `{ok, version, previous_version, rolled_back}`, plus
`module, kind, backup, backup_id, messages, health` en cas de succès,
`error, detail` en cas d'échec (`bad_request`, `sha256_required`,
`module_not_installed` 404, `filesystem_unavailable` 409, `download_failed`
502, `sha256_mismatch` 409, `zip_module_mismatch` 409, `upgrade_failed` 500).

### Cœur (`core_upgrade_*`)

- `core_upgrade_probe {target?|version?, strict?}` → `{ok, capable, current,
  reasons[], wp_version, available[], target, target_php, target_mysql,
  php_ok, mysql_ok, writable, filesystem_direct, disk_free_mb, multisite,
  locked}` ; `reasons` ∈ `no_update_available`, `version_not_offered`,
  `core_not_writable`, `filesystem_unavailable`, `php_too_old`,
  `mysql_too_old`, `disk_space`, `locked`.
- `core_upgrade_run {version?, strict?: true}` (synchrone, souvent 30–90 s) :
  même branche mineure par défaut (`strict:false` ou `allow_major:true` pour
  changer de branche) ; sauvegarde des fichiers du cœur (`wp-admin/`,
  `wp-includes/`, fichiers racine hors `wp-config.php`) et des tables du cœur
  de tous les sites (+ tables réseau ; au-delà de 200 Mo, options et tables
  réseau seulement : `db_backup:"partial"`), `Core_Upgrader`, migration de la
  base par requête séparée (`upgrade.php?step=upgrade_db`, comme WordPress),
  health check, retour arrière automatique (fichiers recopiés, fichiers
  ajoutés supprimés, tables rejouées). Réponse : `{ok, version,
  previous_version, rolled_back, error, backup_id, …}` (refus 409 :
  `already_at_version`, `version_not_offered`, `no_update_available`,
  `major_not_allowed`, `filesystem_unavailable`, `locked`).
- `core_upgrade_status` → `{ok, running (verrou core_updater.lock),
  wp_version (sur le disque), db_version, maintenance}`.

La dernière sauvegarde du cœur est conservée (restaurable par
`rollback {backup_id}`).

## Opérations d'administration (`backoffice_op`)

`{op, params}`, catalogue fermé, descripteur `undo` quand l'état change :

| op | params | effet |
|---|---|---|
| `activate_plugin` / `deactivate_plugin` | `{plugin:<slug>, network?, blog_id?}` | idempotent (`noop`) ; jamais le connecteur, WooCommerce ni une extension de paiement (403 `blocked_plugin`) |
| `lock_user` | `{user_id \| login}` | rôles retirés sur tous les sites, super-admin révoqué, sessions détruites ; refusé pour le dernier administrateur (409 `last_admin`) |
| `unlock_user` | `{user_id \| login}` | rôles d'avant le verrouillage rétablis (annulation de `lock_user`) |
| `destroy_sessions` | `{user_id \| login}` | toutes les sessions détruites |
| `set_option` | `{name, value, blog_id?}` | liste blanche : `users_can_register`, `default_role` (rôle existant sans `manage_options`, `edit_others_posts`, `manage_woocommerce`), `blog_public` |
| `clear_cache` | — | caches vidés |
| `core_upgrade_probe` / `core_upgrade_run` / `core_upgrade_status` | | alias des actions |

## Intégrité (`integrity_scan`)

`{since?, checksums?: true, plugins?: true, budget_seconds?: 20}` →
`{ok, scanned, changed, reported:[{path, size, mtime, sha256, flags}],
truncated, scan_started, duration_ms, checksums}`. Indicateurs comme le module
(`php_in_writable_dir` dans `wp-content/uploads`, `cache`, `languages` ;
`suspicious_code:<motif>` ; `core_file` ; `external_redirect:<hôte>`) +
`checksum_mismatch:core|plugin` (fichier modifié signalé même s'il est
antérieur à `since`). Bloc `checksums` : `core` `{status, version, locale,
checked, modified[], missing[], unexpected[]}` (md5 officiels ; PHP inconnus
dans `wp-admin/` et `wp-includes/`), `plugins[]` `{slug, version, status:
ok|modified|not_found|incomplete|error, checked, modified[], unexpected[]}`
(sha256 de downloads.wordpress.org, mis en cache 7 jours), `incomplete`.

## Sitemap (`sitemap_status` / `sitemap_setup`)

Statut seulement (rien n'est installé) : `{ok, provider: yoast|rank_math|
aioseo|seopress|core|null, installed, enabled, id_shop, cron_url:null,
sitemap_url, sitemap_file_exists, last_export:null, blog_public}` (+
`http_status`, `is_xml` avec `check:true`). `sitemap_setup` renvoie le même
statut avec `setup:false`.

## Arborescence

```
berlioz-dev/
├── berlioz-dev.php                         # en-tête, chargement de toutes les classes
├── readme.txt                              # format wordpress.org
├── uninstall.php                           # options, méta, cron, dossier de données
└── includes/
    ├── class-berlioz-plugin.php            # hooks, heartbeat, WP-Cron
    ├── class-berlioz-admin.php             # Réglages → Berlioz Dev
    ├── class-berlioz-settings.php          # options (réseau en multisite), secret, URL de rappel
    ├── class-berlioz-crypto.php            # chiffrement des secrets
    ├── class-berlioz-auth.php              # HMAC entrant (pur, testé seul)
    ├── class-berlioz-rest.php              # route REST, 404 générique, actions
    ├── class-berlioz-api-client.php        # sortant : heartbeat, ingest, config, PUT S3
    ├── class-berlioz-db.php                # $wpdb, erreurs en exceptions
    ├── class-berlioz-util.php              # dossier de données, fichiers
    ├── class-berlioz-inventory.php
    ├── class-berlioz-security.php
    ├── class-berlioz-exporter.php
    ├── class-berlioz-changeset-applier.php
    ├── class-berlioz-health-check.php
    ├── class-berlioz-cache.php
    ├── class-berlioz-error-capture.php
    ├── class-berlioz-browser-beacon.php
    ├── class-berlioz-ip-block.php
    ├── class-berlioz-integrity.php
    ├── class-berlioz-upgrader.php          # extensions et thèmes
    ├── class-berlioz-core-upgrade.php
    ├── class-berlioz-backoffice.php
    └── class-berlioz-sitemap.php
```

Données d'exécution : `wp-content/uploads/berlioz-dev/<16 hex>/` (`.htaccess`
`Require all denied` + `index.php` + `web.config` aux deux niveaux) :
`exports/`, `tmp/`, `backups/` (correctifs), `upgrade/`, `upgrade-backups/`,
`core-backups/`, `ip-block/`, `errcap_*.json`. Aucune table SQL dédiée.

## Limites connues

- Le heartbeat dépend du trafic ou de WP-Cron (lui-même déclenché par le
  trafic si `DISABLE_WP_CRON`) : un site sans visite ne « bat » pas ; la
  plateforme peut appeler `inventory`.
- Erreurs fatales d'une extension *must-use* ou d'une extension chargée avant
  le connecteur : pas vues par les gestionnaires de la requête, mais lues dans
  `debug.log` si `WP_DEBUG_LOG` est actif. Sans `WP_DEBUG_LOG`, seules les
  fatales survenant après le chargement du connecteur remontent.
- Sous nginx, le `.htaccess` du dossier de données n'est pas lu : le
  sous-dossier aléatoire est la seule protection (comme `index.php`) ;
  `block_ips` renvoie `applies:false`.
- Les commandes tournent sans utilisateur connecté : une extension dont le
  hook d'activation vérifie `current_user_can()` peut ne pas finir son
  installation lors d'`activate_plugin`.
- Un échec du health check provoque, côté WordPress, le courriel « Votre site
  rencontre un problème technique » du mode de récupération (limité par
  WordPress à un par jour et par extension).
- Une page d'accueil en maintenance (503) ou privée fait échouer le health
  check, donc tout correctif (comme pour le module).
- `core_upgrade_run` est synchrone : prévoir 120 s de délai côté plateforme ;
  un hébergeur qui coupe à 30 s interrompt la mise à jour (WordPress laisse
  alors `.maintenance`, ignoré après 10 min). La plateforme doit prendre son
  propre snapshot avant.
- Mises à jour : écritures directes requises (sinon 409
  `filesystem_unavailable`, pas d'identifiants FTP).
- Extensions à fichier unique (`hello.php`) : pas de mise à jour par
  `upgrade_module` (404) ni de sommes de contrôle.
- `upload_urls` en liste : consommée dans l'ordre au sein de l'appel ; un
  objet `{"0": …, "1": …}` décodé par PHP devient une liste (même
  comportement que le module).
- Le dump pagine en keyset sur les clés entières ou texte ; clés composites et
  vues en `LIMIT offset` (lent sur de très grosses tables).
- Multisite : non essayé en réel (le serveur de test PHP intégré sur IP:port
  ne permet pas de créer un réseau) ; couvert par lecture du code seulement.
