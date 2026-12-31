# Clôture de l'événement

> **Règle à ne jamais oublier.** Avant d'activer un autre événement, aucune caisse de l'événement précédent ne doit garder de commande « en attente d'envoi » ni « À vérifier ». Dès qu'un autre événement est actif, ces commandes ne partent plus, et passé 6 h le lendemain de leur événement, elles manqueraient pour toujours au Carnet de bord.

À faire dans l'ordre, avant de ranger les tablettes.

## 1. Plus aucune commande en attente

Sur **chaque caisse**, l'en-tête ne doit plus afficher « en attente d'envoi » ni de commande « À vérifier ». Sinon, gardez la tablette allumée et connectée jusqu'à l'envoi, ou traitez les commandes « À vérifier » (voir [Coupure réseau](coupure-reseau.md)).

Une commande en attente ne part qu'avec le jumelage de la caisse qui l'a encaissée, et seulement :

- **avant 6 h le lendemain de l'événement** : à cette heure-là, le jeton de la tablette expire ;
- **tant que l'événement reste l'événement actif** : dès qu'un autre est activé, ses tablettes passent à l'écran d'attente, qui indique le nombre de commandes gardées. Réactiver le bon événement les fait repartir.

Passé ce délai, la commande passe « À vérifier » et ne peut plus être envoyée : un nouveau jumelage donne une autre lettre. Une caisse éteinte avec des commandes en attente doit donc être rallumée et reconnectée **le soir même**, jusqu'à ce que son en-tête n'affiche plus rien en attente.

## 2. Compter les caisses

1. À l'accueil de l'administration, étape 5, **« Ouvrir le Carnet de bord »** : bloc **Par caisse**, colonne **Espèces attendues**. Ce montant est *hors fond de caisse*, consignes comprises, monnaie rendue déduite.
2. Comptez les espèces de chaque caisse, retirez le fond de caisse noté à l'installation, et comparez.
3. La colonne **Écart** signale les commandes encaissées hors ligne avec un montant reçu inférieur au total (prix modifié pendant la coupure, ou erreur de saisie). Un écart inexpliqué se note dans le compte rendu.
4. Une commande « espèces + carte » compte sa part espèces dans la caisse et sa part carte dans la colonne **Carte**. Les paiements par carte se rapprochent avec le relevé de chaque terminal de paiement : colonne **Carte** de la caisse qui l'utilise (au Loto, le terminal des cartons avec la caisse Cartons, celui de la buvette avec les caisses de la buvette). Le Carnet de bord donne aussi le total carte.
5. Membres de l'APE : le Carnet de bord donne les participations (personnes et montant, comprises dans le chiffre d'affaires) et la valeur offerte (hors chiffre d'affaires, rien dans les caisses). Détruisez la feuille Participations une fois les comptes clos.
6. Consignes : le Carnet de bord donne les consignes encaissées, rendues, le solde, le nombre d'écocups encore dehors et de verres rapportés. Ce solde n'est pas du chiffre d'affaires.

## 3. Exporter le bilan

Dans **Carnet de bord**, « Exporter pour Excel » : téléchargez les cinq fichiers (commandes, détail des lignes, bilan par article, bilan par catégorie, ventes par quart d'heure). Les commandes annulées en sont exclues. Le bilan par article sert à ajuster les courses du prochain événement ; le bilan par catégorie sépare les activités dans les comptes (cartons, restauration…), hors consignes, et se somme au chiffre d'affaires.

## 4. Sauvegarder

Sur le serveur, dans le dossier du projet (`docs/hebergement.md`, sections 1 et 2), sauvegarde puis copie sur votre ordinateur, comme à l'étape 3.3 de `docs/hebergement.md` :

```
php8.4 bin/console app:backup
ls -l var/backups/ | tail -n 3
```

Résultat attendu : `[OK] Base sauvegardée dans …`, puis le fichier du jour dans la liste. Toujours `php8.4`, jamais `php` seul (ancienne version de PHP sur notre serveur).

Puis, sur le Mac, dans une autre fenêtre de Terminal :

```
scp '<utilisateur>@<adresse du serveur>:/var/www/clients/client5/web54/web/var/backups/comptoir-*.sql' ~/Documents/comptoir-sauvegardes/
```

Gardez cette copie avec les fichiers Excel, jamais dans le dossier du projet.

## 5. Tablettes

Les jetons des tablettes expirent tout seuls le lendemain de l'événement à 6 h : rien d'obligatoire à faire. Si une tablette personnelle rentre chez un parent avant, ou si l'une d'elles a disparu, **Révoquer** sur sa ligne, dans l'administration, **Postes**.

## 6. Avant le prochain événement

- À l'accueil, « Préparer un autre événement ». Activez-le le jour venu, une fois l'étape 1 faite sur toutes les caisses : les numéros repartent à 1 et les lettres de caisse à A. L'activation met en attente toutes les tablettes de l'événement précédent.
- Notez ce qui a manqué (articles en rupture, attente en cuisine, réseau…) pendant que c'est frais.
