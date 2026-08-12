# Connexion par compte Google

Un visiteur peut créer son compte client et se connecter avec son compte Google, sans choisir ni
retenir de mot de passe. La fonctionnalité est **facultative** : sans identifiants Google
renseignés, le bouton ne s'affiche pas et le reste de l'application fonctionne à l'identique.

| Élément | Emplacement |
|---|---|
| Parcours HTTP | [`src/Controller/Site/ConnexionGoogleController.php`](../src/Controller/Site/ConnexionGoogleController.php) |
| Dialogue OAuth (aller, échange) | [`src/Security/Google/ClientOAuthGoogle.php`](../src/Security/Google/ClientOAuthGoogle.php) |
| Vérification du jeton | [`src/Security/Google/VerificateurJetonGoogle.php`](../src/Security/Google/VerificateurJetonGoogle.php) |
| Clés publiques de Google | [`src/Security/Google/ClesPubliquesGoogle.php`](../src/Security/Google/ClesPubliquesGoogle.php) |
| Résolution en compte applicatif | [`src/Service/ConnexionGoogle.php`](../src/Service/ConnexionGoogle.php) |
| Création du compte | [`src/Service/InscriptionClient.php`](../src/Service/InscriptionClient.php) |
| Identifiants | [`config/services.yaml`](../config/services.yaml) et `.env` |

---

## 1. Mise en service

### Côté Google

1. Console Google Cloud → **API et services** → **Écran de consentement OAuth**. Type **Externe**,
   nom de l'application, adresse d'assistance, logo. Les autorisations demandées sont
   `openid`, `email` et `profile` : elles ne réclament pas de validation par Google.
2. **Identifiants** → **Créer des identifiants** → **ID client OAuth** → type **Application Web**.
3. **URI de redirection autorisés** : ajouter l'URL de retour, en entier.

| Environnement | URI à déclarer |
|---|---|
| Développement | `http://localhost:8000/connexion/google/retour` |
| Production | `https://votre-domaine.ci/connexion/google/retour` |

> Google compare cette URI **au caractère près** : le protocole, le port, la présence ou l'absence
> de `www` et la barre oblique finale comptent. Une divergence produit `redirect_uri_mismatch`, et
> le message ne dit pas laquelle. Déclarez chaque environnement séparément.

### Côté application

```dotenv
# .env.local — jamais dans .env, qui est versionné
GOOGLE_OAUTH_CLIENT_ID=123456789-xxxxxxxx.apps.googleusercontent.com
GOOGLE_OAUTH_CLIENT_SECRET=GOCSPX-xxxxxxxxxxxxxxxx
```

Puis `php bin/console cache:clear`. Le bouton « Continuer avec Google » apparaît sur la page de
connexion et sur celle d'inscription.

La migration correspondante doit avoir été jouée :

```bash
php bin/console doctrine:migrations:migrate
```

### Ce qui se passe sans identifiants

Les deux variables vides — l'état par défaut du dépôt — désactivent la fonctionnalité :
`ConfigurationGoogle::estConfiguree()` rend faux, les gabarits n'affichent pas le bouton, et les
trois routes rendent un **404**. C'est délibéré : une porte visible qui échouerait vaudrait moins
que pas de porte, et l'application doit tourner en développement sans ouvrir de projet Google.

---

## 2. Le parcours

```
  /connexion/google              →  accounts.google.com  →  /connexion/google/retour
       dépose state + PKCE            choix du compte          exige le même state,
       en session                                              échange le code,
                                                               vérifie le jeton
                                                                     │
                                        ┌────────────────────────────┴───────────────┐
                                        │                                            │
                                 compte reconnu                              compte inconnu
                                 → session ouverte                    → /inscription/google
                                                                        téléphone + lieu,
                                                                        puis création
```

Les deux premières étapes **n'écrivent rien en base**. Un visiteur qui abandonne à mi-chemin ne
laisse qu'une entrée de session, qui expirera.

### Pourquoi le flux par redirection, et non le bouton JavaScript

Google propose deux mécanismes. Le bouton « Sign in with Google » renvoie le jeton d'identité dans
le navigateur, par une requête POST venue de son domaine ; le flux d'autorisation renvoie un code
par une simple redirection, que le serveur échange ensuite de serveur à serveur.

Le second est retenu pour trois raisons :

