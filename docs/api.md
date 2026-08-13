# API REST — site web et application mobile

L'API expose les trois pôles à des clients externes : le site public, l'espace client, et
l'application mobile des agents. Elle est documentée en OpenAPI et explorable dans le navigateur.

| Élément | Emplacement |
|---|---|
| Documentation interactive | `/api/doc` (Swagger UI) |
| Spécification OpenAPI | `/api/doc.json` |
| Contrôleurs | [`src/Controller/Api/`](../src/Controller/Api/) |
| Mise en forme des réponses | [`src/Api/Vue.php`](../src/Api/Vue.php) |
| Contrôle de périmètre | [`src/Api/AccesApi.php`](../src/Api/AccesApi.php) |
| Traduction des erreurs | [`src/EventSubscriber/ExceptionApiSubscriber.php`](../src/EventSubscriber/ExceptionApiSubscriber.php) |
| Pare-feu | [`config/packages/security.yaml`](../config/packages/security.yaml) |

### Où répond l'API

| Environnement | Racine |
|---|---|
| Production | `http://metho-services.31.207.39.182.nip.io` |
| Poste XAMPP | `http://localhost/metho-services/public` |

Les chemins ci-dessous s'ajoutent à cette racine : en production, la connexion est donc
`POST http://metho-services.31.207.39.182.nip.io/api/auth/connexion`.

Les applications mobiles reçoivent cette racine **à la compilation**
(`--dart-define=API_BASE_URL`), pas à l'exécution : elle est gravée dans le binaire. Changer
l'adresse du serveur oblige à recompiler et à rediffuser les applications — voir
[deploiement.md](deploiement.md).

