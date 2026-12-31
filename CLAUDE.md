# Le Comptoir des étoiles

Application de caisse pour l'APE (Association des Parents d'Élèves) de l'école Antoine de St Exupéry, à Uzein. Elle relie caisse, cuisine et écran d'appel client pendant les événements (Halloween, Loto, Carnaval, Vide-grenier, Kermesse), suit les stocks et produit un bilan pour ajuster les courses suivantes.

Premiers événements réels : **stand de Noël vers le 11 décembre 2026** (sans cuisine), qui sert de répétition générale, puis **Loto du 18 décembre 2026** (avec cuisine).

## Contraintes du projet (non négociables)

- **Budget : 0 €.** Aucun service payant, aucun matériel à acheter.
- **Léger et maintenable, avec le moins de dépendances possible.** Le projet sera repris par des parents bénévoles. Ne jamais ajouter de dépendance Composer ou JavaScript sans le demander d'abord.
- **Tablettes Android, navigateur Chrome.** L'application est installable (PWA) depuis le navigateur.
- **Une seule installation, en ligne : la production** (voir Production). Les tablettes s'y connectent par le partage de connexion d'un téléphone, avec si possible un second téléphone en secours : c'est le même serveur, passer de l'un à l'autre ne change rien pour l'application. Pas de serveur sur place cette année, ni portable, ni Raspberry (voir « Plus tard »). Une coupure est couverte par le mode hors ligne.
- **Aucune commande ne doit être perdue**, même pendant une coupure réseau.

## Stack

Dépendances de production autorisées, et rien d'autre :

- `symfony/skeleton` (Symfony 7.4 LTS, PHP 8.4+). On reste sur Symfony 7.4 LTS ; le passage en 8.x sera une décision à part, après la saison (Dependabot ignore les versions majeures de `symfony/*`).
- `symfony/twig-bundle`
- `doctrine/doctrine-bundle`, `doctrine/orm`, `doctrine/doctrine-migrations-bundle`
- `symfony/security-bundle` et `symfony/rate-limiter` : seule exception à la règle du minimum, réservée à l'authentification de l'administration (hachage du mot de passe, protection CSRF, limitation des tentatives, protection de session). Pour un projet qui pourrait devenir public, un composant audité vaut mieux qu'une authentification écrite à la main.
- Base de données : **MySQL 8.4** en développement, en CI et en production (`utf8mb4`, interclassement `utf8mb4_unicode_ci` fixé dans `config/packages/doctrine.yaml`). SQLite a été abandonné le 26 octobre 2026.

Développement uniquement : `symfony/maker-bundle`, PHPUnit.

Seule bibliothèque JavaScript, exception accordée pour le QR code de jumelage : **qrcode-generator 2.0.4** de Kazuhiko Arase (licence MIT, un seul fichier, sans dépendance), copiée sans modification dans `public/js/vendor/qrcode-generator.js` (fichier `dist/qrcode.mjs` du paquet npm, renommé en `.js` pour qu'Apache l'envoie comme du JavaScript), avec sa licence (`qrcode-generator.LICENSE.txt`). L'en-tête du fichier donne la version et l'empreinte SHA-256 de l'original. Pour la mettre à jour : télécharger la nouvelle version fixée, vérifier son empreinte, relire les changements, relancer les tests. Pas de Dependabot pour ce fichier.

Explicitement exclus : EasyAdmin, Symfony Form, Stimulus, AssetMapper, Webpack Encore, tout framework CSS ou JS.

Node est exclu de l'application et de toute construction. Seule exception : le lanceur de tests intégré (node --test), sans dépendance, dans Docker et en CI, pour tester la logique JavaScript critique.

## Environnement de développement : Docker

PHP, Composer et Symfony ne sont **pas** installés sur le Mac : tout tourne dans Docker.