- **Le cookie de session est en `SameSite=lax`** ([`framework.yaml`](../config/packages/framework.yaml)).
  Une redirection en `GET` l'emporte avec elle ; une soumission `POST` venue d'un autre domaine,
  non. Le premier mécanisme obligerait donc à assouplir le cookie de session — payer en protection
  CSRF de tout le site le confort d'un bouton.
- **Aucun script tiers.** Le site ne charge rien depuis Google et fonctionne quand ce script est
  bloqué. Le logo du bouton est un SVG inline.
- **Le jeton arrive par une connexion TLS directe**, et non par le navigateur du visiteur.

### Les deux secrets à usage unique

| Secret | Rôle | Sans lui |
|---|---|---|
| `state` | Déposé en session à l'aller, exigé identique au retour | N'importe qui pourrait envoyer un visiteur sur l'URL de retour avec *son* code et le connecter à son insu sous un autre compte |
| `code_verifier` (PKCE) | Seul son condensé part chez Google ; le secret n'accompagne que l'échange | Un code intercepté — journal de serveur, en-tête `Referer` — suffirait à obtenir le jeton |

PKCE n'est pas exigé d'un client confidentiel comme celui-ci, qui garde un secret. Il coûte dix
lignes et ferme un cas de fuite ; il est donc appliqué.

Les deux secrets sont **retirés de la session dès le premier retour**, avant tout traitement, y
compris en cas d'échec : un `state` qui y resterait autoriserait un second passage.

---

## 3. La vérification du jeton

Un jeton d'identité est un JWT que **n'importe qui peut fabriquer**. Ce qui distingue celui de
Google, c'est sa signature et rien d'autre. Cinq contrôles sont appliqués, et aucun n'est
facultatif.

| Contrôle | Ce qu'il ferme |
|---|---|
| **Signature** RS256, clé publique publiée par Google sous le `kid` annoncé | Le jeton forgé de toutes pièces |
| **Algorithme imposé** par le signataire, jamais lu dans le jeton | `alg: none`, et la signature HMAC calculée avec la clé publique — qui est publique |
| **Émetteur** (`iss`) : `accounts.google.com`, sous ses deux formes | Un émetteur qui imite l'adresse de Google |
| **Destinataire** (`aud`) : *notre* identifiant client | **La confusion de destinataire** — un jeton valide, signé par Google, mais obtenu par une autre application |
| **Fenêtre de validité** (`iat`, `exp`), une minute de marge d'horloge | Le rejeu d'un jeton périmé |
| **Adresse vérifiée** (`email_verified`) | Déclarer chez Google l'adresse d'autrui pour reprendre son compte ici |

Chacun est éprouvé par un jeton forgé pour le mettre en défaut, dans
[`VerificateurJetonGoogleTest`](../tests/Security/Google/VerificateurJetonGoogleTest.php).

### Les clés publiques

Elles sont lues dans le document JWKS que désigne le document de découverte OpenID de Google, et
mises en cache pour la durée qu'il annonce lui-même (`Cache-Control: max-age`), bornée entre
5 minutes et 24 heures. Un `kid` inconnu déclenche **un** rechargement — Google renouvelle ses clés,
et un jeu en cache peut avoir vieilli — mais un seul, sans quoi un `kid` inventé ferait appeler
Google à chaque tentative.

La conversion JWK → PEM est écrite à la main, comme l'est déjà l'assertion JWT de
[`JetonGoogle`](../src/Notification/JetonGoogle.php) : les bibliothèques Google apportent une
vingtaine de dépendances transitives pour un mécanisme qui tient en une page. Elle est vérifiée par
aller-retour contre OpenSSL dans
[`ClesPubliquesGoogleTest`](../tests/Security/Google/ClesPubliquesGoogleTest.php).

---

## 4. Ce qu'on fait d'une identité vérifiée

[`ConnexionGoogle`](../src/Service/ConnexionGoogle.php) départage trois situations.

| Situation | Ce qui se passe |
|---|---|
| Le `sub` Google est déjà relié à un compte | Connexion, en un clic |
| L'adresse est connue, le compte Google non | **Rattachement** : c'est la même personne, ce sont les mêmes dossiers |
| Rien de connu | Aucun compte n'est créé ici : on demande d'abord téléphone et lieu |

### Pourquoi le rattachement est licite

