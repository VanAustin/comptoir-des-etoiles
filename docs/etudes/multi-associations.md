# Étude : plusieurs associations sur une même installation

Décembre 2026. Étude seulement : **rien n'est codé avant le Carnaval du 27 février 2027**, ni pendant le gel qui le précède. Ce document sert à décider ; il ne change aucune règle du `CLAUDE.md` tant que la décision n'est pas prise (voir section 9).

## En bref

- **Faisable sans changer d'hébergement ni de domaine.** L'association n'est pas lue dans l'adresse : elle vient du compte connecté (administration) ou du jeton de la tablette (API). Pas de sous-domaine, pas de chemin `/a/uzein/…`, rien à demander à l'administrateur du serveur, et le service worker, le manifeste et la politique de sécurité restent identiques.
- **Le risque principal est la fuite entre associations**, pas la charge. Une association sur la table `event`, plus cinq tables qui la portent en double (`device`, `product`, `orders`, `admin_user`, `audit_log`), un filtre Doctrine en seconde barrière, et surtout des tests qui échouent dès qu'une nouvelle route oublie la vérification.
- **La charge de 10 associations un même samedi est faible** (de l'ordre de 15 à 30 requêtes par seconde, presque toutes des 304 à une lecture SQL). Ce qui ne tient pas à l'échelle, c'est **vous** : astreinte pendant les événements des autres et plus aucune fenêtre de mise à jour libre le week-end.
- **Ordre de grandeur : 10 à 11 pull requests, 4 000 à 6 000 lignes modifiées tests compris**, soit plusieurs semaines de soirées. Je propose une version réduite (sections 8 et « Simplifications ») et un pilote avec **une seule** autre APE avant d'en ouvrir davantage.
- **Avant d'héberger une autre association**, deux points hors code : un accord de sous-traitance RGPD d'une page, et la licence, à régler avant d'héberger une autre association, pour la confiance et la cohérence avec la licence choisie (avis juridique à confirmer).

---

## 1. Modèle de données et étanchéité

### 1.1 Nouvelle entité `Association`

| Champ | Rôle |
| --- | --- |
| `id` | Clé interne. |
| `publicId` | UUID, utilisé dans les seules adresses qui désignent une association (logo, pages du SuperAdmin). Jamais l'`id` numérique dans une adresse : il dirait combien d'associations existent. |
| `name` | « APE Antoine de St Exupéry · Uzein ». Affiché dans l'en-tête de l'administration et du Carnet de bord. |
| `status` | `active`, `suspended`, `deletion_scheduled` (voir section 3). |
| `createdAt`, `suspendedAt`, `deletionScheduledAt` | Suivi de la vie de l'association. |
| `participationLabel`, `offeredLabel`, `palette`, `logoType` | Réglages (section 4). |
| `contact` | Facultatif : adresse de contact **de l'association** (pas d'une personne), pour vous seulement. |
| `dpaAcceptedAt` | Date d'acceptation de l'accord de sous-traitance (section 5). |

Le fuseau horaire (`APP_TIMEZONE`) reste un réglage de l'installation : toutes les associations visées sont en France métropolitaine. À revoir seulement si une association d'outre-mer se présente.

### 1.2 Quelles entités reçoivent une association

`Event` est la racine : presque tout en dépend déjà (`ON DELETE CASCADE` sur `device`, `product`, `orders`). Mais un filtre Doctrine ne peut ajouter une condition que sur les colonnes **de la table interrogée** : `Order::find($id)` ne passe pas par `event`. D'où une colonne `association_id` en double là où le code va chercher un objet directement par son identifiant.

| Table | `association_id` | Pourquoi |
| --- | --- | --- |
| `event` | **oui**, NOT NULL | Racine. « Un seul événement actif » devient « un seul par association ». |
| `device` | **oui**, NOT NULL | Lue par l'empreinte du jeton à chaque requête ; routes `/admin/tablettes/{id}/…`. |
| `product` | **oui**, NOT NULL | Routes `/admin/menu/{id}/…` ; identifiants d'articles envoyés par les caisses. |
| `orders` | **oui**, NOT NULL | Route `/admin/carnet/commande/{id}/annuler` ; UUID venus des tablettes. |
| `admin_user` | **oui**, nullable | Null pour le SuperAdmin seulement (contrainte vérifiée par le code et un test). |
| `audit_log` | **oui**, nullable | Null pour les actions de la plateforme (création d'une association…). |
| `order_line`, `product_component` | non | Toujours atteintes par leur commande ou leur formule, jamais par leur propre identifiant. |
| `invitation`, `support_grant` (nouvelles) | oui | Sections 2 et 3. |

**Cohérence des doubles.** Une commande doit avoir la même association que son événement. Une clé étrangère composée `(event_id, association_id)` le garantirait en base, mais Doctrine ne sait pas la décrire et `schema:validate` échouerait en CI : trop coûteux. À la place :

- l'association n'est **jamais** passée par un formulaire ni par l'API : elle est recopiée depuis l'événement dans le constructeur (`new Order($event, …)` pose `association = $event->getAssociation()`), sans accesseur `setAssociation` ;
- une commande `app:tenancy:check` (lecture seule) cherche les lignes dont l'association diffère de celle de leur événement, à lancer après la migration et avant chaque ouverture d'une nouvelle association ;
- un test fait la même requête après chaque scénario des tests d'étanchéité.

**Contraintes d'unicité.** `device (event_id, till_letter)` et `orders (event_id, till_letter, number)` restent justes (l'événement appartient à une seule association). `orders.uuid` et `device.token_hash` restent uniques sur toute l'installation : c'est voulu (voir 1.4). `admin_user.username` reste unique sur toute l'installation : la page de connexion ne sait pas encore de quelle association il s'agit.

### 1.3 Trois barrières, dans cet ordre d'importance

**1. Le code (barrière principale).** Toute lecture part de l'association courante :