> **Le service est aujourd'hui servi en clair.** Les jetons circulent donc sans chiffrement.
> Le passage en HTTPS, et les trois étapes qu'il impose côté mobile, sont décrits dans
> [deploiement.md § HTTPS](deploiement.md#7-https).

---

## 1. Le choix : contrôleurs dédiés, pas API Platform

API Platform expose des entités ; cette application n'en a pas à exposer. Ses règles vivent dans
des services qui font autorité — `Tarificateur`, `VerificateurDisponibilite`, `MarcheFinanceService`,
les machines à états et leurs guards — et un dossier ne se crée jamais par une simple écriture de
propriétés.

Passer par API Platform aurait demandé un *state processor* par ressource pour rappeler ces
services, c'est-à-dire réécrire les contrôleurs à l'intérieur d'un cadre qui en fournit déjà. Le
gain (pagination, filtres, HAL) ne compensait pas le coût, et la forme des réponses serait devenue
dépendante de la forme des entités — exactement ce qu'on veut éviter (§ 3).

Les contrôleurs dédiés appellent les mêmes services que le back office. **Il n'y a donc qu'un jeu
de règles**, et aucune chance qu'elles divergent entre l'écran et l'API.

La création d'un dossier passe en particulier par [`DepotDemandes`](../src/Service/DepotDemandes.php),
que partagent l'API et les formulaires du site public (voir [site-public.md](site-public.md)). Ce
service valide l'entité **avant** d'écrire : un refus lève `DemandeInvalideException`, que les
contrôleurs traduisent en `422` détaillé champ par champ. Une demande déposée depuis le site et une
demande déposée depuis l'application mobile sont donc indiscernables une fois en base.

---

## 2. Authentification

JWT (`lexik/jwt-authentication-bundle`), jetons de renouvellement (`gesdinet/jwt-refresh-token-bundle`).

```
POST /api/auth/inscription   { "email", "motDePasse", "nom", "prenom", "telephone", "lieuHabitation" }
  → 201 { "token", "refresh_token", "utilisateur", "client" }

POST /api/auth/connexion     { "email": "...", "motDePasse": "..." }
  → { "token": "...", "refresh_token": "..." }

POST /api/auth/google        { "jeton": "<idToken>" [, "telephone", "lieuHabitation", "nomClient"] }
  → 200/201 { "token", "refresh_token", "utilisateur", "client" }
  → 422     { "completerLeProfil": true, "identite": {…} }   (compte inconnu)

GET  /api/moi                Authorization: Bearer <token>
  → profil, fiche client, fiche agent, habilitations, scopes

POST /api/token/refresh      { "refresh_token": "..." }
  → { "token": "...", "refresh_token": "..." }   (le précédent est invalidé)
```

Cinq pare-feu, et non un seul : l'inscription, la connexion par Google, l'obtention d'un jeton et
son renouvellement ne peuvent pas exiger le jeton qu'ils délivrent. Tous sont `stateless` — aucune
session n'est ouverte.

Un compte désactivé n'obtient pas de jeton et n'en réutilise pas : `UserChecker` est branché sur les
pare-feu de l'API comme sur celui du back office.

### Inscription

`POST /api/auth/inscription` crée **deux objets indissociables** : un compte (`User`, ROLE_CLIENT)
qui permet de se connecter, et une fiche client (`Client`) qui porte les dossiers. L'un sans l'autre
ne sert à rien, et l'écriture est donc faite dans une seule transaction — un incident laisserait
sinon un compte capable de se connecter mais sans espace.

**L'inscription n'accorde que `ROLE_CLIENT`.** Un rôle transmis dans la requête n'est pas lu : il
n'existe aucun chemin par lequel un inscrit puisse se déclarer collaborateur. Les comptes du
personnel se créent depuis le back office, et de là seulement.

Le mot de passe fait au moins **10 caractères**. L'unicité de l'adresse est vérifiée par
l'application *et* garantie par un index unique en base : entre les deux, deux inscriptions
simultanées pourraient passer le contrôle applicatif — c'est l'index qui a le dernier mot.

### Connexion par compte Google

`POST /api/auth/google` reçoit le jeton d'identité obtenu par le SDK Google **sur l'appareil**, et
délivre les mêmes jetons que la connexion ordinaire : au-delà de cet appel, l'application n'a pas à
savoir par quelle porte elle est entrée.

L'endpoint est **sans état**, et c'est ce qui lui permet de couvrir l'inscription en un seul chemin.
Si le compte n'existe pas, il rend un 422 portant `completerLeProfil` — Google n'atteste ni du
téléphone ni du lieu de livraison, que la fiche exige. L'application les demande et rappelle le
**même** endpoint avec le **même** jeton, augmenté des réponses.

L'identité est relue du jeton signé à chaque appel : un corps de requête portant `email`, `prenom`
ou `nom` se les voit ignorer. Ce qui authentifie ici, c'est la signature de Google — vérifiée par
[`VerificateurJetonGoogle`](../src/Security/Google/VerificateurJetonGoogle.php), qui contrôle
notamment que le jeton **nous** est destiné. Voir [connexion-google.md](connexion-google.md).

### Durées de vie

| Jeton | Durée | Stocké | Révocable |
|---|---|---|---|
| Accès (JWT) | **15 min** (`JWT_TTL`) | non | non — il expire, c'est tout |
| Renouvellement | **30 jours** (`JWT_REFRESH_TTL`) | oui | **oui** |

Le déséquilibre est voulu. Le jeton d'accès ne se révoque pas : le seul moyen de limiter les dégâts
d'une fuite est qu'il expire vite. Le confort n'en souffre pas, le renouvellement étant transparent
pour l'application. Le jeton de renouvellement, lui, est stocké **précisément pour être
révocable** — supprimer sa ligne coupe l'accès d'un appareil perdu.

Deux réglages compensent sa longue durée :

- **`single_use: true`** — chaque renouvellement invalide le jeton présenté. Un jeton intercepté ne
  sert qu'une fois, et son usage par l'attaquant déconnecte l'utilisateur légitime : l'incident
  devient visible au lieu de passer inaperçu.
- **`ttl_update: false`** — la durée ne se reconduit pas. Trente jours après la connexion, il faut
  ressaisir son mot de passe. Une session qui se prolonge indéfiniment n'expire jamais vraiment.

Une tolérance d'horloge de 10 secondes (`clock_skew`) évite qu'un jeton soit refusé comme « pas
encore valide » derrière un répartiteur dont l'heure dérive.

Purge des jetons périmés — à planifier sur le serveur :

```bash
php bin/console gesdinet:jwt:clear
```

### Contenu du jeton

Deux champs sont ajoutés à la charge utile : `scopes` et `nomComplet`. Deux règles les gouvernent :

- **rien de sensible.** Un JWT est signé, **pas chiffré** : son contenu se lit à l'œil nu avec un
  décodeur base64. Y placer un numéro de téléphone reviendrait à le publier.
- **rien qui demande la base.** Une première version y ajoutait les identifiants des fiches client
  et agent : elle coûtait deux requêtes par jeton — donc à chaque connexion *et* à chaque
  renouvellement, toutes les quinze minutes par utilisateur actif — pour une information que
  `/api/moi` rend déjà. Le jeton est resté ce qu'il doit être : une projection du compte, pas une
  requête déguisée.

### Les clés

`config/jwt/private.pem` et `public.pem`, générées par
`php bin/console lexik:jwt:generate-keypair`. Elles sont **hors du dépôt** (`.gitignore`), et
`JWT_PASSPHRASE` vit dans l'environnement. Sur un poste Windows/XAMPP, la génération demande de
désigner la configuration OpenSSL :

```bash
OPENSSL_CONF=C:/xampp/php/extras/ssl/openssl.cnf php bin/console lexik:jwt:generate-keypair
```

---

## 3. Les réponses ne sont pas des entités

Aucune entité n'est sérialisée directement. [`Vue`](../src/Api/Vue.php) construit chaque réponse
champ par champ. Trois raisons, et la troisième est la plus importante :

- les entités portent des informations internes — chemins de stockage, références d'opérateur,
  identifiants de formule — qui n'ont rien à faire dans une réponse ;
- leur structure change au gré du back office, alors qu'un contrat d'API doit tenir : une
  application mobile déjà installée ne se met pas à jour d'un claquement de doigts ;
- **un oubli de groupe de sérialisation est silencieux.** Ici, ce qui n'est pas écrit n'est pas
  exposé — il n'y a rien à oublier.

Quelques champs volontairement absents : la `referenceInterne` d'un paiement (la connaître
aiderait à forger une notification), la photo et l'état d'exploitation d'un véhicule côté client,
la disponibilité d'un agent — un client n'a pas à savoir que son chauffeur est en congé.