Il ne l'est **que** parce que Google a confirmé l'adresse. Sans le contrôle `email_verified`, il
suffirait de déclarer chez Google l'adresse de quelqu'un d'autre pour reprendre son compte ici :
c'est la faille classique de ce mécanisme, et c'est ce contrôle-là qui la ferme.

Deux refus l'encadrent :

- **L'adresse est déjà reliée à un autre compte Google** — cas rare (une adresse professionnelle
  libérée puis réattribuée), mais écraser le lien donnerait le compte et tous ses dossiers au
  nouveau titulaire de l'adresse. On refuse ; un humain tranche.
- **Le compte est désactivé** — le contrôle a lieu *avant* l'écriture. Rattacher puis refuser
  laisserait un compte fermé relié à un compte Google, prêt à s'ouvrir le jour où il serait
  réactivé, sans que personne n'ait décidé de ce lien.

> À noter : le rattachement vaut aussi pour un compte du **personnel** dont l'adresse est gérée par
> Google. C'est la même garantie que celle d'une réinitialisation par e-mail — qui contrôle la
> boîte contrôle le compte. L'inscription, elle, n'accorde jamais que `ROLE_CLIENT`.

### Pourquoi une étape de plus à l'inscription

Google atteste d'une adresse et d'un état civil. Il n'atteste ni du numéro de téléphone, ni du lieu
de livraison — que la fiche client exige tous les deux, parce que c'est par eux que passe une
livraison.

Trois issues étaient possibles : inventer ces valeurs, créer un compte sans fiche, ou les demander.
Les deux premières se paient plus tard — une fiche inutilisable, ou un compte qui se connecte sur un
espace où il ne peut rien commander. La troisième coûte deux champs, une fois.

L'identité déposée en session pour cette étape est **celle que Google a signée** : le formulaire ne
transmet que le téléphone, le lieu et une raison sociale éventuelle. C'est ce qui interdit de
s'inscrire sous l'adresse d'autrui en retouchant un champ caché. Elle est en outre périssable —
15 minutes — pour qu'une session oubliée sur un poste partagé n'ouvre pas un compte le lendemain.

---

## 5. Le compte créé

| | Compte créé par mot de passe | Compte créé par Google |
|---|---|---|
| `password` | Empreinte du mot de passe | **`null`** |
| `google_id` | `null` | Le `sub` du jeton |
| Rôles | `ROLE_CLIENT` | `ROLE_CLIENT` |
| Fiche client | Créée dans la même transaction | Créée dans la même transaction |

Le mot de passe est `null`, et non une valeur aléatoire : lui en inventer une laisserait croire
qu'il existe une seconde façon d'entrer. Symfony refuse d'authentifier un compte dont le mot de
passe est nul — le compte ne se connecte donc que par Google, ce qui est exactement l'intention. Un
administrateur peut lui en définir un depuis le back office.

C'est le `sub` qui est conservé, et non l'adresse : une adresse Google peut être renommée ou changer
de titulaire, le `sub` est stable pour la vie du compte. L'adresse ne sert qu'au **premier**
rapprochement.

---

## 6. Limitation de débit

| Limiteur | Politique | Quota | Portée |
|---|---|---|---|
| `connexion_google` | fenêtre glissante | 20 par heure | départ et retour du parcours |

Le parcours n'écrit rien avant la dernière étape, mais chaque passage déclenche des appels sortants
vers Google. Le quota borne ce que coûte quelqu'un qui rejouerait l'URL de retour en boucle. Vingt :
de quoi se tromper de compte plusieurs fois de suite, bien au-delà de ce que fait un visiteur.

La dernière étape, elle, crée un compte : elle relève du formulaire d'inscription et de ses
protections (voir [site-public.md](site-public.md), § 2).

---

## 7. L'application mobile

L'application obtient le jeton d'identité **sur l'appareil**, par le SDK Google, puis le présente à
l'API. Le vérificateur est le même que celui du site : une chaîne entre, une identité sort.

| Élément | Emplacement |
|---|---|
| Endpoint | [`src/Controller/Api/GoogleApiController.php`](../src/Controller/Api/GoogleApiController.php) |
| SDK côté appareil | [`mobile/lib/noyau/auth/connexion_google.dart`](../mobile/lib/noyau/auth/connexion_google.dart) |
| Appel API | [`mobile/lib/noyau/auth/depot_authentification.dart`](../mobile/lib/noyau/auth/depot_authentification.dart) |
| Écran de complétion | [`mobile/lib/client/ecrans/completer_profil_google.dart`](../mobile/lib/client/ecrans/completer_profil_google.dart) |