- un service `CurrentAssociation` donne l'association de l'administrateur connecté, ou celle de la tablette authentifiée ; il lève une exception s'il n'y en a pas (jamais de valeur par défaut) ;
- `EventRepository::findActive()` (12 appels aujourd'hui) devient `findActive(Association $association)` ; `activate()` ne désactive que les événements **de la même association** (aujourd'hui, activer un événement d'une association désactiverait celui de toutes les autres) ;
- chaque route d'administration qui reçoit `{id}` (événements, menu, tablettes, annulation d'une commande, `?evenement=` du Menu et du Carnet, événement source de « Reprendre le menu ») passe par une méthode `findOneInAssociation($id, $association)` et répond **404**, jamais 403 (ne pas confirmer qu'un identifiant existe ailleurs) ;
- l'API est déjà bornée à l'événement de la tablette (`findOneInEvent`, `findOpen($event)`…) : il reste à vérifier les identifiants d'articles reçus dans `POST /api/orders` (article d'un autre événement : 422, comme aujourd'hui) et le cas de l'UUID déjà connu (1.4).

**2. Le filtre Doctrine (seconde barrière).** Un `SQLFilter` ajoute `association_id = :courante` sur les tables du tableau ci-dessus. Il est activé par un écouteur `kernel.request` placé **après** le pare-feu, dès que l'utilisateur est connu. Ses limites, à écrire en tête de la classe :

- il ne s'applique pas au SQL écrit à la main (`Revisions`, `BackupCommand`) : `Revisions` ne travaille que par identifiant d'événement, déjà vérifié ; la sauvegarde est globale par nature ;
- il ne s'applique pas à un objet déjà chargé dans la mémoire de Doctrine pendant la requête ;
- il doit être **désactivé** pour les trois recherches qui précèdent toute association : l'empreinte du jeton, l'empreinte du code d'appairage, l'identifiant de connexion. Elles sont globales par construction (empreintes SHA-256, comparaison `hash_equals`) ;
- les pages du SuperAdmin ne l'utilisent pas : elles passent par des requêtes d'agrégats dédiées (section 3).

Le filtre ne remplace jamais une vérification dans le code : il transforme un oubli en « page introuvable » au lieu d'une fuite.

**3. Les tests (barrière qui dure).** Voir 1.5. C'est elle qui protège le projet quand il sera repris par des bénévoles.

### 1.4 Tablettes et jetons

- Une tablette appartient à un événement, donc à une association ; `device.association_id` évite une jointure à chaque requête. La lecture unique de l'interrogation (`PollRevisionTest`) devient « tablette, événement et association lus ensemble » : toujours **une** requête SQL.
- Le jeton ne contient pas l'association : elle est lue en base à partir de l'empreinte. Rien ne change sur la tablette, ni dans IndexedDB, ni dans la file d'attente.
- Le code d'appairage reste unique sur toute l'installation (8 caractères, 10 minutes) : la page `/appairer` n'a pas besoin de savoir de quelle association il s'agit.
- **UUID déjà connu dans une autre association** (`POST /api/orders`, idempotence) : aujourd'hui `sameDeviceOrFail` refuse. À garder, avec un message qui ne renvoie **rien** de la commande existante (ni numéro, ni état). La probabilité d'une collision d'UUID v4 est nulle en pratique : ce cas ne peut venir que d'une tablette malveillante.
- Association suspendue : l'authentification répond 401 avec un message clair ; la file d'attente de la caisse garde ses commandes (une commande gardée n'est jamais effacée sans accord, règle actuelle).
- L'`ETag` contient déjà l'identifiant de l'événement : deux associations aux mêmes révisions n'ont jamais la même empreinte.

### 1.5 Tests qui prouvent l'étanchéité

Données communes : deux associations A et B, chacune avec un événement **actif en même temps**, un administrateur, une caisse, une cuisine, un écran Arrivées, des articles, des commandes à toutes les étapes, une commande à table, des entrées d'`AuditLog`.

**Tests de structure (empêchent l'oubli pour l'avenir)**

1. `TenancyMappingTest` : parcourt les métadonnées Doctrine ; toute entité a une association ou figure dans une liste explicite (`Association`, `OrderLine`, `ProductComponent`). Une nouvelle entité sans décision fait échouer la CI.
2. `TenancyRoutesTest` : parcourt le routeur ; toute route `/admin/…` ou `/api/…` avec un paramètre (`{id}`, `{uuid}`) doit figurer dans la liste des routes couvertes par `CrossAssociationAdminTest` ou `CrossAssociationApiTest`. Une nouvelle route sans test fait échouer la CI.
3. `TenancyConsistencyTest` : la requête de `app:tenancy:check` ne trouve aucune ligne incohérente après chaque scénario.

**Administration (`CrossAssociationAdminTest`), connecté comme administrateur de B**

4. Chaque route avec l'`{id}` d'un objet de A (fiche et activation d'un événement, article et formule, retrait, tablette : réglages, code, nouveau code, révocation, suppression ; annulation d'une commande ; `?evenement=` du Menu, du Carnet et de l'export CSV ; événement source de « Reprendre le menu ») répond 404, en GET comme en POST avec un jeton CSRF valide, **ne modifie rien** (relecture en base) et n'écrit aucune entrée d'`AuditLog`.
5. Les listes (événements, tablettes, tablettes retirées, menu, Carnet, événements passés, En direct et son JSON, liste des événements sources de « Reprendre le menu ») ne contiennent aucun nom, numéro ou montant de A (vérifié par des noms d'articles et de tablettes propres à A, absents de la réponse).
6. Activer un événement de B laisse l'événement actif de A actif.
7. Les exports CSV de B ne contiennent aucune ligne de A.
8. Le logo de l'administration de B est celui de B ; sans logo, le logo générique, jamais celui de A.
9. Inviter un administrateur, réinitialiser un mot de passe, révoquer un compte : impossible sur un compte de A.

**API (`CrossAssociationApiTest`), avec les tablettes de B**

10. `GET /api/orders`, `/api/board`, `/api/menu`, `/api/till/orders` ne renvoient que des données de B, alors que A a des commandes en cours.
11. `POST /api/orders/{uuid}/status`, `/return`, `/undo`, `/api/till/orders/{uuid}/given` avec l'UUID d'une commande de A : 404, commande de A inchangée.
12. `POST /api/orders` avec un article de A : 422 ; avec l'UUID d'une commande de A : refus sans aucune donnée de A dans la réponse.
13. Tablette d'une association suspendue : 401 sur toutes les routes, message clair.
14. `PollRevisionTest` : toujours une seule requête SQL pour une réponse 304, association comprise.

**SuperAdmin et assistance**

15. Le SuperAdmin sans accès d'assistance : 403 sur toute page `/admin/…` d'une association.
16. Les pages d'activité du SuperAdmin ne contiennent ni montant, ni nom d'article, ni remarque (recherche de « € », des noms d'articles et des remarques des données de test).
17. Accès d'assistance : refusé sans autorisation, refusé après l'expiration (y compris dans une session ouverte avant l'expiration), refusé après le retrait par l'association, refusé pour une autre association que celle qui l'a accordé ; en lecture seule, tout POST répond 403 ; ouverture, pages vues et fermeture tracées dans l'`AuditLog` de l'association.

**Données**

18. L'export d'une association ne contient aucune ligne d'une autre (recherche des identifiants et des noms de A dans l'export de B).
19. Après la suppression définitive de A : zéro ligne avec l'association de A dans **chaque** table (parcours des métadonnées), dossier du logo effacé, B intacte.

**Bruno** : `app:dev:bruno-fixtures` prépare deux associations ; une requête de refus par route avec paramètre (tablette de B sur une commande de A : 404).

---

## 2. L'accès

### 2.1 Comment l'association est identifiée

| Solution | Sur le VPS ISPConfig sans `sudo` | Coût dans le code | Verdict |
| --- | --- | --- | --- |
| **Sous-domaine** (`uzein.exemple.fr`) | Chaque sous-domaine à déclarer dans ISPConfig avec son certificat Let's Encrypt ; un certificat générique (`*.exemple.fr`) exige une validation DNS qu'ISPConfig ne fait pas sans l'administrateur. | Moyen : une origine par association, donc un service worker, un manifeste, une base IndexedDB chacun (bonne isolation dans le navigateur). | **Non** : dépend de l'administrateur du serveur à chaque nouvelle association. |
| **Chemin** (`/a/uzein/caisse`) | Rien à faire sur le serveur. | Lourd : toutes les adresses en dur du JavaScript (`/api/…`, liste du service worker, `AppShell::PAGES`, `NEVER_CACHED`), portée du service worker, manifeste, tests. | **Non** : beaucoup de risques pour un bénéfice d'affichage. |
| **Aucune : l'association vient du compte ou du jeton** | Rien à faire sur le serveur. | Faible : `CurrentAssociation` lit l'utilisateur connecté. | **Recommandé.** |

Conséquences de la solution recommandée :

- une seule adresse, une seule page de connexion, au nom du produit (« Le Comptoir des étoiles ») ; le nom de l'association apparaît après la connexion ;
- l'accueil public (`/`) et les écrans de service mis en cache ne montrent **aucune** donnée d'association (logo générique) : ils sont gardés hors ligne pour toutes les tablettes ;
- une personne membre de deux APE a deux comptes. C'est rare et plus clair.

### 2.2 Comptes d'administration par association

- `AdminUser` reçoit son association. **Un seul rôle** par association (`ROLE_ADMIN`), comme aujourd'hui : pas de « trésorier en lecture seule » ni de « bénévole » dans cette version (voir Simplifications).
- Plusieurs administrateurs par association (deux ou trois en pratique). Page « Administrateurs » : liste (identifiant, créé le, dernière connexion), « Inviter un administrateur », « Retirer l'accès » (confirmé dans la page, tracé). Une association ne peut pas retirer son dernier administrateur.
- Aucune adresse e-mail obligatoire : l'application n'envoie pas de courriel (`symfony/mailer` serait une dépendance nouvelle et un serveur d'envoi à surveiller).
- Mot de passe oublié : un autre administrateur de l'association, ou le SuperAdmin, crée un **lien de réinitialisation** à usage unique (24 h), transmis à la main. `app:admin:password` reste pour l'installation à une seule association.
- Règles inchangées : 12 caractères minimum, `login_throttling`, CSRF, expiration après 2 heures, « Rester connectée » (le cookie est signé avec l'empreinte du mot de passe : une réinitialisation déconnecte tous les appareils).
- Association suspendue : connexion refusée avec un message (« L'accès de votre association est suspendu. Contactez … »).

### 2.3 Invitation du premier administrateur (pas d'inscription libre)

Même principe que l'appairage des tablettes, déjà éprouvé :

1. Le SuperAdmin crée l'association (nom) : l'application affiche un **lien d'invitation** `/invitation#jeton=…` (après le `#` : jamais envoyé au serveur ni gardé dans ses journaux), valable 7 jours, à usage unique. Le serveur ne garde que l'empreinte SHA-256 du jeton.
2. Vous transmettez ce lien vous-même (courriel personnel, SMS).
3. La personne invitée choisit son identifiant et son mot de passe, et coche l'accord de sous-traitance (section 5). Le compte est créé, le lien ne sert plus.
4. Lien expiré : « Ce lien n'est plus valable. Demandez-en un nouveau. » ; le SuperAdmin en crée un autre.

Le même mécanisme sert aux administrateurs suivants (invités par l'association) et aux réinitialisations. Table `invitation` : association, empreinte, type (`admin`, `reset`), compte visé (réinitialisation), créée par, expire le, utilisée le. Tracé : `admin.invite`, `admin.join`, `admin.reset_link`, `admin.reset`.

`app:install` reste : sur une installation neuve, il crée la première association et son administrateur, comme aujourd'hui. Une autre association qui installe le projet chez elle ne voit jamais les pages du SuperAdmin.

---

## 3. Le rôle SuperAdmin

### 3.1 Le compte

- Créé par une commande seulement : `php8.4 bin/console app:superadmin:create` (mêmes règles de saisie que `app:install`, 16 caractères minimum). Aucun SuperAdmin livré.
- `AdminUser` avec `ROLE_SUPER_ADMIN` et **sans association**. Il **n'a pas** `ROLE_ADMIN` : par défaut il ne voit rien de l'intérieur des associations.
- **Compte séparé de votre compte d'administratrice d'Uzein.** Vous gardez votre compte Uzein pour l'APE, et le compte SuperAdmin pour la plateforme.
- Pas de « Rester connectée » ; expiration après 30 minutes d'inactivité ; chaque connexion tracée (`superadmin.login`).
- Double authentification : souhaitable, mais elle demande soit une dépendance (`scheb/2fa-bundle`), soit un code TOTP écrit à la main, ce que le projet refuse pour l'authentification. À décider plus tard (voir 8.3).
- Pages sous `/plateforme`, protégées par `access_control` (`ROLE_SUPER_ADMIN`). Pas d'expression `allow_if` (elle demande `symfony/expression-language`) : un voteur suffit.

### 3.2 Créer, suspendre, supprimer

| Action | Effet | Garde-fous |
| --- | --- | --- |
| **Créer** | Association + lien d'invitation (2.3). | Tracé `association.create`. |
| **Suspendre** | Connexions refusées, tablettes en 401, données intactes. Réversible (« Réactiver »). | Avertissement bien visible si un événement de l'association est actif et daté d'aujourd'hui ou de demain (une suspension en plein Loto bloque les caisses ; les commandes hors ligne restent dans les tablettes). Motif obligatoire, tracé `association.suspend`. |
| **Supprimer** | 1) l'association passe en `deletion_scheduled` (suspendue) ; 2) **30 jours plus tard**, `app:association:purge` efface tout (section 5.3). | Confirmé dans la page en tapant le nom de l'association. Annulable pendant 30 jours. Export proposé avant. Tracé `association.delete_scheduled`, puis `association.purged` (ce dernier gardé dans l'`AuditLog` de la plateforme, sans données de l'association). |

La purge passe par une commande en SSH plutôt que par une tâche planifiée : vous n'avez pas besoin de `cron` (ISPConfig en propose, mais une commande lancée à la main se vérifie mieux), et une suppression définitive mérite un geste volontaire.

### 3.3 Voir l'activité sans voir les ventes

Page `/plateforme`, une ligne par association, faite de requêtes d'agrégats qui ne lisent **aucun** montant, article, remarque ni moyen de paiement :

- nom, état, date de création, dernière connexion d'un administrateur ;
- événement actif (nom et date), **prochains événements** (dates) : c'est ce qui vous permet de choisir une fenêtre de mise à jour (section 6.4) ;
- tablettes : appairées, vues dans les 5 dernières minutes, dernière vue ;
- nombre de commandes par événement, sans montant. **À décider** : ce nombre dit déjà quelque chose de l'activité. Je le recommande (il sert à repérer une caisse qui n'envoie plus rien), mais vous pouvez préférer seulement « des commandes reçues dans la dernière heure : oui / non ».
- taille approximative des données (nombre de lignes), utile pour les sauvegardes.

### 3.4 Accès d'assistance

L'association accorde l'accès ; vous ne pouvez pas le prendre.

- Page « Assistance » de l'administration de l'association : « Autoriser l'assistance pendant 2 heures » (ou 24 heures), avec une raison facultative. Table `support_grant` : association, accordé par, de, jusqu'à, retiré le.
- Tant que l'accès est ouvert, un bandeau s'affiche sur **toutes** les pages de l'administration de l'association : « Assistance ouverte jusqu'à 18 h 30 » avec « Fermer l'assistance ».
- Côté SuperAdmin : « Ouvrir l'administration de cette association » n'apparaît que pendant un accès valide. La session reçoit l'association en cours d'assistance ; `CurrentAssociation` la renvoie ; un écouteur revérifie à **chaque** requête que l'accès est toujours valide (expiration ou retrait : retour à `/plateforme`).
- **Lecture seule dans cette version** : tout POST est refusé (403) pendant l'assistance. La plupart des demandes sont « je ne trouve pas », « pourquoi ce chiffre » : la lecture suffit, et on évite qu'une erreur de votre part modifie une caisse. Une assistance en écriture viendra si le besoin se confirme, avec une case à cocher séparée par l'association.
- Tout est tracé dans l'`AuditLog` **de l'association**, au nom `superadmin:<identifiant> (assistance)` : accès accordé, ouvert, pages consultées (une ligne par page, adresse sans paramètre sensible), fermé ou expiré. L'association voit ces lignes dans sa page « Assistance » (dernières 30 entrées) : c'est la première page de journal visible dans l'administration (elle anticipe la piste « Journal visible » du `CLAUDE.md`).
- `switch_user` de Symfony a été écarté : il fait prendre l'identité d'un administrateur précis (le journal deviendrait trompeur) et ne revérifie pas l'expiration à chaque requête.

---

## 4. Réglages par association

| Réglage | Proposition | Pourquoi ainsi |
| --- | --- | --- |
| **Nom** | Texte de 3 à 80 caractères, page « Notre association » (administrateur), tracé. | Affiché dans l'en-tête de l'administration, du Carnet, des exports CSV. Jamais sur les écrans de service (inutile en caisse, et ils sont communs dans le cache). |
| **Logo** | PNG, JPEG ou WebP, 300 Ko au plus, 1000 × 1000 px au plus, déposé depuis la même page. Rangé dans `var/uploads/associations/<publicId>/logo.<ext>`, hors de `public/` et hors du dépôt. Servi par `/admin/logo` (session, association courante) avec le type vérifié, `X-Content-Type-Options: nosniff`, `Cache-Control: private`. | Pas de SVG (script possible), comme aujourd'hui. Vérification par les premiers octets et `getimagesize()` (PHP de base, sans l'extension GD). Pas de réencodage de l'image (il demanderait GD dans Docker et sur le serveur). Le logo n'apparaît plus sur l'accueil public (voir 2.1). |
| **Couleurs** | **Une palette au choix parmi 4 à 6 palettes préparées** (Renard par défaut), plutôt que des couleurs libres. Chaque palette est un fichier de `public/css/palettes/`, appliqué par un attribut `data-palette` sur `<html>` : par Twig dans l'administration, par le JavaScript des écrans de service (valeur reçue dans `GET /api/menu`, gardée dans IndexedDB). | Des couleurs libres casseraient les contrastes de 4,5:1 vérifiés pour la charte, en clair et en sombre. Les palettes se testent une fois pour toutes (comme `CategoryColorsTest`), restent en cache hors ligne, et respectent la politique de sécurité (aucun style en ligne, aucun CSS généré). Seules les couleurs d'action changent : Or, Sauge, Erreur gardent leur sens d'état. |
| **Libellé « Participation »** | Texte de 3 à 40 caractères, défaut « Participation APE ». | Envoyé dans `GET /api/menu` (changement = `flushMenu()`). Figé sur la ligne de commande au moment de la vente, comme aujourd'hui. Utilisé dans le Carnet et le CSV. |
| **Libellé « Offert »** | Texte de 3 à 40 caractères, défaut « Offert · membre APE ». | Même circuit. |

Le mot « APE » apparaît aujourd'hui en dur dans environ 28 endroits (gabarits, JavaScript, PHP) et dans les fiches de `docs/procedures/` : à remplacer par les libellés ci-dessus ou par « association ». Les fiches restent écrites pour Uzein ; une version générique est à prévoir seulement si d'autres APE la demandent.

Le nom du produit (« Le Comptoir des étoiles »), le manifeste et les icônes de l'application restent communs à toute l'installation.

---

## 5. Données et RGPD

> Je ne suis pas juriste : cette section dit quoi préparer, à faire relire (le guide du sous-traitant de la CNIL propose des clauses types).

### 5.1 Qui est responsable de quoi

- Chaque association est **responsable du traitement** de ses données (ses comptes, ses ventes).
- Vous devenez **sous-traitante** pour elles (vous hébergez et vous pouvez techniquement tout lire). Le RGPD (article 28) demande alors un contrat : **un accord de sous-traitance d'une page**, coché au moment de l'invitation (date gardée dans `Association.dpaAcceptedAt`) : ce que vous stockez, où (OVHcloud, France), combien de temps, la sécurité, l'assistance seulement sur autorisation, la notification d'une violation, la suppression à la fin.
- Pour vos propres besoins (comptes SuperAdmin, journal de la plateforme), vous êtes responsable : une ligne dans un registre des traitements suffit.

### 5.2 Ce que l'installation stockera pour chaque association

| Donnée | Personnelle ? | Remarque |
| --- | --- | --- |
| Nom, réglages, logo, contact de l'association | Non (sauf si le contact est une adresse personnelle : demander une adresse de l'association) | |
| Comptes d'administration : identifiant, empreinte du mot de passe, créé le, dernière connexion | **Oui** (l'identifiant est souvent un prénom) | Recommander un prénom ou un pseudonyme, pas une adresse e-mail. |
| `AuditLog` : auteur (identifiant), action, valeurs avant et après | **Oui**, par l'identifiant | Aucune adresse IP stockée en base aujourd'hui : à garder ainsi. |
| Événements, menus, tablettes (noms), commandes | Non | Aucune donnée de client : principe à garder. |
| Remarque pour la cuisine (140 caractères) | **Possible** (un nom écrit malgré l'aide) | Seule donnée personnelle possible côté ventes. |
| Accès d'assistance | Oui (qui a accordé, quand) | |
| Hors base : journaux d'Apache (adresses IP), cache de limitation des tentatives (IP, 15 minutes), sessions | Oui (IP) | Durée fixée par ISPConfig pour les journaux : à vérifier dans la page du site. |

### 5.3 Export et suppression complète

- **Export par l'association, sans vous** : les exports CSV existants du Carnet de bord, par événement, plus un CSV « Administrateurs et journal ». C'est ce dont le trésorier a besoin pour ses comptes.
- **Export complet, sur demande** : `app:association:export <publicId>` écrit, comme `app:backup`, un fichier SQL limité à l'association (même écriture sous nom provisoire, relue puis renommée), plus une copie du logo. Vous le transmettez à l'association. Ce fichier sert aussi de « sauvegarde avant suppression ».
- **Suppression complète** : `app:association:purge <publicId>`, seulement pour une association en `deletion_scheduled` depuis 30 jours. Dans une transaction : `audit_log`, `support_grant`, `invitation`, `admin_user`, puis `event` (qui efface en cascade tablettes, articles, formules, commandes et lignes), puis l'association ; ensuite le dossier `var/uploads/associations/<publicId>/`. Elle affiche le nombre de lignes effacées par table et vérifie qu'il n'en reste aucune (test 19).
- Les **sauvegardes** déjà faites contiennent encore l'association : l'accord de sous-traitance l'annonce (« effacée des sauvegardes au plus tard 30 jours après la suppression », voir 5.4).

### 5.4 Sauvegardes

- `app:backup` reste **globale** (toute l'installation) : une restauration est une restauration de tout. Elle prend toutes les associations dans le même instantané cohérent, et ne change pas de procédure.
- À ajouter : une copie de `var/uploads/` (les logos ne sont pas dans la base), par exemple `tar` dans `var/backups/` au même moment.
- **Rotation** : garder les sauvegardes 30 jours sur le serveur et sur le Mac, puis les effacer. C'est ce qui rend la suppression d'une association réellement complète.
- Restaurer **une seule** association depuis une sauvegarde globale n'est pas prévu : trop de risques d'écraser les autres. En cas de besoin, l'export complet (5.3) fait foi.
- Le Mac qui reçoit les sauvegardes contient désormais les données de plusieurs associations : disque chiffré (FileVault) obligatoire, à écrire dans l'accord.

### 5.5 Durées de conservation (proposition)

| Donnée | Durée |
| --- | --- |
| Commandes et événements | Tant que l'association les garde ; elle peut supprimer un événement passé (fonction à ajouter, confirmée, tracée). Le trésorier garde ses comptes par l'export CSV : l'application n'est pas la comptabilité. |
| Remarques pour la cuisine | Effacées 30 jours après l'événement (commande `app:retention:purge` ; déjà dans les pistes de l'audit du 16 novembre). |
| `AuditLog` | 2 ans, puis effacé. |
| Invitations et liens de réinitialisation | Effacés 30 jours après expiration ou usage. |
| Accès d'assistance | 1 an. |
| Association sans aucune connexion depuis 18 mois | Vous la contactez ; sans réponse sous 3 mois, suppression programmée (règle écrite dans l'accord). |
| Association supprimée | Purge à J+30, sauvegardes à J+60 au plus tard. |
| Sauvegardes | 30 jours. |

---

## 6. La charge

### 6.1 Ce que fait une association pendant un événement

D'après les rythmes actuels (`poll-rules.js`, `CLAUDE.md`) :

| Appareil | Rythme | Requêtes par seconde |
| --- | --- | --- |
| Cuisine (passe) | `GET /api/orders` toutes les 3 s, 2 s pendant 30 s après un changement | 0,33 à 0,5 |
| Arrivées (facultatif) | `GET /api/board`, même rythme | 0,33 à 0,5 |
| En direct (téléphone, si ouvert) | même rythme | 0,33 à 0,5 |
| Chaque caisse | suivi toutes les 10 s, menu toutes les 30 s, plus une commande et une relecture du menu par vente | 0,15 à 0,25 |

- Association type du Loto (2 caisses, 1 cuisine, 1 Arrivées, 1 En direct) : **1,3 à 2 requêtes par seconde**.
- Grosse association (4 caisses, 2 cuisines, 1 Arrivées, 1 En direct) : **2,5 à 3,5 requêtes par seconde**.
- **10 associations le même samedi, toutes au plus fort en même temps : 15 à 30 requêtes par seconde.** Le chiffre réaliste est plus bas : les heures de pointe ne coïncident pas toutes.

### 6.2 Ce que coûte une requête

- Plus de 9 réponses sur 10 sont des **304** : une seule lecture SQL (tablette, événement et association par l'empreinte du jeton, colonne indexée), plus l'écriture de la limitation de débit (cache fichiers de Symfony) et, au plus une fois par minute et par tablette, la mise à jour de « vue pour la dernière fois ».
- Avec OPcache et l'autochargement figé (`--classmap-authoritative`), une 304 prend de l'ordre de 10 à 30 ms de processeur. 30 requêtes par seconde × 25 ms ≈ **0,75 cœur** au plus fort. MySQL voit quelques dizaines de lectures simples par seconde : négligeable.
- Les écritures ne se gênent pas entre associations : le compteur de révision verrouille la ligne de **son** événement seulement.
- Le facteur limitant réel reste le **réseau de chaque lieu** (partage de connexion 4G), pas le serveur. Et le nombre de processus PHP-FPM autorisés pour le site par ISPConfig (souvent 10 par défaut) : à 25 ms par requête, 30 requêtes par seconde n'en occupent qu'un ou deux en moyenne, mais une lenteur de MySQL ou du disque peut les remplir d'un coup.

Ces chiffres sont des estimations. **À mesurer avant d'ouvrir une deuxième association** : `ab` (ApacheBench, présent dans l'image Docker `php:apache`) sur `GET /api/orders` avec `If-None-Match`, depuis le conteneur, pour connaître le temps d'une 304 ; puis, sur la production, un `curl -w '%{time_total}'` en dehors de tout événement. Pas d'essai de charge sur la production.

### 6.3 Ce qu'il faudrait surveiller (sans rien payer)

- **Erreurs 500** dans le journal d'erreurs du site (voir `docs/hebergement.md`), la veille et le lendemain de chaque samedi chargé.
- **Temps de réponse** : `received_at` moins `created_at` des commandes en ligne (déjà enregistrés) ; un écart qui grandit signale un serveur lent. À afficher dans la page d'activité du SuperAdmin (médiane par association, sans montant).
- **Tablettes vues dans les 5 dernières minutes** (page d'activité) : une cuisine qui disparaît en plein événement.
- **« server reached pm.max_children »** dans le journal de PHP-FPM, si ISPConfig vous le donne ; sinon demander à l'administrateur du serveur où le lire.
- **Place sur le disque** : sauvegardes, cache de la limitation de débit (`php8.4 bin/console cache:pool:prune` de temps en temps).
- **Facultatif** : un service gratuit de surveillance de disponibilité qui appelle la page d'accueil toutes les 5 minutes et vous écrit si elle ne répond plus. C'est un service extérieur qui connaîtra l'adresse du site : à décider.

### 6.4 Le vrai problème d'échelle : les mises à jour et l'astreinte

Aujourd'hui : « jamais pendant un événement ni pendant le gel des trois jours qui le précèdent ». Avec 10 associations, il y a un événement presque chaque week-end de l'année scolaire : la règle devient « **mise à jour du lundi au mercredi soir, seulement si aucun événement n'est prévu dans les 3 jours** », vérifiée dans la page d'activité (calendrier des prochains événements). Une mise à jour ratée touche **toutes** les associations à la fois.

Et pendant leurs événements, c'est vers vous qu'elles se tourneront. Je recommande d'écrire noir sur blanc dans l'accord : service bénévole, **sans garantie de disponibilité ni d'assistance le jour de l'événement**, avec le mode hors ligne comme filet (il protège les commandes même si le serveur tombe).

---

## 7. La migration

Objectif : passer en multi-associations avec Uzein comme seule association, sans perte, avec un retour arrière possible tant qu'aucune autre association n'existe.

### 7.1 Quand

Après le Carnaval (27 février), dans une semaine sans événement d'Uzein ni dans les 3 jours suivants (vacances de printemps, par exemple). Rien de cette étude n'entre en production avant.

### 7.2 Préparation

1. **Répéter la migration sur une copie de la production** : importer la dernière sauvegarde dans une base à part du Docker (`comptoir_migration`, comme `comptoir_bruno`), lancer les migrations, `app:tenancy:check`, puis les retours arrière, puis les migrations à nouveau. Comparer le nombre de lignes de chaque table avant et après.
2. Noter le commit et la version de migration en production (`git rev-parse HEAD`, `doctrine:migrations:current`) : c'est le point de retour.

### 7.3 Les migrations (MySQL : une migration ratée à mi-chemin n'est pas annulée)

Les changements de structure de MySQL ne se font pas dans une transaction : une migration qui échoue au milieu laisse la base à moitié modifiée. D'où **plusieurs petites migrations**, chacune simple à défaire :

1. Créer `association`, y insérer une ligne (nom provisoire « Mon association », renommée ensuite depuis l'administration : le nom d'Uzein n'est écrit nulle part dans le code).
2. Ajouter `association_id` **nullable** sur `event`, `device`, `product`, `orders`, `admin_user`, `audit_log`.
3. Remplir : `UPDATE … SET association_id = <id>` pour chaque table (pour `orders`, `device`, `product` : par jointure avec `event`, pour que la règle de cohérence soit vraie dès le départ).
4. Passer en NOT NULL (sauf `admin_user` et `audit_log`), ajouter les clés étrangères et les index (`event (association_id, active)`, `orders (association_id, …)`).
5. Créer `invitation` et `support_grant`.

Chaque `down()` défait seulement sa propre étape. Les migrations 2 à 4 refusent leur retour arrière **s'il existe plus d'une association** (comme `Version20261223135918` le fait pour « espèces + carte ») : à partir de là, revenir en arrière perdrait des données.

### 7.4 Le jour de la mise à jour

Procédure habituelle de `docs/hebergement.md` (section 3), plus :

- après `doctrine:migrations:migrate` : `php8.4 bin/console app:tenancy:check` (doit répondre « Aucune incohérence ») ;
- copier (et non déplacer) `var/uploads/logo.*` vers `var/uploads/associations/<publicId>/` par `php8.4 bin/console app:tenancy:move-logo`, qui laisse l'ancien fichier en place pour le retour arrière ;
- `php8.4 bin/console app:superadmin:create` ;
- se connecter avec le compte Uzein : le nom de l'association, le Menu, le Carnet de bord, les événements passés doivent être inchangés ; renommer l'association.

Les tablettes n'ont **rien à refaire** : leurs jetons restent valables (la ligne `device` ne change que par sa nouvelle colonne). Le service worker change de version : bandeau « Recharger ».

### 7.5 Une phase « une seule association »

Les pages `/plateforme` et l'invitation restent masquées par un réglage (`APP_MULTI_ASSOCIATIONS=0` dans `.env.local`) pendant au moins un événement réel d'Uzein. Le code multi-associations tourne donc d'abord avec une seule association, en conditions réelles, et le retour arrière reste possible. On n'invite la deuxième association qu'ensuite.

### 7.6 Retour arrière

- Avant toute deuxième association : `doctrine:migrations:migrate <version notée>` avec le nouveau code, **puis** `git reset --hard <commit noté>`, cache effacé et reconstruit (procédure actuelle, section 3.9). Le logo d'origine est toujours en place.
- Après l'arrivée d'une deuxième association : pas de retour arrière de structure ; on corrige vers l'avant. En dernier recours, restauration de la sauvegarde globale, qui ramène **toutes** les associations à l'heure de la sauvegarde : à éviter, et à annoncer aux associations.

---

## 8. Découpage en pull requests, tailles, risques

### 8.1 Pull requests

Tailles : S < 300 lignes, M 300 à 900, L 900 à 2 000 (code et tests ; le projet compte aujourd'hui environ 9 000 lignes de PHP et autant de tests).

| # | Pull request | Taille | Dépend de | Production |
| --- | --- | --- | --- | --- |
| 0 | Cette étude | — | | |
| 1 | Préalables sans effet visible : `denyUnlessCsrfValid` et motif d'UUID communs (déjà dans l'audit du 16 novembre), routes d'administration par `{id}` regroupées derrière des méthodes de dépôt, données de test à deux événements | M | | oui, seule |
| 2 | Entité `Association`, colonnes et migrations (7.3), `CurrentAssociation`, `findActive(Association)`, `activate()` par association, `app:tenancy:check` ; aucune page nouvelle | L | 1 | avec 3 |
| 3 | Étanchéité : `findOneInAssociation` dans chaque contrôleur, filtre Doctrine et son écouteur, tests 1 à 14, fixtures Bruno à deux associations | L | 2 | avec 2, puis phase 7.5 |
| 4 | Réglages : page « Notre association » (nom, libellés Participation et Offert), logo par association, `app:tenancy:move-logo`, mot « APE » retiré du code | M | 3 | oui |
| 5 | SuperAdmin : `app:superadmin:create`, `/plateforme` (liste, créer, suspendre, réactiver), invitations, réglage `APP_MULTI_ASSOCIATIONS` | L | 3 | oui, masqué |
| 6 | Administrateurs par association : inviter, retirer, liens de réinitialisation, refus à la connexion d'une association suspendue | M | 5 | oui |
| 7 | Accès d'assistance en lecture seule, bandeau, journal visible dans la page « Assistance » | M | 5 | oui |
| 8 | Données : `app:association:export`, suppression programmée et `app:association:purge`, `app:retention:purge`, copie de `var/uploads` dans la sauvegarde, tests 18 et 19 | M | 5 | oui |
| 9 | Page d'activité : tablettes vues, prochains événements, nombre de commandes, temps de réception | S à M | 5 | oui |
| 10 | Documentation : `CLAUDE.md` (section 9), `docs/hebergement.md` (migration, accueil d'une association, fenêtre de mise à jour, rotation des sauvegardes), `README.md`, accord de sous-traitance, registre | M | | avec 5 |
| 11 | Palettes de couleurs (facultative) | M | 4 | quand prête |

Total : de l'ordre de **4 000 à 6 000 lignes modifiées**. En soirées de bénévole, comptez **2 à 3 mois** pour les PR 1 à 10, sans compter les retours d'un pilote.

Calendrier possible : mars-avril pour les PR 1 à 3 et la migration (vacances de printemps) ; phase « une seule association » avec Uzein jusqu'à la Kermesse ; PR 4 à 10 au printemps ; **pilote avec une seule autre APE à la rentrée de septembre 2027**.

### 8.2 Risques

| Risque | Gravité | Ce qui le réduit |
| --- | --- | --- |
| Une association voit les données d'une autre | **Très grave** (confiance, RGPD, notification d'une violation sous 72 h) | Trois barrières (1.3), tests de structure qui forcent un test par nouvelle route, revue de chaque PR avec cette seule question en tête, `app:tenancy:check`. |
| Migration à moitié appliquée | Grave | Petites migrations, répétition sur une copie de la production, retour arrière gardé possible tant qu'Uzein est seule. |
| Une mise à jour ratée bloque toutes les associations | Grave | Fenêtre de mise à jour (6.4), phase « une seule association », mode hors ligne. |
| Activer un événement désactive celui d'une autre association | Grave (caisses bloquées) | Test 6, corrigé dans la PR 2. |
| Votre disponibilité : astreinte pendant les événements des autres | **Le plus probable** | Pilote avec une seule APE ; accord sans garantie de disponibilité ; fiches bénévoles réutilisées. |
| Code rendu plus difficile à reprendre par des parents bénévoles | Moyen | Une seule notion nouvelle (`CurrentAssociation`), pas de magie : le filtre n'est qu'une seconde barrière. |
| Responsabilité juridique de sous-traitante | Moyen | Accord d'une page, données minimales, pas d'adresse e-mail, aucune donnée de client. |
| Compte SuperAdmin volé | Grave (accès à la plateforme) | Compte séparé, mot de passe long, pas de « Rester connectée », 30 minutes, connexions tracées, aucun accès aux ventes sans autorisation de l'association ; double authentification à décider. |
| Licence non réglée | Faible (confiance, cohérence avec la licence choisie) | À régler avant d'héberger une autre association (9.1). |

### 8.3 Décisions à prendre

1. Nombre de commandes visible par le SuperAdmin, ou seulement « activité oui / non » (3.3).
2. Double authentification du SuperAdmin : dépendance `scheb/2fa-bundle`, ou s'en passer (3.1).
3. Service extérieur de surveillance de disponibilité : oui ou non (6.3).
4. Durées de conservation (5.5), à valider avec un trésorier.
5. Nombre d'associations la première année : je propose **une seule en plus d'Uzein**, cinq au plus la deuxième.

### Simplifications retenues (ce qui me paraissait trop lourd)

| Demande ou idée | Trop lourd parce que | À la place |
| --- | --- | --- |
| Sous-domaine par association | Dépend de l'administrateur du serveur et de certificats à chaque association | Association lue dans le compte ou le jeton (2.1). |
| Couleurs libres | Contrastes à revérifier à chaque saisie, styles générés contraires à la politique de sécurité | Palettes préparées, et en dernier (PR 11). |
| Invitations par courriel | Dépendance `symfony/mailer`, serveur d'envoi, délivrabilité | Liens à usage unique transmis à la main (même principe que l'appairage). |
| Rôles fins (trésorier, bénévole…) | Matrice de droits à tester partout | Un seul rôle par association. |
| Assistance en écriture | Risque de modifier une caisse par erreur | Lecture seule ; l'écriture plus tard si besoin. |
| Export complet en libre-service (ZIP, JSON) | Extension `zip` absente, format à maintenir | CSV existants pour l'association, export SQL sur demande. |
| Restauration d'une seule association | Risque d'écraser les autres | Export complet avant suppression ; restauration globale en dernier recours. |
| Suppression immédiate | Une erreur est définitive | Suppression programmée à 30 jours, puis commande en SSH. |
| Double authentification écrite à la main | Contraire à la règle « composant audité pour l'authentification » | Décision 8.3.2. |

Et une alternative à garder en tête : **ne pas héberger les autres**, mais publier le projet pour que chaque APE l'installe chez elle (une installation, une association, comme aujourd'hui). Zéro astreinte pour vous ; en revanche, peu d'APE ont un serveur et quelqu'un pour le tenir. Les deux ne s'excluent pas : la PR 4 (réglages) sert aussi aux installations séparées.

---

## 9. Ce qui contredit le `CLAUDE.md` actuel

### 9.1 Section « Si le projet devient public »

| Aujourd'hui | Contradiction | Nouvelle rédaction proposée |
| --- | --- | --- |
| « Le nom, le logo, les couleurs et le nom de l'association sont configurables (fichier de configuration ou écran d'administration), sans toucher au code. » | Ils deviennent des réglages **par association**, en base, pas par installation. | « Le nom de l'association, son logo, sa palette de couleurs et les libellés "Participation" et "Offert" sont des réglages de chaque association (page "Notre association"). Le nom du produit, le manifeste et les icônes de l'application sont communs à l'installation. » |
| « Le logo de l'APE […] est déposé par chaque installation dans `var/uploads/`. » | Déposé par chaque association, depuis l'administration, dans `var/uploads/associations/<publicId>/`. Il n'apparaît plus sur l'accueil public. | « Le logo de chaque association n'est jamais commité : elle le dépose depuis l'administration (PNG, JPEG ou WebP, 300 Ko). Il s'affiche dans l'administration et le Carnet de bord ; l'accueil et les écrans de service gardent le logo générique. » |
| « Les droits d'auteur […] l'APE utilise l'application librement, comme tout le monde, au titre de la licence. » | Pas de contradiction bloquante : l'AGPL s'impose à ceux qui reçoivent le code, pas à la seule autrice, titulaire des droits. Mais `composer.json` dit `proprietary` et le dépôt est privé : à régler avant d'héberger une autre association, pour la confiance et la cohérence avec la licence choisie (avis juridique à confirmer). | Ajouter : « Licence AGPL-3.0 réglée (fichier `LICENSE`, `composer.json`) avant d'héberger une autre association ; lien "Code source" dans le pied de page de l'administration. » |
| « Projet développé par une seule personne : pas de contributions extérieures. » | Compatible. | Inchangé. |
| `SECURITY.md`, signalement privé | Compatible, plus important encore : une faille touche toutes les associations. | Ajouter dans `SECURITY.md` le délai de notification aux associations en cas de violation. |

Nouvelles lignes à ajouter à cette section : accord de sous-traitance, durées de conservation (5.5), rotation des sauvegardes, règle « aucune deuxième association avant un événement réel d'Uzein sur le nouveau code ».

### 9.2 Ailleurs dans le `CLAUDE.md`

- **Présentation** : « Application de caisse pour l'APE … d'Uzein » → « … conçue pour l'APE d'Uzein, hébergée pour plusieurs associations ».
- **Contraintes** : « Une seule installation, en ligne » : reste vrai (une installation, plusieurs associations), à préciser.
- **Administration** : « L'en-tête de chaque page affiche l'événement actif » → l'association et son événement actif ; « Pas de comptes utilisateurs pour les bénévoles » reste vrai.
- **Modèle de données** : ajouter `Association`, `Invitation`, `SupportGrant`, la colonne `association_id` et la règle de cohérence ; `AdminUser` « créé uniquement par la commande d'installation » → par la commande d'installation ou par invitation ; un seul événement actif **par association**.
- **Membres de l'APE** : « Participation APE » et « Offert · membre APE » deviennent des libellés par défaut.
- **Sécurité** : « Usage prévu : une APE, petite échelle » → plusieurs associations ; ajouter une sous-section « Étanchéité entre associations » (1.3, 1.5) et « SuperAdmin et assistance » (3) ; `app:admin:password` et les liens de réinitialisation ; tests obligatoires : ajouter l'étanchéité.
- **Production** : la règle de gel devient la fenêtre de mise à jour de 6.4 ; ajouter `app:tenancy:check` à la procédure.
- **Données et serveur** : `app:backup` reste global ; ajouter la copie de `var/uploads`, la rotation à 30 jours, `app:association:export` et `app:association:purge`.
- **Façon de travailler** : « Toute nouvelle route avec paramètre a son test d'étanchéité » ; Bruno avec deux associations.
- **Charte graphique** : « Aucune couleur en dur » reste vrai ; ajouter les palettes vérifiées par test.
- **Plus tard** : « Journal (`AuditLog`) visible dans l'administration » commence avec la page « Assistance ».

---

## 10. Décisions du 28 décembre 2026

En cas de différence avec les sections précédentes, cette section l'emporte.

### 10.1 Réponses aux questions de la section 8.3

1. **Activité vue par le SuperAdmin** : seulement « activité dans la dernière heure : oui / non », les tablettes vues et les prochains événements. Pas de nombre de commandes.
2. **Double authentification du SuperAdmin** : oui, avec `scheb/2fa-bundle` (TOTP). Obligatoire avant d'accueillir une deuxième association ; pas nécessaire pendant la phase « Uzein seule ».
3. **Surveillance de disponibilité** : oui, par un service externe et gratuit, sur la page d'accueil seulement.
4. **Durées de conservation** : proposition de la section 5.5 retenue, à valider avec la trésorière.
5. **Nombre d'associations la première année** : une seule en plus d'Uzein.

### 10.2 Calendrier

- **Rien avant le Carnaval** du 27 février 2027.
- **Vacances de printemps** : PR 1 à 3 et migration, pour que le **vide-grenier du 23 mai** soit le premier événement réel sur le nouveau code, avec Uzein seule.
- **Après la kermesse** : décision d'ouvrir, ou non, à une autre APE.
- Seule la PR 1 est utile dans tous les cas : la décision de lancer le multi-associations (PR 2 et suivantes) sera prise avant les vacances de printemps, sinon seule la PR 1 sera faite.
- La procédure de migration (7.3 et 7.4) sera réduite à ce que contiennent les PR 1 à 3 au moment de coder.