---

## 4. Sécurité : trois contrôles cumulatifs

| Question | Mécanisme |
|---|---|
| « Ce jeton est-il fait pour **cette application** ? » | scopes — [`ScopeApi`](../src/Security/ScopeApi.php) + [`#[ExigeScope]`](../src/Attribute/ExigeScope.php) |
| « A-t-il le droit de faire cela ? » | habilitations `App\Security\Permission`, posées sur l'endpoint |
| « A-t-il le droit de voir **ce dossier-là** ? » | [`AccesApi`](../src/Api/AccesApi.php) |

### Les scopes : `client` et `agent`

Les rôles disent **ce qu'un compte peut faire** ; le scope dit **pour quelle application le jeton a
été délivré**. Ce n'est pas la même question, et les confondre a un coût concret : un jeton pris
dans l'application mobile des agents ouvrirait l'espace client, et réciproquement.

La séparation limite les dégâts d'un jeton dérobé. Un jeton d'agent perdu sur un téléphone de
terrain ne donne accès qu'aux missions : ni historique commercial, ni factures, ni soldes des
clients — **et cela reste vrai même si le compte cumule les deux rôles**.

| Espace | Scope exigé | Qui l'obtient |
|---|---|---|
| `/api/moi/*` | `client` | `ROLE_CLIENT` |
| `/api/agent/*` | `agent` | tout collaborateur (collecteur, chauffeur, comptable, superviseur, admin) |

Le scope est inscrit dans le jeton **signé** : l'appelant ne peut pas le modifier. Il est déclaré
sur le contrôleur — donc sur toutes ses actions, présentes et à venir — et vérifié avant exécution.

**Les scopes accordés sont l'intersection du jeton et du compte.** Un jeton vit plus longtemps que
la situation qu'il décrit : retirer un rôle ferme l'accès **immédiatement**, sans attendre
l'expiration des jetons déjà délivrés. Un jeton émis avant l'introduction des scopes n'en porte
aucun et n'ouvre donc rien des espaces cloisonnés ; un renouvellement le régularise.

Le catalogue public et les endpoints métier (`/api/marche`, `/api/prestations`, `/api/location`) ne
sont pas cloisonnés : ils servent les deux applications, et leur périmètre est déjà borné par les
deux autres contrôles.

La matrice s'évalue **sans objet** : elle ne peut pas dire qu'un client a le droit de consulter *ses*
commandes et pas celles du voisin. `AccesApi` porte cette seconde question, et **aucun endpoint ne
rend un dossier sans passer par elle**. C'est ce qui rend inopérant le fait d'incrémenter un
identifiant dans l'URL.

Un dossier d'autrui répond « Dossier introuvable » — le même message que pour un dossier
inexistant. Distinguer les deux permettrait de sonder l'existence des dossiers des autres.

Côté agent, même principe : `exigerLAffectation()` refuse toute mission qui n'est pas la sienne.

### Ce qui est ouvert aux anonymes

`/api/auth/connexion`, `/api/auth/inscription`, `/api/auth/google`, `/api/token/refresh`,
`/api/doc*` et `/api/catalogue/*`. Les quatre premiers délivrent les jetons : ils ne peuvent pas en
exiger un. Le catalogue est commercial — tarifs et flotte sont faits pour être vus — et n'expose ni
dossier, ni personne.

---

## 5. Conventions

- **Montants** : entiers en FCFA (XOF), sans décimales.
- **Dates** : ISO 8601.
- **Erreurs** : toujours la même forme.
  ```json
  { "erreur": "message lisible", "details": [ { "champ": "dateFin", "message": "..." } ] }
  ```
  Les violations sont rendues champ par champ : une application mobile peut alors surligner le bon
  champ de son formulaire.