### `POST /api/auth/google` — un appel, deux issues

Le site mène le parcours en trois temps parce qu'un navigateur va et revient de chez Google, et
qu'il faut retenir quelque chose entre les deux. L'application, elle, tient déjà le jeton :
l'endpoint est donc **sans état**.

```
     { "jeton": "<idToken>" }
              │
    ┌─────────┴──────────┐
    │                    │
 compte connu       compte inconnu
 200 + jetons       422 { completerLeProfil: true, identite: {…} }
                          │
                    l'application demande téléphone + lieu,
                    puis rappelle le MÊME endpoint avec le
                    MÊME jeton, augmenté des réponses
                          │
                    201 + jetons
```

Le jeton Google vaut une heure : très large pour remplir deux champs. Rien n'est mémorisé entre les
deux appels, ni côté serveur ni côté application — l'identité est **relue du jeton signé** à chaque
fois. Un corps de requête qui porterait `email`, `prenom` ou `nom` se les verrait ignorer, ce que
vérifient un test PHP et un test Dart.

| Statut | Situation |
|---|---|
| 200 | Compte reconnu — ou rattaché par son adresse |
| 201 | Compte créé |
| 401 | Jeton refusé, adresse non vérifiée, ou compte désactivé |
| 409 | Adresse déjà reliée à un autre compte Google |
| 422 | Profil à compléter (`completerLeProfil`), ou données refusées |
| 429 | Quota dépassé |
| 503 | Connexion par Google non configurée sur ce serveur |

### Mise en service côté application

Dans la console Google, en plus du client web déjà créé :

1. **Un client OAuth « Android »** portant le nom du paquet et l'**empreinte SHA-1** de la clé de
   signature. Il n'est pas nommé dans le code : il sert à Google pour reconnaître l'application.
   ```bash
   # empreinte de la clé de débogage
   keytool -list -v -keystore ~/.android/debug.keystore -alias androiddebugkey -storepass android
   ```
   Oublier l'empreinte de la clé de **release** est l'erreur classique : tout fonctionne en
   débogage, et le bouton reste sans effet une fois l'application publiée.
2. **Un client OAuth « iOS »**, le cas échéant.

Puis, à la compilation :

```bash
flutter run --dart-define=GOOGLE_SERVER_CLIENT_ID=123456789-xxxx.apps.googleusercontent.com
```

C'est l'identifiant **web** qu'on passe ici — le même que `GOOGLE_OAUTH_CLIENT_ID` côté serveur, et
non celui d'Android. Le SDK émet alors un jeton destiné à lui, que le serveur accepte sans
configuration supplémentaire. Vide — le défaut — désactive le bouton, comme sur le site.

**iOS fait exception** : son SDK émet pour l'identifiant client iOS. Il faut alors le déclarer côté
serveur :

```dotenv
GOOGLE_OAUTH_AUDIENCES=ios-xxxx.apps.googleusercontent.com
```

La liste reste fermée — elle énumère nos identifiants, elle ne relâche pas le contrôle de
destinataire.

### Ce que l'application ne propose pas

**L'espace collecteur.** Le bouton n'y figure pas, pour la même raison que l'inscription : un agent
est créé par l'administration, jamais par lui-même. Le rattachement d'un compte collaborateur à un
compte Google reste possible — il se fait depuis le site.

**La version web de l'application Flutter.** Le SDK de Google y refuse qu'une application déclenche
l'authentification elle-même : il impose son propre bouton, rendu par lui, derrière un import
réservé au web. La compilation web garde donc la connexion par mot de passe, et
`ConnexionGoogleAppareil.estDisponible` rend faux — le bouton disparaît de lui-même plutôt que
d'échouer au clic. Les visiteurs du web ont de toute façon le site Symfony, qui propose Google.

---

## 8. Ce que la couverture de tests garantit