- Une seule image, basée sur l'image officielle **`php:8.4.x-apache`** (version fixée), avec les extensions `pdo_mysql`, `intl` et `opcache`, `php.ini-production`, et Composer copié depuis l'image officielle `composer:2`. Même pile que la production (Apache, PHP 8.4), sans HTTPS. Développement uniquement : la production n'utilise pas Docker (voir Production).
- `docker/apache.conf` : racine `/app/public` (le projet est monté dans `/app`), `AllowOverride All` pour le même `public/.htaccess` qu'en production, modules `rewrite`, `headers` et `deflate` (compression du JSON), `KeepAlive` (15 s). `Define COMPTOIR_DEV` désactive la redirection vers le HTTPS de `.htaccess`. **Pas** de `symfony/apache-pack`.
- Apache ne transmet pas les variables d'environnement du conteneur à PHP : la configuration passe par les fichiers `.env`, comme en production.
- Le site est servi sur **`http://localhost:8080`**. Pas de HTTPS en développement : Chrome autorise le service worker sur `localhost`, ce qui suffit pour développer et tester le mode hors ligne sur le Mac.
- Fichiers attendus, et rien de plus : `Dockerfile`, `compose.yaml`, `docker/apache.conf` et `docker/mysql/init.sql` (plus le script `bin/bruno`). Pas de Redis.
- Services en plus de `php` :
  - **`database`** : image officielle `mysql` (version fixée), base `comptoir`, utilisateur et mot de passe `comptoir` (développement uniquement). Données dans le volume nommé `database_data` : elles survivent au redémarrage des conteneurs (`docker compose down -v` les efface). `docker/mysql/init.sql` crée la base des tests `comptoir_test`.
  - **phpMyAdmin** (image officielle `phpmyadmin`, version fixée), connexion automatique, sur `http://localhost:8082`. Développement uniquement, lié à `127.0.0.1`. Rien dans l'application n'en dépend.
  - **`jstest`** (image officielle `node`, LTS, version fixée, la même qu'en CI), profil `tests` : ne démarre pas avec `docker compose up`. `docker compose run --rm jstest` lance `node --test` sur `tests/js/`.
  - **`bruno`** (même image `node`, profil `tests`) : Bruno CLI, lancé par `bin/bruno` uniquement.
- Tablettes d'essai : `bin/console app:dev:test-devices` (refuse hors `APP_ENV=dev`) affiche l'événement actif, demande confirmation (« oui » ; `--yes` pour un script), crée pour cet événement une caisse, une cuisine et un écran Arrivées (la caisse seule sans cuisine), et affiche pour chacune l'adresse `/appairer#code=…` à ouvrir dans Chrome. Aucun jeton créé ni affiché. Audit au nom de « commande app:dev:test-devices ».
- Essais de l'API : `bin/bruno` lance toute la collection Bruno sur une base à part, `comptoir_bruno` (créée par `docker/mysql/init.sql`, et par le script sur un volume plus ancien), servie par un second site Apache sur `http://localhost:8081` (`docker/apache.conf` : `SetEnv DATABASE_URL` et `APP_CACHE_DIR=/app/var/bruno/cache`, que Symfony garde plutôt que les fichiers `.env`). Base vidée et remise à jour à chaque lancement, données préparées par `app:dev:bruno-fixtures` (refuse hors `APP_ENV=dev` et sur toute autre base), tablettes jumelées par le script, jetons gardés dans ses variables seulement. Bruno CLI (`@usebruno/cli`, version fixée) tourne dans le service **`bruno`** (même image `node` que `jstest`, profil `tests`, cache npm dans le volume `bruno_npm`) : aucun Node à installer. La base de développement n'est jamais touchée par les essais.
- Tests : `tests/bootstrap.php` recrée le schéma de `comptoir_test` une fois par lancement ; `ResetDatabaseTrait` vide les tables avant chaque test.
- **Toutes** les commandes PHP passent par le conteneur, jamais par le PHP du Mac :
  - `docker compose exec php composer …`
  - `docker compose exec php bin/console …`
  - `docker compose exec php bin/phpunit`
- Le nom du service dans `compose.yaml` est `php`.
- En production (sans Docker), le même code tourne avec le PHP du serveur : ne rien faire qui dépende de Docker dans le code de l'application.
- Apache ne transmet pas l'en-tête `Authorization` à PHP par défaut. Sur un serveur Apache (production et Docker), `public/.htaccess` le fait avec `RewriteRule ^ - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]` (avec la redirection vers le HTTPS ; `SetEnvIf Authorization "(.+)" HTTP_AUTHORIZATION=$1` seulement si `mod_rewrite` est absent), sinon aucune tablette ne peut s'authentifier. Exemple Nginx : `docs/deploiement/nginx.conf`. Installation décrite dans `README.md`.

## Production

Une seule installation, déjà en ligne. Détail des opérations : `docs/hebergement.md`.

- Serveur privé virtuel (VPS) chez OVHcloud, géré avec **ISPConfig** : Apache, PHP-FPM 8.4, HTTPS (Let's Encrypt), MySQL 8.4. Pas de Docker. Dossier du projet : `/var/www/clients/client5/web54/web` ; journal du site : `/var/www/clients/client5/web54/log/error.log`.
- L'utilisateur SSH est celui du site (`web54`) : **jamais de `sudo`**, ni `chown`, ni `systemctl reload` (pas de droit d'administrateur). La commande `php` du serveur est PHP 7.3 : toujours `php8.4 bin/console …` et `php8.4 /usr/local/bin/composer …`, en toutes lettres dans toute procédure.
- Le site pointe sur `public/` ; `public/.htaccess` redirige vers le HTTPS et transmet l'en-tête `Authorization`.
- L'adresse du site n'est écrite ni dans le dépôt ni dans le code : elle est dans `DEFAULT_URI`, dans le `.env.local` du serveur.
- Réglages d'Apache pour les tablettes (`docs/hebergement.md`, section 4, comme `docker/apache.conf`) : `KeepAliveTimeout 15`, `MaxKeepAliveRequests 1000`, compression `DEFLATE` de `application/json`. **Facultatifs** : dans le champ « Apache Directives » d'ISPConfig (compression entourée de `<IfModule>`), avant le 4 décembre ou après le Loto, sinon par l'administrateur du serveur après le Loto. Vérification sans rien modifier par `curl` (section 4.1).
- Mise à jour en SSH, dans le dossier du projet (`docs/hebergement.md`, section 3) : noter le commit et la version de migration, `app:backup` (puis `scp` sur le Mac), `git pull`, `php8.4 /usr/local/bin/composer install --no-dev --optimize-autoloader --classmap-authoritative --no-scripts`, **cache effacé puis reconstruit, obligatoire après chaque `git pull`** (`rm -rf var/cache/prod`, `php8.4 bin/console cache:warmup` : en production, Symfony réutilise l'ancien cache sans vérifier ; oublié, il donne une 500 `ArgumentCountError`), `doctrine:migrations:migrate`. Pas de rechargement d'Apache. Retour arrière : migration défaite avec le nouveau code, **puis** `git reset --hard`. Jamais pendant un événement ni pendant le gel des trois jours qui le précèdent.
- `/stats/` (statistiques d'ISPConfig dans le dossier du site) est ignoré par Git.
- Avant d'exiger une version plus récente de PHP ou de MySQL (`composer.json`, CI, Docker), vérifier celle du serveur.

## Architecture

- **Pages** : Twig, HTML simple.
- **JavaScript** : fichiers vanilla dans `public/js/`, sans build. Modules ES natifs.
- **CSS** : fichiers simples dans `public/css/`, avec `tokens.css` chargé en premier (voir Charte).
- **Polices** : fichiers locaux dans `public/fonts/`, jamais depuis Google Fonts (doit marcher hors ligne).
- **Administration** (événements, menu, prix, stocks, tablettes) : pages Twig avec formulaires HTML traités dans les contrôleurs. L'en-tête de chaque page affiche l'événement actif (« Aucun événement actif » sinon) : le carnet de bord et l'ouverture des tablettes dépendent de lui ; l'accueil, qui montre son événement en grand, ne le rappelle que si l'actif en est un autre. Le Menu travaille sur un événement choisi (`?evenement=…`, l'actif par défaut, sinon le plus récent) : un événement pas encore actif se prépare à l'avance, sans effet sur les tablettes (seule la révision de son propre menu augmente). « Reprendre le menu d'un autre événement » (`App\Service\MenuCopier`) copie les articles et formules des catégories cochées, après confirmation dans la page : formules reliées aux copies, composants d'une catégorie non cochée copiés aussi, article déjà présent sous le même nom réutilisé, jamais les articles retirés ni les commandes ; tracé (`product.create` par article, `menu.copy`). L'activation reste une action séparée, confirmée dans la page. Protégée par Symfony Security (voir Sécurité). Pas de comptes utilisateurs pour les bénévoles.
- **API JSON** pour les tablettes, sous `/api`, accessible uniquement aux tablettes jumelées (voir Sécurité).
- **Hors ligne** : service worker qui met en cache l'application ; file d'attente des commandes dans IndexedDB, envoyée au retour du réseau.
  - `/sw.js` est servi par `PwaController` : `App\Pwa\AppShell` y inscrit la liste des fichiers à garder (écrans de service et tout `public/css`, `js`, `fonts`, `img`) et une version calculée sur leur contenu, celui des gabarits et du service worker (`src/Pwa/service-worker.js`). Pas d'outil de build : toute modification change la version, et les tablettes rechargent tout.
  - Pages : réseau d'abord (4 s), copie locale sinon, y compris quand le serveur répond par une erreur 500 ou plus (`tests/js/service-worker.test.js`). Fichiers statiques : copie de la version en cours. Jamais l'API ni l'administration.
  - Nouvelle version : bandeau « Recharger » sur la tablette, jamais de rechargement automatique (commande en cours de saisie).
  - File d'attente (`public/js/till-outbox.js`) : sans réponse du serveur en 6 s, la commande est gardée dans IndexedDB (magasin `outbox`) avec son UUID et son numéro, et le client reçoit son numéro. Envoi dans l'ordre, une à la fois, au retour du réseau, avec `"offline": true` : mêmes reprises que les interrogations (3, 6, 12 puis 30 s, 8 s au plus par envoi, envoi immédiat à l'événement `online`). Décisions dans `public/js/outbox-rules.js` (fonctions pures, `tests/js/outbox-rules.test.js`). Une commande gardée n'est jamais effacée sans accord : un refus du serveur la met « À vérifier » avec tout son détail (articles, montant, paiement), retirée seulement après ressaisie, en deux appuis. Elle n'est envoyée qu'avec le jumelage d'origine (la lettre du numéro ne doit pas changer), et l'annulation du jumelage est bloqué tant qu'il en reste.
  - Le dernier menu reçu est gardé dans la tablette : une caisse rechargée sans réseau reste utilisable.
  - Application installable : `/manifest.webmanifest`, icônes dans `public/img/app/` (générées depuis le logo générique), démarrage sur `/demarrer`.
  - Point d'entrée : `/` et `/demarrer` servent la même page (`start.html.twig`, `start.js`), depuis la copie de la tablette d'abord : écran du rôle, écran d'attente si son événement n'est pas actif (`event.active`), ou page de jumelage si la tablette n'est pas (ou plus) jumelée. Décisions dans `public/js/entry-rules.js` (`tests/js/entry-rules.test.js`). Pas de choix à l'accueil : l'administration n'est qu'un petit lien de la page de jumelage.
  - Postes préparés : une tablette se jumelle à un événement pas encore actif. Elle n'a alors aucun droit (`Device::getRoles()`), sauf `GET /api/me` ; toute autre route répond 403 avec `code: "event_not_active"`, commande hors ligne comprise. Elle affiche `/attente` (`waiting.js`, `/api/me` toutes les 15 s) et ouvre seule l'écran de son rôle à l'activation. Une caisse garde ses commandes « en attente » (jamais « À vérifier » pour ce refus) et les envoie quand son événement est (ré)activé. Date de l'événement changée : `DevicePairing::refreshExpiry()` recalcule l'expiration des jetons.
  - Jeton refusé (401 : révoqué, expiré) : la tablette va à la page de jumelage (« Cette tablette n'est plus jumelée », raison, nombre de commandes gardées). Le jeton est **marqué refusé, jamais effacé** (`markRefused`), jusqu'à un nouveau jumelage réussi (« Réessayer avec l'ancien jumelage »). Une caisse ne quitte jamais un paiement en cours : la commande payée est d'abord gardée dans la file et son numéro donné.
  - iPhone et iPad : l'application installée et Safari ont chacun leur stockage, et le QR code s'ouvre dans Safari. Hors de l'application (`navigator.standalone === false`), la page affiche le code sans le consommer.
- **Idempotence** : chaque commande reçoit un UUID créé sur la tablette. `POST /api/orders` avec un UUID déjà connu ne crée pas de doublon et renvoie la commande existante.
- **Événement sans cuisine** (`Event.withKitchen` décoché) : toute commande passe directement à `served`, quel que soit le réglage cuisine de ses articles, et la remarque pour la cuisine n'est ni proposée ni gardée. Les écrans Cuisine et Arrivées ne sont pas proposés, ni le suivi des commandes de la caisse ; seul le rôle `caisse` est proposé au jumelage, et l'API refuse les rôles `cuisine` et `affichage` (403). Le Carnet de bord fonctionne normalement.
- **Service à table** (Loto, `Event.tableService`, décoché par défaut, proposé seulement avec cuisine) : le client commande et paie à la caisse comme d'habitude, donne son numéro de table, un bénévole lui apporte son plat. Aucun paiement hors des caisses.
  - Caisse : bouton « Table » dans le panier, pavé numérique (1 à 999 ; numérotation par rangée 101 à 808). Facultatif : sans numéro, commande au comptoir. Règles dans `public/js/table-rules.js` (fonctions pures, `tests/js/table-rules.test.js`).
  - Les boissons sont toujours remises au comptoir : une commande sans article cuisine reste une commande au comptoir, servie tout de suite, **sans** numéro de table (le serveur ne le garde pas). Avec au moins un article cuisine, elle part en cuisine avec son numéro de table. Écran du numéro : « Servi à la table 304 », ou « Plats servis à la table 304 · boissons à remettre maintenant » si la commande contient aussi des boissons.
  - `Order.tableNumber` validé par le serveur (entier de 1 à 999, sinon 422 ; hors ligne, un numéro invalide est écarté plutôt que de perdre la commande, et tracé dans `AuditLog` : `order.table_rejected`, valeur reçue en texte court dans `before`, au nom de la tablette). Le réglage ne fait qu'afficher ou masquer le bouton : un numéro valide est toujours gardé. Fixé à l'encaissement, jamais modifié (révision et ETag inchangés).
  - Fiche [Livreur](docs/procedures/livreur.md) (demi-page) pour les bénévoles qui apportent les plats ; la fiche Bénévoles n'y consacre qu'une ligne.
  - Cuisine : « Table 304 » en grand sous le numéro ; « Déjà remis au comptoir : … » au lieu de « Au comptoir : … », pour que la passe ne mette pas les boissons sur le plateau. Le bouton de remise devient « Partie », touché quand le plateau part : l'état reste `served`, le ticket passe dans « Parties récemment », le livreur ne revient pas pointer. Libellés dans `public/js/order-status.js` (`handOverAction`).
  - Pas de zones de livreur (retirées en décembre 2026) : le livreur disponible prend le plateau, le numéro de table suffit. Pas de rôle livreur : les livreurs n'ont pas d'appareil. Arrivées : les commandes à table n'y apparaissent pas. Suivi de la caisse : numéro de table, recherche par table, filtre « À table ». Carnet de bord : nombre et chiffre d'affaires (hors consignes) des commandes à table ; export CSV des commandes : colonne « Table ».
- **Temps réel** : par interrogation seule (`public/js/poller.js`). L'écran cuisine (`GET /api/orders`) et l'écran Arrivées (`GET /api/board`) interrogent le serveur toutes les 3 secondes, 2 secondes pendant les 30 secondes qui suivent un changement, jamais plus de 3 secondes. Mercure retiré le 10 novembre 2026, disponible dans l'historique Git au commit `0c34dd7`.
  - Rythme décidé par `public/js/poll-rules.js` (fonctions pures, `tests/js/poll-rules.test.js`) : délai compté depuis le début de la requête précédente, décalage aléatoire vers le bas seulement (2,7 à 3 s) ; une seule requête à la fois par écran (`Lane` : suivi et menu de la caisse), abandonnée au bout de 8 s ; écran masqué (Page Visibility) : aucune requête, une tout de suite à son retour ; après une erreur : 3, 6, 12 puis 30 s, et une requête tout de suite à l'événement `online`.
  - Le serveur renvoie à chaque fois la **liste complète** des commandes en cours (pas de `since`) : une tablette qui a manqué une réponse se recale à la suivante.
  - Révisions : `Event.ordersRevision` et `Event.menuRevision`, augmentées de 1 par `App\Service\Revisions` (`UPDATE … + 1` en SQL, dans la transaction de l'écriture), jamais en PHP. **Toute écriture qui change ce que reçoivent les tablettes passe par `Revisions::flushOrders()` ou `flushMenu()`** au lieu de `flush()` : commandes (création, cuisine, comptoir, annulation) ; menu (articles, prix, stocks de départ, ordre, retrait, formules, menu d'exemple, réglages de l'événement et des caisses). Sinon les tablettes reçoivent 304 et ne voient rien. Les tests le vérifient (`RevisionsTrait`).
  - Empreinte (`ETag`) = événement, révisions, et date de construction du conteneur (change à chaque `cache:clear`, donc à chaque mise à jour du serveur). La tablette la renvoie dans `If-None-Match` ; tant qu'elle n'a pas changé, le serveur répond 304 sans contenu (`App\Controller\Api\PollResponse`) après **une seule lecture SQL** : la tablette et son événement, lus ensemble à l'authentification (`PollRevisionTest` compte les requêtes). Les commandes ne sont relues que si la révision a changé. `Cache-Control: no-cache, private`. Le pare-feu `/api` reste sans session.
  - Dépendances : Arrivées et suivi de la caisse dépendent des commandes ; cuisine (noms des articles) et menu de la caisse (stocks restants, dernier numéro) des commandes et du menu.
  - Les temps d'attente se calculent sur l'heure du serveur (en-tête `Date`, présent aussi sur une 304), jamais sur l'horloge de la tablette.
  - La cuisine fait avancer une commande avec `POST /api/orders/{uuid}/status` ; redemander l'état actuel ne change rien (deux tablettes cuisine), un autre état non autorisé répond 409 avec l'état actuel.
  - L'écran Arrivées montre les commandes au comptoir annoncées aux cuisiniers (« En préparation »), jamais celles servies à table. Aucune étape ne dit qu'une commande est prête : la passe appelle le client à voix haute.
  - La caisse suit les commandes (`GET /api/till/orders`, toutes les 10 secondes), **en lecture seule** pour l'état des commandes : en-tête « Mes commandes · 2 en cours » (commandes de cette caisse à annoncer ou annoncées) et nombre de commandes pas encore parties avant la nouvelle (`orders` : toutes les caisses, en cours) ; panneau « Suivi de cette caisse » (`mine` : ses commandes seulement, toutes étapes, avec un bouton « Détail » qui déplie les articles (quantité, « cuisine » ou « à remettre », jamais de prix) et la remarque, mêmes libellés qu'En direct, en cours d'abord), recherche par numéro ou table, filtre « À table ».
  - Chaque caisse relit le menu toutes les 30 secondes (`GET /api/menu`, avec empreinte), seulement quand la grille est libre (jamais pendant un paiement, sauf commande refusée ; relu ensuite si l'heure est passée), et après chaque vente : stocks des autres caisses, prix modifiés, articles retirés.
- **Stocks** : le stock restant est calculé à partir des ventes (stock de départ moins quantités vendues des commandes non annulées), jamais stocké comme un compteur décrémenté. Le stock est une **information, jamais une limite** : ni le serveur ni la caisse ne bloquent une vente (stocks de départ approximatifs, ventes hors ligne), et il peut devenir négatif. Une formule décompte les composants figés sur la ligne au moment de la vente ; son stock restant est le nombre de formules encore possibles avec ses composants comptés (stock de chaque composant divisé par sa quantité, le plus petit l'emporte).
- **« Épuisé »** (`Product.soldOutAt`, date ou null) : décision de la passe ou d'une caisse, indépendante du stock calculé (qui affiche « Reste 0 », jamais « Épuisé »). `POST /api/products/{id}/sold-out`, corps `{"soldOut": true|false}` (l'état voulu, pas une bascule ; `App\Controller\Api\ProductController`), rôles `cuisine` et `caisse` (une caisse : ce qu'elle vend et les articles de ses formules, 404 sinon), tracé (`product.sold_out`, `product.back_on_sale`), `Revisions::flushMenu()`. Une formule est épuisée si un de ses articles l'est : déduit (`Product::isSoldOut()`), jamais enregistré ni marquable (422). Bouton « Épuisés (2) » dans l'en-tête des deux écrans (`public/js/sold-out-panel.js`, règles dans `public/js/sold-out-rules.js`, `tests/js/sold-out-rules.test.js`) ; la passe lit `GET /api/products` (sans prix). Case grisée, ne s'ajoute plus ; déjà au panier : signalé, encore encaissable. **Une commande n'est jamais refusée pour cela**, en ligne comme hors ligne (la carte est déjà passée au terminal) : acceptée et tracée (`order.sold_out`). Pas d'appui gardé sans réseau. Pastille dans le Menu. Non repris avec le menu d'un autre événement.

## Modèle de données (point de départ)

- `Event` : nom, date, actif ou non, avec cuisine (`withKitchen`, bool, coché par défaut ; modifiable seulement tant que l'événement n'a aucune commande, encadré bien visible dans la fiche sinon, avec le nombre de commandes), montant de la consigne (centimes, 0 = pas de consigne), participation APE par personne (`participationCents`, centimes, 0 = pas de participation), ordre et couleurs des catégories du menu (`menuCategories`), service à table (`tableService`, bool, décoché par défaut, seulement avec cuisine), révisions des commandes et du menu (`ordersRevision`, `menuRevision`, voir Temps réel).
- `Product` : événement, nom, icône (clé du catalogue d'icônes, voir Charte), catégorie, prix (centimes, entier), stock de départ (nullable = non compté), unité d'achat et portions par unité (`purchaseUnit`, `portionsPerUnit`, facultatives, ensemble ou aucune, 1 à 999, pas pour une formule : « pot de Nutella », 25 ; le stock reste compté en portions, l'unité n'est qu'un affichage, `App\Menu\PurchaseUnit`), passe par la passe (`kitchen`, bool ; libellé « Passe par la passe » dans le Menu, avec l'aide « Coché : préparé puis servi par la passe (à table si une table est indiquée). Décoché : remis tout de suite au comptoir, comme une boisson. »), avec consigne (bool), ordre d'affichage, composants si formule, marqué épuisé le (`soldOutAt`), retiré le (`archivedAt`). Un article retiré du menu est archivé, jamais supprimé : il disparaît des caisses mais reste accepté dans une commande encaissée hors ligne avant le retrait.
- `ProductComponent` : article inclus dans une formule, avec sa quantité (« 2 crêpes »). Une formule ne contient que des articles simples, jamais une autre formule.
- `Order` : UUID (identifiant venu de la tablette), événement, lettre de caisse et numéro (voir Numérotation), moyen de paiement (espèces, carte, espèces + carte, ou offert à un membre de l'APE), valeur offerte (`offeredCents` : articles au prix de vente, commande offerte seulement), montant reçu en espèces, part carte (`cardCents` : le total par carte, le reste après les espèces pour « espèces + carte », 0 en espèces), total recalculé par le serveur, état, créé le, modifié le, tablette d'origine, remarque pour la cuisine (facultative, 140 caractères, texte brut sur une ligne, gardée seulement si la commande passe en cuisine ; l'aide « Pas de nom ni de téléphone » rappelle la règle des données personnelles), articles du comptoir donnés le (`counterGivenAt`), numéro de table (`tableNumber`, facultatif, 1 à 999, seulement si la commande passe en cuisine).
- `OrderLine` : commande, produit, type (article, consigne, retour de consigne), libellé, prix et passage en cuisine figés au moment de la vente, quantité, composants figés si formule (un identifiant d'article par unité : « 2 crêpes » donne deux fois l'identifiant de la crêpe).
- `Device` : tablette jumelée. Nom (« Caisse buvette »), rôle (`caisse`, `cuisine`, `affichage`), lettre de caisse (rôle `caisse` uniquement), moyens de paiement acceptés (`paymentMethods`, caisse seulement ; vide : espèces, carte, espèces + carte), encaisse les participations APE (`takesParticipations`, caisse seulement), empreinte SHA-256 du jeton, empreinte et expiration du code de jumelage, événement, créée le, vue pour la dernière fois le, expire le, révoquée le.
- `AuditLog` : qui (administrateur ou tablette), quoi (annulation, changement de prix ou de stock, jumelage, révocation), quand, valeurs avant et après.
- `AdminUser` : identifiant, mot de passe haché. Créé uniquement par la commande d'installation.

Montants toujours en centimes (entiers) côté serveur.

### Consigne (écocups, gobelets)

- **Un seul montant par événement**, réglé dans la fiche de l'événement (0 = pas de consigne).
- Les articles cochés « avec consigne » ajoutent **automatiquement** une ligne « Consigne » par unité vendue. Pour une formule, c'est la case de la formule elle-même qui compte.
- **Verre rapporté** : sous chaque boisson avec consigne, le panier propose un compteur « Verres rapportés » (0 par défaut : écocup, consigne facturée ; chaque verre rapporté retire une consigne, jusqu'au nombre de boissons). Au-delà (3 verres pour 1 bière), « + » ajoute un retour de consigne : l'euro du verre en trop est rendu. Envoyé par ligne (`glassesBrought`, de 0 à la quantité, sinon 422 ; hors ligne, ramené dans ces bornes), ignoré pour un article sans consigne ; total gardé sur la commande (`Order.glassesBrought`). Règles du panier dans `public/js/till-cart.js` (`tests/js/till-cart.test.js`).
- La caisse a un bouton **« Retour de consigne »** (nombre de gobelets rendus), qui ajoute une ligne négative. Il peut se combiner avec un achat, payé en espèces, par carte ou en espèces + carte ; si le total est nul ou négatif, l'argent est rendu **en espèces uniquement**.
- Chaque ligne de commande a un **type** : article, consigne ou retour de consigne. Le serveur recalcule tout (montant de la consigne lu sur l'événement, nombre de consignes déduit des articles). Pas de prix négatif saisi ni d'article « −1 € ».
- La consigne n'est **pas du chiffre d'affaires** : le Carnet de bord affiche le CA hors consignes, puis les consignes encaissées, rendues et le solde, les écocups encore dehors (consignes encaissées moins rendues, en nombre) et les verres rapportés, et les espèces attendues en caisse ; export CSV des commandes : colonne « Verres rapportés ».

### Membres de l'APE (participation et offert)

- **Participation APE** : montant par personne réglé dans la fiche de l'événement (`Event.participationCents`, 0 = aucune), comme la consigne ; ce n'est pas un article du Menu (rien à oublier de cocher). Bouton « Participation APE » dans le panier, seulement sur les caisses cochées « Encaisse aussi les participations » (`Device.takesParticipations`, option de n'importe quelle caisse, jamais cochée d'office) ; quantité = nombre de personnes. Envoyée dans `participants` (0 à 99, sinon 422), ligne de type `participation` au prix de l'événement, payée en espèces, carte ou espèces + carte. Jamais offerte (bouton « Offert » grisé et expliqué, 422). Caisse qui ne l'encaisse pas : 422 et `order.participation_rejected` ; hors ligne, gardée et tracée (`order.participation_offline`) ; montant remis à 0 pendant une coupure : ignorée et tracée (`order.participation_ignored`). Comptée dans le CA, à part dans le Carnet de bord (personnes et montant) et comme catégorie « Participation APE » (le CA par catégorie se somme toujours au CA). Un tampon sur la main prouve la participation ; la liste des noms reste sur papier (aucun nom dans l'application), détruite à la clôture des comptes. Fiche [Membres APE](docs/procedures/membres.md).
- **« Offert · membre APE »** (`PaymentMethod::Offered`, `offered`) : moyen de paiement d'une caisse, coché dans sa fiche ; sans participation APE à l'événement, il n'est proposé nulle part (`Device::getPaymentMethods()`). Lignes figées à 0 €, **pas de consigne**, stock décompté, valeur au prix de vente gardée dans `Order.offeredCents`, hors CA. Refusé (422) avec une participation APE ou un retour de consigne (« pas de remboursement de consigne avec un tampon ») ; hors ligne, accepté tel quel (une participation reste facturée, non encaissée : écart de caisse).

États d'une commande : `new` → `announced` → `served`, ou `cancelled`. Une commande sans article cuisine passe directement à `served`. Les anciennes étapes `prep` et `ready` restent dans le modèle pour les commandes existantes : elles s'affichent et avancent comme `new` et `announced` (`OrderStatus::stage()`, `stage()` en JavaScript) ; plus aucun écran ne les demande et le serveur les refuse (400).

Appuis de la passe (`public/js/pass-rules.js`, fonctions pures, `tests/js/pass-rules.test.js`) : effet immédiat à l'écran, envoi aussitôt, une file par commande, dans l'ordre. Sans réponse du serveur, l'appui reste affiché « Pas encore envoyé » et repart tout seul (perdu si la page est rechargée : la commande revient à son état du serveur). « Annuler » : `POST /api/orders/{uuid}/undo`, corps = étape à annuler (`announced` → `new`, `served` → `announced`), accepté 60 s après l'appui (`OrderStatus::UNDO_SECONDS`, heure du serveur), sinon 409 ; tracé (`order.undo`) ; sans effet si l'appui n'était jamais arrivé. Double appui (moins de 400 ms) ignoré. Les tickets inchangés ne sont pas redessinés, pour ne jamais perdre un appui.

Plusieurs commandes pour une même table (`groupByTable`, `tableRank`) : tant que la première n'est pas partie, la suivante porte « + 2e commande · table 304 » dans « À annoncer » (chaque commande s'annonce une par une) ; une fois annoncées, elles sont réunies sur un ticket, et « Partie · 2 commandes » les fait partir ensemble. Regroupement fait par l'écran seulement : le serveur reçoit une demande par commande, chacune garde ses heures, son annulation et son « Revenu à la passe ».

**À remettre au comptoir** (caisse, `public/js/till-handover.js`, règles dans `public/js/handover-rules.js`, `tests/js/handover-rules.test.js`) : après l'encaissement, les articles hors cuisine de la commande restent affichés (numéro, table ou « Comptoir ») jusqu'à « Donné ». Ce n'est **pas** une étape : `Order.counterGivenAt`, posé par `POST /api/till/orders/{uuid}/given`, seulement par la caisse d'origine (403 sinon ; 409 si la commande est annulée ou n'a rien à remettre), sans toucher à l'état, tracé (`order.counter_given`), sans effet si déjà donné.

- Liste : `toHandOver` de `GET /api/till/orders` (articles et quantités, jamais de montant), les 20 dernières commandes ; une commande annulée en sort. Le serveur fait référence, sauf pour une commande qu'il ne connaît pas encore (hors ligne).
- « Annuler » pendant 5 s : l'appui n'est envoyé qu'après. Liste et appuis gardés dans IndexedDB (clé `handover`) : un « Donné » hors ligne part après sa commande.
- Masquée sans cuisine et en vente directe (tout est remis à l'encaissement), avec les mentions « cuisine » et « à remettre » du panier.

Heures gardées sur chaque commande, à l'horloge du serveur, pour mesurer les attentes après un événement : `receivedAt` (réception), `announcedAt` (première annonce), `servedAt` (départ, vidée si le plateau revient). `createdAt` vient de la tablette ; `sentOffline` : envoyée par la file d'attente de la caisse. Vides pour les commandes d'avant janvier 2027.

**Seule la passe (tablette `cuisine`) fait avancer une commande** ; la caisse encaisse et ne change jamais l'état. Mêmes libellés et couleurs sur tous les écrans (`public/js/order-status.js`, `OrderStatus::label()` et `cssClass()`, `templates/order/_status.html.twig`), toujours une couleur et un libellé écrit : « À annoncer » (`new`, `prep` ; Or), « Annoncée » (`announced`, `ready` ; Sauge : la passe l'a lue aux cuisiniers), « Partie · table 304 · 20 h 14 » pour une commande à table ou « Remise » (`served` ; neutre), « Annulée » (`cancelled` ; Erreur).

Retour à la passe (`POST /api/orders/{uuid}/return`) : `served` → `announced`, seulement depuis une tablette cuisine, pour une commande passée en cuisine, partie depuis moins de 15 minutes (`OrderStatus::RETURN_MINUTES`, heure du serveur), sinon 409 ; tracé dans `AuditLog` (`order.returned`, au nom de la tablette).

### Numérotation des commandes

Le numéro donné au client est la **lettre de la caisse suivie d'un numéro** : A12, B07. Chaque caisse peut ainsi numéroter seule, même hors ligne, sans risque de doublon avec une autre caisse.

- La lettre est attribuée par le **serveur** lors du jumelage d'une tablette `caisse`, unique par événement. Deux caisses jumelées au même instant passent l'une après l'autre (verrou nommé MySQL dans `DevicePairing`, jamais un verrou sur la ligne `event`, que chaque commande modifie). Les lettres I et O ne sont pas utilisées (confusion avec 1 et 0). Une lettre n'est jamais réattribuée au cours d'un même événement, même après révocation de la tablette.
- La numérotation de chaque lettre **repart à 1 à chaque événement**.
- La tablette attribue le numéro suivant au moment de l'encaissement. Le serveur prend la lettre dans le jeton de la tablette (jamais dans la requête) et vérifie que le couple (lettre, numéro) n'existe pas déjà pour l'événement (contrainte d'unicité en base). En cas de conflit, il répond 409 avec le prochain numéro libre (`nextNumber`), que la caisse reprend. `GET /api/menu` indique le dernier numéro utilisé (`lastNumber`), pour qu'une caisse réinstallée reprenne au bon endroit.

## Écrans

| Écran | Nom affiché | Rôle |
| --- | --- | --- |
| Caisse | Caisse | Grille à gauche, un seul panneau à côté (et, avec cuisine, la colonne « À remettre au comptoir », voir plus haut ; sous 1100 px, un bouton « À remettre (3) » de l'en-tête l'ouvre par-dessus le panier) : le panier, puis le paiement et le numéro **à sa place** (`show()` de `public/js/till.js` ; fichiers `till-*.js` par rôle). Cases sans icône (nom, prix en Mono, pastille de quantité ; stock seulement à partir de 10 restants), 5 par ligne, sur la couleur de leur catégorie ; « Tout » rangé par catégorie dans l'ordre du Menu (`public/js/till-menu.js`, fonctions pures, `tests/js/till-menu.test.js`). 24 articles en 5 catégories tiennent sans défiler sur 1280 × 728 (10 pouces, barres d'Android déduites), colonne de droite de 190 px comprise : à revérifier avant d'agrandir quoi que ce soit. 4 cases par ligne sous 1100 px, 3 sous 860 px, 2 sur téléphone (le paiement remplace alors la grille). Grille bloquée pendant le paiement et la saisie de la table (`inert`) ; libre dès que le numéro s'affiche : toucher un article commence la commande suivante, et « Précédente : A12 · à rendre 3,00 € » reste au-dessus du panier jusqu'à l'encaissement suivant. Double appui (moins de 400 ms) ignoré sur les boutons d'action du panneau. Paiement : « Espèces », « Carte bancaire » ou « Espèces + carte » (billets et pièces reçus, puis « À passer en carte » : le reste ; pas de « Compte juste »), billets et pièces reçus additionnés, monnaie à rendre et sa décomposition en billets et pièces, `Money::changeBreakdown` côté serveur faisant référence |
| Cuisine | Cuisine (la passe) | Deux colonnes : « À annoncer » (table en grand, bouton « Annoncée » une fois la commande lue aux cuisiniers, chaque commande une par une) et « Annoncées » (bouton « Partie » à table, « Remise au client » au comptoir) ; en bas, « Parties récemment » (15 min, `recent` de `GET /api/orders`, avec les articles et la remarque) avec « Revenu à la passe ». Légende d'une ligne en haut (« Annoncée », « Partie », « Remise au client », avec leur couleur) ; « Partie » et « Remise au client » en bouton plein (Encre), comme « Annoncée » (Sauge). Chaque appui agit tout de suite, bandeau « Annuler » de 5 s pour le dernier appui, sans rien bloquer ; alerte au-delà de 10 min. Fiche [Passe](docs/procedures/passe.md) |
| Appel client | Arrivées | Facultatif (sans tablette d'affichage, la cuisine appelle les numéros à voix haute à la passe ; rien ne le suppose dans le code ni les fiches). Numéros en préparation (annoncés aux cuisiniers), très grands, sans son, façon tableau d'aéroport (sans les commandes servies à table) |
| Bilan | Carnet de bord | `/admin/carnet` (`App\Service\Logbook`) : CA hors consignes, commandes, panier moyen, espèces et carte (« espèces + carte » : chaque part dans sa colonne, la commande comptée des deux côtés), consignes (encaissées, rendues, écocups encore dehors, verres rapportés), participations APE (personnes et montant, comprises dans le CA) et valeur offerte aux membres (hors CA ; panier moyen sans les commandes offertes), espèces attendues par caisse (hors fond de caisse) et écarts des commandes hors ligne, ventes et stock restant par article (articles retirés compris), chiffre d'affaires par catégorie (catégorie actuelle de l'article, une formule dans la sienne ; se somme au CA, pour séparer cartons et restauration dans les comptes), ventes par quart d'heure (`periods` de `Logbook::summarize`, heure d'encaissement `createdAt`, somme égale aux totaux ; plus de 2 h sans commande : nouvelle période ; deux graphiques en barres SVG dessinés par le serveur, `App\Service\SalesChart`, sans bibliothèque ni JavaScript, chiffres en tableau), historique filtrable, annulation confirmée dans la page et tracée (`order.cancel`), événements passés ; export CSV pour Excel (`App\Service\LogbookExport` : commandes, une ligne par commande avec CA, consignes encaissées et rendues, total, reçu, rendu, écart, part espèces, part carte, valeur offerte et participations (personnes) ; détail des lignes sans aucun montant de commande répété ; bilan par article, avec sa catégorie et ses stocks en unités d'achat (au dixième) ; bilan par catégorie, sans ligne de total ; ventes par quart d'heure, quarts d'heure vides compris. Commandes annulées exclues : chaque colonne de montant doit se sommer sans double compte. UTF-8 avec BOM, point-virgule, virgule décimale ; toute cellule de texte commençant par `=`, `+`, `-`, `@` est précédée d'une apostrophe contre l'injection de formules) |
| Administration | Accueil : l'événement en 5 étapes | `/admin` (`App\Controller\AdminController`, états calculés par `App\Service\EventSteps`, jamais enregistrés). Événement montré : `?evenement=…`, sinon l'actif s'il n'est pas terminé, sinon le prochain, sinon le dernier. Étapes : L'événement, Le menu, Les postes, Le jour J, Le bilan. Une seule au plus est « À faire maintenant », avec le seul bouton principal : avant l'événement, la première pas faite (menu : un article en vente et une consigne cohérente ; postes : une caisse, une passe si cuisine, tous jumelés) ; le jour même (jusqu'à 6 h le lendemain), le jour J, quoi qu'il manque ; ensuite le bilan, tant qu'aucun autre événement n'est à venir. Chevalets seulement avec service à table, En direct seulement une fois activé. Création, modification et activation d'un événement ramènent à cet accueil. Fiche de l'événement : une ligne d'aide au plus par choix, montant vide = pas de consigne ou pas de participation, « Service à table » masqué sans cuisine (`public/js/admin-event.js`). Aucun lien ni place vide pour ce qui n'existe pas encore |
| Administration | Mon profil | `/admin/compte` (`App\Controller\Admin\AccountController`) : « Changer mon mot de passe » seulement (voir Sécurité). Ouvert depuis le bouton « Profil » de l'en-tête (`templates/admin/_profile.html.twig`, `<details>`, sans JavaScript obligatoire) : identifiant, « Modifier mon profil », « Se déconnecter ». Jamais appelé « Réglages », qui ferait penser à l'événement |
| Administration | En direct | `/admin/direct` (`App\Controller\Admin\LiveController`), pensée pour un téléphone, **lecture seule** (routes en GET seulement, aucun bouton) : toutes les commandes de l'événement actif (numéro, étape, table, heure de création, temps d'attente en rouge au-delà de 10 min pour « À annoncer » et « Annoncée »), recherche par numéro ou table. JSON `/admin/direct/commandes` (ni montant ni article) avec la session, même `PollResponse` (ETag, 304) et même rythme que la cuisine (`Poller` avec `session: true`, `kind: "live"`) ; session expirée : redirection non suivie (`redirect: "manual"`), lien « Se connecter ». Règles dans `public/js/live-rules.js` (`tests/js/live-rules.test.js`) |
| Administration | Prêt pour ce soir ? | `/admin/pret` (`App\Service\Readiness`, `App\Controller\Admin\ReadinessController`), **lecture seule** (GET), coches calculées pour l'événement choisi (`?evenement=…`, l'actif par défaut, sinon le prochain), jamais enregistrées : activé, daté du jour (celui de la veille compte jusqu'à 6 h, heure de Paris), menu non vide, consigne cohérente (montant et articles, dans les deux sens), participation encaissée par une caisse au moins (sans montant : rien à signaler, la case des caisses n'est plus affichée), au moins une caisse, au moins une passe si cuisine, chaque tablette non révoquée jumelée et vue depuis moins de 5 minutes (`Device.lastSeenAt`), moyens de paiement enregistrés au moins une fois par caisse. Arrivées facultatif. Chaque « À régler » dit quoi faire et mène à la page exacte (code de la tablette, réglages de la caisse, champ de la fiche), jamais à une liste où chercher. Un seul bouton principal : avant le jour J, le premier point à préparer ; le jour J, l'activation puis le premier point à régler ; tout prêt, « Suivre les commandes en direct ». Activer un événement le jour même mène ici |
| Administration | Chevalets de table | `/admin/chevalets` (`App\Service\TableTents`) : rangées (1 à 9) et tables par rangée (1 à 99), numéros rangée × 100 + table (101 à 808), rien d'enregistré. Deux chevalets par feuille A4 (`public/css/chevalets.css`, `@page` sans marge), chaque moitié pliée en deux, face du haut à l'envers : le numéro se lit des deux côtés. Noir sur blanc dans les deux thèmes (`--impression-encre`, `--impression-fond`, `--impression-trait`) |
| Administration | Menu | Articles et formules ensemble, rangés par catégorie : tableau de modification rapide (prix, stock, « Passe par la passe », consigne, « Vendu seul », ordre ↑ ↓). Une catégorie à la fois, choisie dans de grands onglets comme sur la caisse, plus « Tout » (`public/js/menu-categories.js` ; lignes cachées gardées dans le formulaire, rien de perdu en changeant d'onglet ; sans JavaScript, tout s'affiche) ; ↑ ↓ ne déplacent un article ou une formule que dans sa catégorie, et une page par article ou formule (nom, icône, catégorie, composition avec quantités). Une formule se range dans sa vraie catégorie (« Salé »…), obligatoire ; un avertissement signale celles restées dans l'ancienne « Formules ». Catégorie réservée « Composants » : articles qui ne servent qu'aux formules, jamais montrés en caisse quelle que soit la case « Vendu seul », stock toujours décompté. « Ordre et couleurs des catégories » (`/admin/menu/categories`, tracé `menu.categories`) : `Event.menuCategories`, lu et complété par `App\Menu\Categories` seulement (catégorie jamais réglée : à la suite, première couleur libre) ; 8 couleurs (`--cat-…`), contrastes vérifiés par `CategoryColorsTest` ; repris avec le menu d'un autre événement ; renvoyé par `GET /api/menu` (`categories`). Colonne « Passe par la passe » masquée si l'événement est sans cuisine |

Le prototype validé par l'APE sert de référence pour l'ergonomie : `docs/prototype.html`.

## Sécurité

Usage prévu : une APE, petite échelle. Mais le code est écrit **comme s'il était publié et installé par d'autres associations**, sur un serveur exposé à internet. Aucune règle ci-dessous n'est optionnelle.

### Principe : le serveur ne fait jamais confiance à la tablette

- Le serveur **recalcule** prix, totaux et monnaie à partir de la base. Le total envoyé par la tablette est ignoré.
- Seule exception, pour ne jamais perdre une commande déjà payée : une commande envoyée avec `"offline": true` (encaissée sans réseau) est acceptée même si le montant reçu est inférieur au total recalculé ; l'écart apparaît comme une monnaie négative, à signaler dans le Carnet de bord. En ligne, « espèces + carte » doit faire exactement le total recalculé (422 sinon) ; hors ligne, la part carte envoyée est gardée telle quelle (elle a été passée au terminal) et l'écart porte sur les espèces. Migration `Version20261223135918` : `card_cents` rattrapé pour les anciennes commandes par carte ; son retour en arrière est refusé s'il existe des commandes « espèces + carte ».
- Toute entrée est validée côté serveur : UUID au bon format, quantités entières entre 1 et 99, produit appartenant à l'événement actif, état demandé autorisé depuis l'état actuel, taille du corps JSON limitée (64 Ko).
- Les transitions d'état sont vérifiées par le serveur : `new` (ou `prep`) → `announced` (ou `ready`) → `served`, le retour à la passe `served` → `announced` dans les 15 minutes, et l'annulation du dernier appui dans la minute, depuis une tablette cuisine seulement. L'annulation est réservée à l'administration.

### Administration

- Symfony Security avec formulaire de connexion, mot de passe haché (`auto`, donc bcrypt ou argon2), protection CSRF sur la connexion et sur **chaque** formulaire qui modifie des données.
- `login_throttling` : 5 tentatives par tranche de 15 minutes, par IP et par identifiant.
- Session régénérée à la connexion (comportement par défaut de Symfony, à ne pas désactiver), expiration après 2 heures d'inactivité.
- « Rester connectée sur cet appareil » (case décochée par défaut) : `remember_me` de Symfony Security, cookie `REMEMBERME` de 30 jours (`secure: auto`, donc sécurisé en HTTPS ; `httponly`, `samesite: lax`), signé avec l'empreinte du mot de passe (`signature_properties: ['password']`) : `app:admin:password` déconnecte tous les appareils. Sans la case, l'expiration après 2 heures d'inactivité est inchangée ; avec, la session est rouverte par le cookie, sans message d'expiration (`SessionIdleListener`). « Se déconnecter » efface le cookie.
- Champ mot de passe : bouton en forme d'œil dans le champ, ouvert pour afficher, barré pour masquer (`public/js/password-toggle.js`, attribut `data-password-toggle` ; nom fixe « Afficher le mot de passe » et `aria-pressed`), masqué sans JavaScript ; le champ redevient masqué à l'envoi du formulaire.
- **Aucun identifiant par défaut livré.** Le premier administrateur est créé par une commande : `php bin/console app:install`, qui demande le mot de passe (12 caractères minimum) et génère `APP_SECRET`. Mot de passe oublié : `php bin/console app:admin:password` (mêmes règles de saisie, `App\Command\NewPasswordPrompt` ; ferme les sessions ouvertes, tracé `admin.password`). Mot de passe connu : page Mon profil, avec le mot de passe actuel (5 essais par 15 minutes et par compte), mêmes longueurs et même trace ; tous les autres appareils sont déconnectés, celui-ci reste connecté. Les administrateurs ne se créent toujours que sur le serveur.

### Tablettes : jumelage, sans comptes

- L'administration crée une tablette (nom + rôle) et affiche un **code de jumelage** à usage unique (8 caractères, valable 10 minutes), avec à côté un **QR code** du lien de jumelage (`/appairer#code=…`), le temps restant (calculé par le serveur, l'horloge de l'ordinateur peut être fausse) et un bouton « Nouveau code ». Code expiré : le QR code et le code disparaissent. Le QR code se scanne avec l'appareil photo de la tablette, qui ouvre le lien dans le navigateur par défaut : Chrome doit l'être (fiche [Installer les postes](docs/procedures/postes.md)). L'application n'utilise pas la caméra : `Permissions-Policy` inchangée. Dessin dans un `<canvas>` (`public/js/pairing-qr.js`, règles dans `public/js/pairing-qr-rules.js`, `tests/js/pairing-qr-rules.test.js`), noir sur blanc dans les deux thèmes (`--qr-encre`, `--qr-fond`).
- Jumelage par lien : `/appairer#code=K7QM-3XRP`. Le code est après le `#`, jamais envoyé au serveur par le navigateur ; `pair.js` le retire de l'adresse dès qu'il l'a lu (`history.replaceState`). Tablette déjà jumelée : « Cette tablette est déjà jumelée comme <nom>. La remplacer ? », confirmé en deux appuis ; refusé tant que des commandes attendent d'être envoyées (comme l'annulation du jumelage). Code expiré ou déjà utilisé : message clair, champ vide. Décisions dans `public/js/pair-link.js` (fonctions pures, `tests/js/pair-link.test.js`). Seul le code passe par une adresse, jamais le jeton.
- La tablette échange ce code contre un **jeton** aléatoire (32 octets, `random_bytes`). Le serveur n'en garde que l'empreinte SHA-256. La tablette le conserve et l'envoie dans l'en-tête `Authorization: Bearer`.
- Le jeton expire à la fin de l'événement (par défaut le lendemain à 6 h) et peut être révoqué à tout moment depuis l'administration.
- Dans l'administration, on parle de **postes** (« tablette » pour l'appareil seulement) ; libellés des rôles : Caisse, Passe, Écran Arrivées (`DeviceRole::label()` ; valeurs `caisse`, `cuisine`, `affichage` inchangées en base et dans l'API). « Installer un poste » (`/admin/postes/nouveau`) : cinq cartes (`App\Enum\DevicePreset`), chacune un lien `?type=…`, sans JavaScript. Ce sont des **préréglages, jamais enregistrés** : Buvette (menu sans la billetterie), Billetterie (vente directe, ses catégories seulement, jamais « Offert »), Caisse espèces (tout le menu), Passe, Écran Arrivées. Catégories de billetterie reconnues à leur nom (`Categories::isTicketing()` : billet, carton, jeton, ticket, tombola, entrée) ; aucune : choix obligatoire. « Offert » coché d'avance sur Buvette et Caisse espèces si l'événement a une participation. L'ancienne adresse `/admin/tablettes` redirige.
- Page Postes (`/admin/postes`) : seulement les tablettes de l'événement choisi (`?evenement=…`, l'actif par défaut, sinon le prochain ; un événement terminé ne reçoit plus de tablette) ; les révoquées sont masquées (« Afficher les postes retirés », `?retirees=1`). Suppression confirmée dans la page et tracée (`device.delete`), seulement pour une tablette sans commande, jamais jumelée, ou cuisine ou Arrivées. Une caisse jumelée se révoque, jamais ne se supprime : elle peut garder des commandes hors ligne pas encore envoyées, et sa lettre ne doit jamais être réattribuée pendant l'événement.
- Chaque rôle n'accède qu'à ce dont il a besoin :
  - Caisse : « Catégories vendues sur cette caisse » (toutes par défaut ; « Cartons du loto » seule pour l'entrée du Loto, tout le reste pour la buvette). Le serveur refuse (422) une commande qui contient un article d'une autre catégorie et le trace (`order.category_rejected`, au nom de la tablette, écrit même si la commande est refusée) ; envoyée avec `"offline": true`, elle est acceptée (l'argent est encaissé) et tracée (`order.category_offline`). Le Carnet de bord, « Par caisse », affiche la lettre et le nom de la tablette.
  - Caisse : « Moyens de paiement acceptés » (espèces, carte, espèces + carte, et « Offert · membre APE », voir les cinq cartes ; au moins un moyen qui encaisse). Seuls ceux-là sont proposés au paiement, rappelés par une étiquette en haut de la caisse quand ils sont limités (« Espèces seulement », `Device::getPaymentMethodsLabel()`) ; sans espèces, pas de « Retour de consigne ». Le serveur refuse (422) un autre moyen et le trace (`order.payment_rejected`, écrit même si la commande est refusée) ; envoyée avec `"offline": true`, la commande est acceptée et tracée (`order.payment_offline`).
  - `caisse` : lire le menu et les stocks, marquer un article épuisé ou le remettre en vente, créer des commandes, suivre les commandes en cours (numéros et états de toutes les caisses ; articles, sans prix, et remarque de ses propres commandes seulement ; lecture seule), voir ce qu'elle doit remettre au comptoir et le marquer « Donné » (ses commandes seulement). Jamais changer l'état d'une commande : l'ancienne remise au client depuis la caisse (`POST /api/till/orders/{uuid}/served`) est retirée.
  - `cuisine` (la passe) : lire les commandes en cours et parties récemment, faire avancer leur état, remettre en « Annoncée » un plateau revenu, marquer un article épuisé ou le remettre en vente. Seul rôle qui change l'état d'une commande.
  - `affichage` : lire uniquement les numéros en préparation, rien d'autre (pas de montants, pas d'articles).
- Limitation de débit par tablette sur l'API (par exemple 120 requêtes par minute), pour encaisser l'interrogation toutes les 2 à 3 secondes sans permettre d'abus.
- Comparaisons de jetons et de codes avec `hash_equals`.

### Navigateur

- Twig échappe tout par défaut ; ne jamais utiliser `|raw` sur une donnée saisie.
- En JavaScript, insérer les données (noms d'articles, catégories) avec `textContent` ou `createElement`, **jamais** `innerHTML` avec une donnée.
- Aucun script ni style en ligne : tout dans `public/js/` et `public/css/`, pour permettre une politique de sécurité stricte.
- En-têtes envoyés sur toutes les réponses (un écouteur `kernel.response`, sans dépendance) :
  - `Content-Security-Policy: default-src 'self'; img-src 'self' data:; object-src 'none'; base-uri 'self'; frame-ancestors 'none'; form-action 'self'`
  - `X-Content-Type-Options: nosniff`
  - `X-Robots-Tag: noindex` (le site n'apparaît pas dans les moteurs de recherche)
  - `Referrer-Policy: same-origin`
  - `Permissions-Policy: camera=(), microphone=(), geolocation=()` (le QR code de jumelage se scanne avec l'appareil photo de la tablette, hors de l'application : rien à assouplir)
  - `Strict-Transport-Security: max-age=31536000` quand le site est servi en HTTPS
- Cookies de session : `secure: auto`, `httponly: true`, `samesite: lax`.
- Sessions rangées dans `var/sessions/` (pas dans le dossier de l'hébergeur, vidé selon ses propres règles sur un mutualisé : l'administrateur était déconnecté).
- Le jeton de tablette est stocké dans IndexedDB et n'est jamais mis dans une URL.

### HTTPS (point technique important)

Le service worker, donc le mode hors ligne, **ne fonctionne qu'en HTTPS** (ou sur `localhost`).

- En ligne : HTTPS obligatoire (Let's Encrypt, gratuit chez la plupart des hébergeurs), HTTP redirigé vers HTTPS par `public/.htaccess`. Derrière un proxy qui assure le HTTPS, `SYMFONY_TRUSTED_PROXIES` dans `.env.local`, sinon ni HSTS ni cookies sécurisés.
- Développement sur le Mac : `http://localhost:8080` suffit, `localhost` étant considéré comme sécurisé par Chrome.
- Pas de serveur sur place cette année (voir Contraintes). Ne jamais désactiver la vérification des certificats ni recourir aux options de Chrome qui traitent un site HTTP comme sécurisé.

### Données et serveur

- Racine web = `public/` uniquement. `.env.local` (adresse et mot de passe de la base) et `var/` ne sont jamais accessibles par URL.
- `.env.local`, la base et les sauvegardes ne sont jamais commités (`.gitignore`).
- `APP_ENV=prod` et `APP_DEBUG=0` en production ; aucune page d'erreur détaillée en production.
- **Aucune donnée personnelle des clients** : pas de nom, pas de téléphone, pas d'e-mail. Une commande est un numéro. Garder ce principe, il évite l'essentiel des obligations RGPD.
- Commande de sauvegarde : `php bin/console app:backup` écrit, en PHP (sans `mysqldump`, absent de nombreux mutualisés), un fichier SQL horodaté dans `var/backups/`, lu dans un instantané cohérent et importable avec phpMyAdmin. Écrit sous un nom provisoire (`.partiel`), relu puis renommé : la commande échoue et ne laisse aucun fichier si l'écriture n'est pas allée au bout. Dernière ligne : `-- Fin de la sauvegarde`.
- Les montants, annulations et changements de prix sont tracés dans `AuditLog`.

### Dépendances et dépôt

- `composer.lock` commité. `composer audit` lancé par une GitHub Action à chaque pull request et chaque semaine (gratuit pour un dépôt public).
- Dependabot activé pour Composer et GitHub Actions.
- `.github/workflows/tests.yml` à chaque pull request et fusion sur `main` : PHP 8.4 comme la production (`shivammathur/setup-php`), MySQL 8.4 en service, `composer validate`, `lint:yaml`, `lint:twig`, `lint:container`, migrations sur une base neuve (aller, `schema:validate`, retour, aller), puis PHPUnit ; en parallèle, `node --test` sur `tests/js/` dans la même image `node` que `compose.yaml`. Ne jamais fusionner une PR sans la coche verte. `composer.json` exige PHP 8.4 (`config.platform.php` à 8.4).
- Tests obligatoires pour : authentification et CSRF de l'administration, jumelage et expiration des jetons, droits de chaque rôle sur l'API (une tablette `affichage` ne peut pas créer de commande, etc.), recalcul des totaux par le serveur, idempotence, événement sans cuisine (état `served`, rôles refusés).

## Si le projet devient public

- Le nom, le logo, les couleurs et le nom de l'association sont **configurables** (fichier de configuration ou écran d'administration), sans toucher au code.
- Le logo de l'APE (qui reprend le Petit Prince, protégé en France) **n'est pas commité** dans le dépôt : il est déposé par chaque installation dans `var/uploads/`. Le dépôt ne contient qu'un logo générique.
- Les droits d'auteur appartiennent à la personne qui porte le projet (pas à l'APE). Le fichier `LICENSE` porte son nom ; l'APE utilise l'application librement, comme tout le monde, au titre de la licence.
- Projet développé par une seule personne : pas de contributions extérieures acceptées pour l'instant.
- Ajouter un fichier `SECURITY.md` qui explique comment signaler une faille en privé (fait).
- Activer **Private vulnerability reporting** dans les réglages du dépôt GitHub au moment de le rendre public (option indisponible sur un dépôt privé) : c'est le canal de signalement indiqué dans `SECURITY.md`.
- Documenter l'installation pas à pas dans `README.md`, y compris `app:install` (fait : « Installer sur un serveur »).

## Charte graphique

Référence complète : document « Charte graphique — Le Comptoir des étoiles ». L'essentiel :

```css
:root {
  --renard: #A56726;  --renard-texte: #8A5418;   /* action principale */
  --or: #E2B83A;                                  /* en préparation, numéros */
  --sauge: #7A9438;   --sauge-texte: #4F6B22;    /* annoncée */
  --kraft: #E1C385;                               /* bordures, tickets */
  --encre: #3B352E;   --encre-douce: #6B6258;    /* texte */
  --nuage: #FBF6EC;   --surface: #FFFFFF;        /* fonds */
  --erreur: #B3261E;  --erreur-fond: #FBE1DE;
  /* Couleurs dérivées */
  --renard-encre: #FFFFFF;  /* texte sur Renard */
  --or-encre: #3B352E;      /* texte sur Or */
  --sauge-encre: #1A1612;   /* texte sur Sauge (5,24:1 ; l'encre n'atteint que 3,53:1) */
  --or-texte: #7A5A0F;  --or-fond: #FBF0CF;      /* en préparation */
  --sauge-fond: #EEF3DF;                          /* annoncée */
  --papier: #FFFDF8;                              /* tickets, panier */
  --f-titre: "Baloo 2", "Trebuchet MS", sans-serif;
  --f-texte: "Atkinson Hyperlegible", "Segoe UI", Roboto, sans-serif;
  --f-chiffres: "Atkinson Hyperlegible Mono", ui-monospace, monospace;
  --rayon: 12px;  --rayon-bouton: 10px;  --tactile: 52px;
}
@media (prefers-color-scheme: dark) {
  :root:not([data-theme="light"]) {
    --renard: #D08A45;  --renard-texte: #D08A45;
    --sauge: #A9C26A;   --sauge-texte: #A9C26A;
    --kraft: #4A3F33;
    --encre: #F0E6D6;   --encre-douce: #B4A897;
    --nuage: #1A1612;   --surface: #241F1A;
    --erreur: #FF8F86;  --erreur-fond: #43201D;
    --renard-encre: #1A1612;  --or-encre: #1A1612;  --sauge-encre: #1A1612;
    --or-texte: #E2B83A;  --or-fond: #3A2F12;
    --sauge-fond: #2A3319;  --papier: #241F1A;
    color-scheme: dark;
  }
}
/* Mêmes valeurs sombres répétées sous :root[data-theme="dark"] pour forcer le thème. */
```

La référence est `public/css/tokens.css`. Renard est passé de #A66927 à #A56726 : le texte blanc sur l'ancien Renard n'atteignait que 4,4955:1. Toutes les paires texte / fond de la charte et des couleurs dérivées ont été vérifiées à au moins 4,5:1, en clair et en sombre ; refaire ce calcul avant d'ajouter une couleur.

Icônes des articles : pictogrammes au trait de la bibliothèque **Lucide** (licence ISC), choisis dans une grille de l'administration. Pas d'émojis.

- Une sélection de fichiers SVG est copiée dans `public/img/icons/` avec la licence (`LICENSE.txt`) ; aucune dépendance, rien de chargé depuis internet. Les icônes de l'interface (œil du mot de passe, réglages de la tablette, profil, billet et écran des cartes de postes) sont à part, dans `public/img/ui/`, avec la même licence : `public/img/icons/` ne contient que le catalogue du menu.
- La liste fait foi dans `src/Menu/IconCatalog.php` ; chaque icône a sa règle dans `public/css/icons.css` (masque CSS, couleur du texte : compatible avec le thème sombre). `IconCatalogTest` vérifie que les trois concordent.
- Pour ajouter une icône : copier le SVG depuis le paquet `lucide-static`, l'ajouter au catalogue et à `icons.css`.
- Là où Lucide n'a rien (frites, crêpe, saucisse, agneau, cochon), l'icône est dessinée pour le projet dans le même style (grille 24 px, trait de 2, extrémités arrondies, `currentColor`), sous la licence du projet ; c'est indiqué dans le fichier et dans `public/img/icons/LICENSE.txt`.
- Le serveur n'accepte et ne renvoie que des clés du catalogue ; une icône absente ou inconnue s'affiche avec l'icône par défaut.

Règles :

- Aucune couleur en dur dans les composants : uniquement ces variables.
- Un seul bouton principal (fond Renard) par écran.
- Chaque état a une couleur **et** un libellé écrit.
- Zones tactiles d'au moins 48 px, boutons d'au moins 52 px de haut.
- Écrans de service : jamais de focus automatique sur un champ de saisie (le clavier tactile s'ouvrirait), seulement sur un bouton ; exception : le code de jumelage. `BrowserRulesTest` liste chaque `focus()`.
- Sur les écrans de service, l'icône des réglages de la tablette, en haut à droite (`templates/_tablet_settings.html.twig`, vers le jumelage), se maintient 2 secondes, au doigt ou au clavier : un appui accidentel ferait perdre la commande en cours. La page de jumelage affiche la tablette, « Continuer », et « Annuler le jumelage de cette tablette », confirmé dans la page avec ce que la tablette ne pourra plus faire (`unpairWarning`, « Cette tablette ne pourra plus encaisser tant qu'on ne l'aura pas jumelée à nouveau. »), refusé tant que des commandes attendent d'être envoyées.
- Contraste d'au moins 4,5:1 pour tout texte.
- Aucun texte sous 13 px ; prix et totaux en police Mono.
- Pas de dégradés, d'ombres marquées, de fenêtres système (`alert`, `confirm`) : les confirmations se font dans la page.
- Le logo de l'APE s'affiche seulement sur l'accueil, l'administration et le Carnet de bord. Les personnages du Petit Prince ne sont jamais utilisés dans le nom, l'icône ou les illustrations de l'application.

## Langue et ton

- Interface, messages et documentation en **français**, vouvoiement.
- Boutons : verbe d'action d'abord (« Encaisser », « Enregistrer le menu »).
- Erreurs : ce qui se passe et quoi faire, sans jargon technique.
- Code (classes, méthodes, variables) en anglais ; commentaires en français si nécessaire.

## Façon de travailler

- Avancer par petites étapes, une branche et une pull request par étape.
- Proposer le plan avant de coder une étape importante.
- Écrire un test pour la logique sensible : idempotence des commandes, calcul du stock, calcul de la monnaie, numérotation, consigne.
- Migrations : `doctrine:migrations:diff` après chaque modification d'entité, puis relire la migration générée avant de l'appliquer. Elle doit être écrite pour MySQL 8. Les migrations SQLite d'origine ont été remplacées par un schéma initial unique (`Version20261026131450`).
- MySQL : ne jamais nommer une colonne avec un mot réservé (`before`, `order`, `key`…) ; Doctrine ne les met pas entre guillemets à l'enregistrement. Ne pas compter sur l'ordre des lignes sans `ORDER BY`, ni sur l'ordre des clés d'une colonne JSON (MySQL les réordonne).
- Toute **nouvelle** route qui reçoit un identifiant (dans l'adresse, la requête ou le corps JSON) charge l'objet par une méthode de dépôt limitée à l'événement, ou à l'objet parent (`OrderRepository::findOneInEvent($event, $uuid)`), jamais par `find($id)` ni par l'objet que Symfony charge tout seul depuis l'adresse (`edit(Product $product)`). Identifiant d'un autre événement : 404, avec un test. Les routes existantes seront reprises après le Carnaval (PR 1 de `docs/etudes/multi-associations.md`), pas avant.
- Avant de terminer une étape : lancer les tests et vérifier l'écran concerné.
- Chaque route de l'API (`/api/…`) a sa requête dans la collection Bruno (`bruno/`), avec des tests sur le code de réponse et le contenu, y compris les cas de refus. La collection ne contient jamais de jeton ni de secret.
- Une requête Bruno ne dépend jamais de l'état de la base : ce dont elle a besoin est préparé par `app:dev:bruno-fixtures`, et sa place dans l'ordre de `bin/bruno`. Une nouvelle requête s'ajoute à la liste de `bin/bruno`. Avant de terminer une étape qui touche l'API : `bin/bruno`, tout vert.

## Planning

Fait au 3 novembre : Caisse, Menu, Cuisine, Arrivées, hors ligne (service worker, file IndexedDB), Carnet de bord et export CSV, CI, production en ligne.

Fait au 10 novembre : réglage « Avec cuisine », en-tête `X-Robots-Tag`, Symfony 7.4.23 (sécurité), Mercure retiré, développement sous Docker identique à la production (Apache, PHP 8.4, MySQL 8.4), interrogations par révisions (304 sans relire les commandes), `docs/hebergement.md` (mise à jour de novembre, réglages d'Apache).

Fait au 10 novembre, documentation : fiche bénévoles (`docs/procedures/benevoles.md`), vérifications avant un événement (`docs/hebergement.md`, section 5).

Fait au 15 novembre : PR A à D, E (tablettes et événements, chiffre d'affaires par catégorie) et F (caisse sur téléphone) ; production mise à jour ; `docs/hebergement.md` réécrit pour ISPConfig (sans `sudo`, `php8.4`), sections terminées de novembre retirées.

Fait au 28 novembre : menu par catégorie, version réduite (onglets de catégories, ↑ ↓ dans la catégorie ; barre « non enregistré » et « Annuler » après le Loto). Symfony 7.4.24 et Twig 3.31.1 (failles publiées les 23 et 25 novembre), correctifs seulement, aucune version majeure.

Nouvelles évolutions, à mettre en production avant le 4 décembre, une PR chacune, dans cet ordre : A connexion à l'administration (« Rester connectée », « Afficher » le mot de passe), B QR code de jumelage, C service à table (Loto), D chevalets de table (facultative, seulement si prête avant le 27 novembre).

Suites de l'audit du 16 novembre, avant le 4 décembre, une PR chacune : documentation (règle « aucune commande en attente avant d'activer un autre événement » en tête de la Clôture, page d'erreur dans Coupure réseau, taille de la sauvegarde, fiche [Essai maison](docs/procedures/essai-maison.md)), puis confirmation dans la page avant d'activer un événement.

1. Semaine du 9 novembre : mettre la production à jour (fait). Réglages d'Apache (`docs/hebergement.md`, section 4) : facultatifs, avant le 4 décembre ou après le Loto.
2. D'ici le 20 novembre : vérifier que la production est à jour et fonctionne avec le réglage « Avec cuisine » (`docs/hebergement.md`, section 5).
3. Début décembre : essai seule à la maison, en suivant la fiche [Essai maison](docs/procedures/essai-maison.md) (une tablette en caisse, un appareil en cuisine, partage de connexion du téléphone, coupure du réseau), puis corrections. Pas de répétition avec des bénévoles : le stand de Noël sert de répétition générale.
4. **Stand de Noël vers le 11 décembre** (sans cuisine).
5. Semaine du 14 décembre : retours du stand, corrections, marge de sécurité. **Loto le 18 décembre** (avec cuisine).

## Plus tard (après le Loto)

Pistes, rien à faire avant le 18 décembre :

- Journal (`AuditLog`) visible dans l'administration : annulations, changements de prix, jumelages, tables invalides écartées (`order.table_rejected`)…
- Raspberry Pi (point d'accès Wi-Fi et serveur local), pour les lieux sans réseau.
- Export et import du menu d'un événement en JSON.
- Heure du serveur : avertissement dans l'administration si l'heure du serveur s'écarte de celle de l'appareil.
- Prise de commande à table sur téléphone : changerait la règle « aucun paiement hors des caisses » (qui tient l'argent, comptage par téléphone, impayés). À discuter avec l'APE après le Loto.
- « Reprendre les tablettes de l'événement précédent » : mêmes noms, rôles et réglages, nouveaux codes à scanner.
- Rôle « Suivi » sur téléphone (suivre les commandes sans encaisser, sans lettre), si le besoin se confirme.
- Passe de style et responsive de toute l'application, administration comprise.
- Production : `public/robots.txt` qui interdit tout ; pages introuvables (404) journalisées à un niveau plus bas que `error`, pour repérer les vraies pannes dans le journal.

Suites de l'audit du 16 novembre 2026 (rapport gardé hors du dépôt), après le Loto, une PR chacune, dans cet ordre :

1. Service worker : copie gardée servie en cas d'erreur 500 ou plus (fait, décembre 2026).
2. `app:backup` : sauvegarde incomplète détectée (fait, décembre 2026).
3. Écran de jumelage : code relu à l'événement `hashchange` (fait, janvier 2027).
4. Passe de style et d'accessibilité : contour de focus et bordures des champs à 3:1 au moins en thème clair (Or sur Nuage : 1,75:1 ; Kraft : 1,58:1), zones tactiles de l'administration à 48 px (champs du Menu, historique du Carnet), `X-Content-Type-Options: nosniff` sur les fichiers statiques (`public/.htaccess`, `mod_headers` dans `<IfModule>`).
5. `composer.json` : licence AGPL réelle (au lieu de `proprietary`), `name` et `description`.
6. Dépendances : correctifs (`doctrine/orm` 3.8, PHPUnit, branche Dependabot `doctrine-bundle`) ; versions majeures et Symfony 8 en décision à part.
7. Selon le temps : index `orders (event_id, status)` à la place de `(event_id, updated_at)`, inutilisé ; `denyUnlessCsrfValid` et motif d'UUID communs ; `public/js/till.js` découpé ; effacement des remarques pour la cuisine des événements passés (seule donnée personnelle possible).