| Code | Sens |
|---|---|
| `400` | requête mal formée (référence inconnue, période illisible) |
| `401` | jeton absent, expiré ou invalide — **présente ou renouvelle un jeton** |
| `403` | authentifié, mais hors périmètre ou sans habilitation — inutile d'insister |
| `409` | conflit métier : créneau déjà pris, transition impossible depuis ce statut |
| `422` | données refusées par la validation |
| `502` / `503` | opérateur de paiement injoignable / passerelle non configurée |

La distinction `401` / `403` est tenue explicitement : Symfony lève la même exception dans les deux
cas, c'est la présence d'un compte authentifié qui tranche.

---

## 6. Les endpoints

### Catalogue public
`GET /api/catalogue/formules` · `/prestations` · `/vehicules`

`/vehicules` sans dates rend le parc ; **avec `du` et `au`, il ne rend que les véhicules libres sur
toute la période** — la question « qu'est-ce qui est disponible ? » n'a pas de réponse hors d'un
créneau.

### Pôle Marché
`GET|POST /api/marche/commandes` · `GET /{id}` · `GET /{id}/statut` · `POST /{id}/transitions/{transition}`

Le tarif est figé à la création à partir de la formule choisie : un montant transmis dans la requête
n'est même pas lu.

### Pôle Prestations
`GET|POST /api/prestations` · `GET /{id}` · `GET /{id}/statut` · `POST /{id}/transitions/{transition}`

Une demande naît au statut `DEVIS` : une proposition chiffrée, pas une commande.

### Pôle Location
`GET /api/location/disponibilites?du=&au=` · `GET|POST /api/location/reservations` · `GET /{id}` ·
`POST /{id}/transitions/{transition}`

La disponibilité est vérifiée **avant toute écriture**, par le même service que le back office. Un
créneau pris répond `409` avec le motif exact — véhicule, période, client — pour que l'application
puisse proposer autre chose.

### Paiements
`POST /api/paiements/initier` · `GET /api/paiements/{id}[?rafraichir=1]` ·
`GET /api/paiements/dossier/{pole}/{id}`

L'API n'écrit aucun statut de paiement. **Seul un webhook signé — ou une interrogation de
l'opérateur — confirme un règlement** ; un appel disant « c'est payé » ne serait qu'une déclaration.
`?rafraichir=1` interroge l'opérateur, ce qui rattrape une notification perdue. Voir
[`docs/paiements.md`](paiements.md).

### Espace client
`GET /api/moi/dossiers` · `/soldes` · `/reglements` · `/documents` · `/documents/{id}/pdf`

Tout est borné au client résolu **depuis le jeton**, jamais depuis un paramètre : il n'y a rien à
modifier pour voir le dossier d'un autre.

### Espace agent
`GET /api/agent/missions` · `GET /commandes/{id}` · `POST /commandes/{id}/depenses` ·
`POST /depenses/{id}/justificatif` · `POST /commandes/{id}/transitions/{transition}` ·
`POST /courses/{id}/transitions/{transition}`

Le justificatif passe par `StockageJustificatifs` : nom aléatoire, extension déduite du type
**détecté**, écriture hors de `public/`. Une image envoyée depuis un téléphone ne bénéficie
d'aucune confiance particulière.

---

## 7. Ce qui n'est pas encore fait

- **Pas de pagination.** Les listes rendent tout. À la volumétrie d'une agence c'est tenable, mais
  `/api/moi/dossiers` grossira : une pagination par curseur est le premier chantier.
- **Pas de limitation de débit.** `/api/auth/connexion` mérite un garde-fou contre le bourrage
  d'identifiants (`symfony/rate-limiter`).
- **Pas de versionnage d'URL.** Le contrat est figé par `Vue` ; le jour où il devra rompre, un
  préfixe `/api/v2` s'imposera.
- **Pas de réinitialisation de mot de passe** : un client qui a oublié le sien doit passer par
  l'agence. C'est le premier manque à combler côté comptes, et il demande l'envoi d'e-mails —
  absent du projet à ce jour.
- **Pas de vérification de l'adresse e-mail** à l'inscription : le compte est actif d'emblée. Même
  dépendance, même chantier.
- **Pas de révocation en masse** : `gesdinet:jwt:revoke` coupe un jeton de renouvellement à la fois.
  Désactiver le compte reste le moyen sûr de tout fermer d'un coup — `UserChecker` refuse alors
  l'accès dès la requête suivante, y compris avec un jeton encore valide.
- Le **CORS** n'est pas configuré : à ajouter (`nelmio/cors-bundle`) quand le domaine du site web
  sera connu.