| Test | Ce qu'il verrouille |
|---|---|
| [`VerificateurJetonGoogleTest`](../tests/Security/Google/VerificateurJetonGoogleTest.php) | Les six contrôles, chacun mis en défaut par un jeton forgé : signature étrangère, algorithme substitué, clé inconnue, émetteur imité, **destinataire étranger**, jeton expiré, adresse non vérifiée |
| [`ClesPubliquesGoogleTest`](../tests/Security/Google/ClesPubliquesGoogleTest.php) | La conversion JWK → PEM rend exactement la clé d'origine, y compris sur un module dont le bit de poids fort est allumé |
| [`ClientOAuthGoogleTest`](../tests/Security/Google/ClientOAuthGoogleTest.php) | Les paramètres de l'URL d'autorisation, le défi PKCE (vecteur de la RFC 7636), le secret qui ne part jamais en clair, le refus d'une réponse sans jeton |
| [`ConnexionGoogleTest`](../tests/Fonctionnel/Site/ConnexionGoogleTest.php) | Le `state` exigé et consommé, le rattachement enregistré, le refus d'une adresse déjà reliée ailleurs, le compte désactivé ni rattaché ni connecté, l'identité que le formulaire ne peut pas redéfinir |
| [`GoogleApiTest`](../tests/Fonctionnel/Api/GoogleApiTest.php) | Les deux issues de l'endpoint, le jeton délivré qui ouvre réellement l'API, le corps de requête qui ne redéfinit pas l'identité, les statuts 401/409/422 |
| [`connexion_google_test.dart`](../mobile/test/connexion_google_test.dart) | L'application distingue « profil à compléter » d'un vrai refus, n'envoie pas de champs vides, et ne renvoie jamais l'identité au serveur |

Aucun de ces tests n'appelle Google : la paire de clés est celle du dépôt
(`tests/Security/Google/cle-de-test.*.pem`), et les jetons sont forgés à la demande. Les tests
fonctionnels traversent le vérificateur pour de bon — seule la **source** des clés publiques est
substituée, par le bloc `when@test` de `config/services.yaml`.

---

## 9. Dépannage

| Symptôme | Cause probable |
|---|---|
| Le bouton ne s'affiche pas | `GOOGLE_OAUTH_CLIENT_ID` ou `GOOGLE_OAUTH_CLIENT_SECRET` vide ; cache non vidé |
| `404` sur `/connexion/google` | Même cause : la fonctionnalité se déclare non configurée |
| `redirect_uri_mismatch` chez Google | L'URI déclarée dans la console diffère de celle produite par l'application — protocole, port, `www`, barre finale |
| « Votre session a expiré. Recommencez la connexion. » | Le `state` ne correspond pas : retour rejoué, ou session perdue entre l'aller et le retour |
| « Votre adresse Google n'est pas vérifiée. » | Le compte Google n'a pas validé son adresse ; rien à corriger côté application |
| « Cette adresse est déjà reliée à un autre compte Google. » | Deux comptes Google revendiquent la même adresse. Intervention manuelle : effacer `google_id` sur le compte concerné |
| Toutes les connexions échouent d'un coup | Les clés de Google ne sont pas joignables. Vérifier la sortie HTTPS du serveur vers `www.googleapis.com` |
| Mobile : le bouton n'apparaît pas | `GOOGLE_SERVER_CLIENT_ID` absent de la compilation, ou build web (voir § 7) |
| Mobile : rien ne se passe au clic, en release seulement | L'empreinte SHA-1 de la clé de **release** n'est pas déclarée dans la console Google |
| Mobile : « Google n'a pas fourni de jeton d'identité » | `serverClientId` absent ou erroné — c'est l'identifiant **web** qu'il faut passer, pas celui d'Android |
| Mobile : 401 sur `/api/auth/google` en iOS seulement | L'identifiant client iOS manque dans `GOOGLE_OAUTH_AUDIENCES` |

---

## 10. S'affranchir de Google

Un compte créé par Google n'a pas de mot de passe. Tant qu'il n'en a pas, **perdre l'accès à son
compte Google revient à perdre celui-ci**.

`/espace-client/mot-de-passe` répond à cela : le client s'en donne un, sans avoir à confirmer un
mot de passe actuel qu'il n'a jamais eu. Le lien Google n'est pas rompu pour autant — les deux
façons d'entrer coexistent ensuite. Voir [site-public.md](site-public.md), § « Le compte lui-même ».

L'espace client met l'invitation en avant tant que le compte n'en a pas, et la range en réglage
ordinaire une fois que c'est fait.

---

## 11. Ce qui n'est pas fait

**La rupture du lien Google.** Aucun écran ne permet de détacher un compte Google d'un compte
applicatif. L'opération se fait en base, en effaçant `google_id`.
