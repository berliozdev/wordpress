=== Berlioz Dev ===
Contributors: berlioz
Tags: maintenance, sauvegarde, sécurité, mises à jour, surveillance
Requires at least: 5.6
Tested up to: 7.1
Requires PHP: 7.2
Stable tag: 1.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Maintenance de votre site par l'agent IA Tanguy : inventaire, remontée d'erreurs, sauvegardes et correctifs avec retour arrière automatique.

== Description ==

Berlioz Dev relie votre site WordPress (vitrine, blog ou boutique WooCommerce) à la plateforme de maintenance [Berlioz Dev](https://berlioz.dev). Tanguy, l'agent de maintenance, peut alors :

* connaître votre site : versions de WordPress, de PHP et de MySQL, extensions et thèmes (avec leurs mises à jour disponibles), sites du réseau en multisite, activité WooCommerce, comptes d'administration et réglages de sécurité ;
* être prévenu des erreurs PHP (erreurs fatales, journal de débogage) et des erreurs JavaScript vues par vos visiteurs ;
* sauvegarder le code et la base vers un stockage sécurisé, par petites étapes compatibles avec les hébergements mutualisés ;
* appliquer des correctifs validés par vous, avec sauvegarde préalable, contrôle de santé du site et retour arrière automatique ;
* mettre à jour vos extensions, vos thèmes et WordPress lui-même, avec sauvegarde et retour arrière automatique ;
* bloquer des adresses IP malveillantes (Apache et LiteSpeed) et contrôler l'intégrité des fichiers avec les sommes de contrôle officielles de WordPress.org.

Aucun mot de passe ni empreinte de mot de passe ne quitte votre site. Le connecteur n'exécute que des commandes signées par la plateforme ; toute autre requête reçoit une réponse « introuvable ».

= Services externes =

Cette extension communique avec des services extérieurs à votre site :

* **Plateforme Berlioz Dev** (`https://api.berlioz.dev`, modifiable dans les réglages) : envoi de l'inventaire du site au plus une fois par heure, des erreurs PHP détectées, et des sauvegardes demandées. Les erreurs JavaScript des pages publiques sont envoyées par le navigateur du visiteur à `https://api.berlioz.dev/api/v1/ingest-browser` (message d'erreur, fichier, ligne et adresse de la page ; aucune donnée personnelle du visiteur). Conditions : https://berlioz.dev.
* **Stockage des sauvegardes** : les archives sont envoyées vers les adresses de dépôt temporaires fournies par la plateforme (stockage compatible S3).
* **WordPress.org** (`api.wordpress.org`, `downloads.wordpress.org`) : sommes de contrôle officielles pour le contrôle d'intégrité et téléchargement des mises à jour, comme le fait WordPress lui-même.

Rien n'est envoyé tant qu'aucune clé API n'est enregistrée.

== Installation ==

1. Extensions → Ajouter → Téléverser une extension : déposez `berlioz-dev.zip`, puis activez-la (activation réseau en multisite).
2. Réglages → Berlioz Dev (Réglages du réseau en multisite) : saisissez la clé API `bw_...` fournie par Berlioz. L'URL de la plateforme est préremplie.
3. Cliquez sur « Enregistrer et tester la connexion ».

== Frequently Asked Questions ==

= Le connecteur ralentit-il mon site ? =

Non. Les envois à la plateforme ont lieu en fin de requête, après l'envoi de la page au visiteur quand l'hébergement le permet, au plus une fois par heure pour l'inventaire et toutes les cinq minutes pour les erreurs.

= Où sont stockées les sauvegardes locales ? =

Dans `wp-content/uploads/berlioz-dev/`, dans un sous-dossier au nom aléatoire, protégé contre l'accès web. Seules les 5 dernières sauvegardes de correctifs sont conservées.

= Que se passe-t-il si une mise à jour casse mon site ? =

Après chaque correctif ou mise à jour, le connecteur vérifie que la page d'accueil de chaque site et la page de connexion répondent sans erreur. Sinon, l'état précédent est restauré automatiquement.

= Que supprime la désinstallation ? =

Les réglages, les informations de connexion notées par le connecteur, la tâche planifiée et le dossier `wp-content/uploads/berlioz-dev/`.

== Changelog ==

= 1.1.1 =
* Scan d'intégrité : les directives dangereuses d'un .htaccess sont signalées (fichiers non PHP exécutés comme du PHP, auto_prepend_file, contenu servi aux seuls moteurs de recherche), ainsi qu'un ErrorDocument vers un autre site.

= 1.1.0 =
* Requêtes de la plateforme signées avec un nonce à usage unique : une requête interceptée ne peut pas être rejouée.
* Clé API et secret de rappel jamais enregistrés en clair : sans OpenSSL, rien n'est enregistré.

= 1.0.0 =
* Première version : protocole identique au module PrestaShop berliozdev (heartbeat, point d'entrée signé HMAC, export par étapes, correctifs, mises à jour, blocage d'IP, intégrité, opérations d'administration).
