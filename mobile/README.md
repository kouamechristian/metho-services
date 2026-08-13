# Metho Services — applications mobiles

**Deux** applications, Android et web, construites depuis ce même paquet. Elles
consomment l'API REST du projet Symfony voisin (voir
[`docs/api.md`](../docs/api.md)).

| Application | Pour qui | Point d'entrée | Variante Android |
|---|---|---|---|
| **Metho Services** | clients — commander, réserver, suivre, payer | `lib/main_client.dart` | `client` |
| **Metho Collecteur** | agents — missions affectées, dépenses, reçus | `lib/main_collecteur.dart` | `collecteur` |

| Brique | Choix | Où |
|---|---|---|
| Gestion d'état | **Riverpod** 2.6 | `lib/noyau/auth/controleur_session.dart` |
| Client HTTP | **Dio** 5.11 | `lib/noyau/api/client_api.dart` |
| Stockage des jetons | **flutter_secure_storage** 10 (Keystore) | `lib/noyau/auth/magasin_jetons.dart` |
| Navigation | **go_router** 17 | `lib/noyau/navigation/routeur_commun.dart` |
| Thème | Material 3, jetons « Horizon Ivoirien Mobile » | `lib/noyau/theme/` |

---

## 0. Comment le code est partagé

```
lib/
  noyau/       API, session, thème, connexion, modèles communs
  client/      accueil, demandes, dossiers, paiement, suivi
  collecteur/  missions, dépenses, justificatifs
  main_client.dart
  main_collecteur.dart
```

`lib/client/` et `lib/collecteur/` ne s'importent **jamais** l'un l'autre. Ce
n'est pas une convention mais un fait vérifiable : chaque `main` ne remonte
que vers son propre camp, et l'éditeur de liens de Dart laisse l'autre
entièrement de côté. Le bundle collecteur pèse d'ailleurs 500 Ko de moins que
celui du client.

Les règles d'aiguillage — session indéterminée, session absente, compte du
mauvais périmètre — vivent une seule fois, dans
`lib/noyau/navigation/routeur_commun.dart`. Chaque application ne déclare que
ce qui lui est propre, dans un `EspaceApplication`. Les écrire deux fois
garantirait qu'elles divergent.

> **`flutter run` sans argument échoue** : il n'y a plus de `lib/main.dart`, et
> c'est voulu. Il faut désigner l'application :
> `flutter run -t lib/main_client.dart --flavor client`.

---

## 1. Lancer sur un téléphone Android

L'émulateur n'est pas une option sur ce poste : il réclame 2 à 3 Go de RAM à
lui seul. Tout ce qui suit vise donc un **appareil physique branché en USB**.

### Une fois, sur le téléphone

1. Réglages → À propos → taper 7 fois sur « Numéro de build » ;
2. Options pour les développeurs → activer **Débogage USB** ;
3. brancher le câble, accepter l'empreinte RSA affichée.

### Vérifier qu'il est vu

```bash
flutter devices
```

Le téléphone doit apparaître. S'il reste invisible : câble de charge seule
(en essayer un autre), ou pilote OEM manquant sous Windows.

### Le point qui coûte le plus de temps

Le téléphone et le poste doivent se joindre. **`localhost` depuis le téléphone
désigne le téléphone**, pas le poste — c'est l'erreur classique.

Deux façons de faire, au choix.

**A. Par le Wi-Fi** — les deux sur le même réseau :

```bash
flutter run -t lib/main_client.dart     --flavor client     --dart-define=API_BASE_URL=http://192.168.1.68/metho-services/public
flutter run -t lib/main_collecteur.dart --flavor collecteur --dart-define=API_BASE_URL=http://192.168.1.68/metho-services/public
```

L'adresse par défaut est déjà celle-ci ; `--dart-define` est superflu tant que
le poste garde cette IP. Pour la retrouver après un changement — c'est la
première chose à vérifier quand l'application ne joint plus rien :

```powershell
Get-NetIPAddress -AddressFamily IPv4 | Where-Object InterfaceAlias -eq 'Wi-Fi'
```

Il faut aussi qu'Apache écoute au-delà de la boucle locale, et que le pare-feu
Windows laisse entrer le port 80 sur le profil « Réseau privé ».

**B. Par le câble** — plus fiable, et indépendant du réseau :

```bash
adb reverse tcp:8080 tcp:80
flutter run -t lib/main_client.dart --flavor client --dart-define=API_BASE_URL=http://localhost:8080/metho-services/public
```

**Pourquoi 8080 et non 80.** Le tunnel fait écouter le *téléphone* sur le
premier port et renvoie vers le poste sur le second. Or sous Android, un
processus non privilégié ne peut pas se lier à un port inférieur à 1024 :
`adb reverse tcp:80 tcp:80` échoue sur `cannot bind listener: Permission
denied`. Seul le port côté téléphone est contraint — Apache reste sur 80.

Le tunnel ne survit ni au débranchement du câble, ni à un redémarrage du
serveur adb. S'il faut le rétablir :

```bash
adb reverse --list          # doit afficher : UsbFfs tcp:8080 tcp:80
```

`adb reverse` fait pointer le port 80 *du téléphone* vers celui du poste. À
rejouer après chaque débranchement.

Toute adresse autre que celles déjà listées doit être ajoutée à
[`android/app/src/debug/res/xml/network_security_config.xml`](android/app/src/debug/res/xml/network_security_config.xml),
sans quoi Android bloquera la connexion en clair — silencieusement, du point de
vue de l'application.

### Trafic en clair : nominatif des deux côtés

Il existe **deux** `network_security_config.xml`, et la distinction est le seul
garde-fou contre un binaire distribué qui parlerait en clair sans qu'on le
sache :

| Fichier | Variante | Hôtes autorisés |
|---|---|---|
| `android/app/src/debug/res/xml/` | `debug` | postes de développement, émulateur, serveur de production |
| `android/app/src/main/res/xml/` | `release`, `profile` | **le seul hôte de production** |

Le second existe parce que le serveur ne porte pas encore de certificat : sans
lui, l'APK distribué s'installerait, s'ouvrirait, et échouerait sur chaque
appel réseau — un échec qui ressemble à une panne de serveur. L'exception est
nominative : tout autre domaine reste refusé, et le jour où le certificat sera
posé, il suffit de vider le bloc `<domain-config>` et de recompiler.

Le manifeste principal déclare aussi `INTERNET`, que le gabarit de Flutter ne
pose que dans `src/debug` et `src/profile` : sans cette ligne, une compilation
`release` n'atteint aucune adresse.

Voir [`docs/deploiement.md`](../docs/deploiement.md) § HTTPS.

---

## 2. Ce que fait l'application aujourd'hui

**Compte**

- inscription et connexion, refus de l'API rendus champ par champ ;
- session restaurée au lancement depuis le coffre ;
- renouvellement du jeton, transparent ;
- déconnexion.

**Accueil client** — les trois pôles, chacun avec son entrée directe. Une bande
de suivi n'apparaît que s'il y a des dossiers en cours.

**Trois parcours de demande**, tous bâtis sur le même schéma
`saisie → récapitulatif → confirmation` :

| Pôle | Saisie | Particularité |
|---|---|---|
| Marché | liste, budget, lieu, téléphone | lieu et téléphone pré-remplis depuis la fiche client |
| Prestations | nature, durée, date, lieu, précisions | durée et lieu ne s'affichent que s'ils changent quelque chose |
| Location | dates → véhicules libres → chauffeur | recherche de disponibilité sur la période |

**Suivi d'une commande Marché** — frise des sept étapes (nouvelle → payée →
agent affecté → en course → achats terminés → en livraison → livrée), collecteur
affecté, compte de l'argent, dépenses justifiées. Rafraîchi toutes les vingt
secondes tant que la commande avance, et **arrêté dès qu'elle est finale**.

**Paiement mobile money** — Wave, Orange Money, MTN MoMo. L'application initie,
ouvre la page de l'opérateur, puis attend son verdict en interrogeant le serveur
(intervalle court au début, plus espacé ensuite, abandon au bout de trois
minutes). Elle ne dit jamais « payé » avant confirmation de l'opérateur.

**Historique des commandes** — en cours et terminées séparées, avec pour chacune
le budget confié, la monnaie rendue et les frais.

**Suivi** — liste des dossiers (`GET /api/moi/dossiers`), tous pôles réunis.

**Espace agent** — ouvert aux comptes porteurs d'une fiche agent
(`ROLE_AGENT_COLLECTEUR`, `ROLE_CHAUFFEUR`) :

- **liste des missions affectées** — commandes, prestations et courses réunies,
  triées de la plus ancienne à la plus récente : sur le terrain on traite dans
  l'ordre d'arrivée, pas en commençant par la dernière ;
- **mission Marché** — liste de courses, budget confié, saisie des dépenses
  poste par poste, photo du reçu, changements de statut ;
- **course affectée (chauffeur)** — véhicule, période, client, départ et retour.

### La monnaie à rendre, en direct

Elle occupe le haut de l'écran, en grand : c'est le seul chiffre que le
collecteur doit avoir en tête à chaque instant, faute de quoi il avance son
propre argent.

Deux choses la font bouger :

1. **chaque dépense enregistrée** — le serveur renvoie le bilan recalculé avec
   la dépense créée, en une seule réponse ;
2. **la frappe en cours** — pendant la saisie d'un montant, l'écran annonce ce
   que deviendrait la monnaie *après cet achat*. Au marché, la question n'est
   pas « combien me reste-t-il ? » mais « m'en restera-t-il assez après ? ». Le
   bandeau passe au rouge dès que la projection devient négative, **avant**
   validation.

Le bilan n'est jamais recalculé côté application : il vient du serveur à chaque
réponse. Deux calculs sur de l'argent, ce sont deux résultats un jour.

### Photo des justificatifs

Prise via l'appareil photo du système (`image_picker`), compressée à 1600 px et
qualité 70 avant envoi — le serveur plafonne à 8 Mo, et un reçu de marché se lit
largement à cette définition sur une connexion médiocre.

Aucune permission `CAMERA` n'est déclarée : on passe par l'intention système,
qui gère elle-même ses droits. La déclarer rendrait au contraire une
autorisation obligatoire à l'exécution. En revanche `<queries>` déclare
`IMAGE_CAPTURE` — sans quoi, depuis Android 11, la résolution échouerait et le
bouton photo ne ferait rien, sans message.

### Confirmation avant chaque changement de statut

Un agent tape d'une main, souvent en marchant. Un appui involontaire sur
« Confirmer la livraison » clôt une commande que lui seul pouvait faire
avancer — la corriger demande un appel à l'agence. Avant « achats terminés »,
la confirmation rappelle en plus les dépenses encore sans reçu, tant que
l'agent est sur place.

### Le récapitulatif

Chaque parcours passe par une étape de vérification. Elle ne coûte qu'un geste,
et rattrape les deux erreurs qui coûtent le plus cher ensuite : la faute de
frappe sur un budget et l'inversion de deux dates. Elle porte aussi
l'avertissement métier — que le budget confié n'est pas un revenu de l'agence,
qu'un devis n'engage à rien, qu'une demande de location n'immobilise pas encore
le véhicule.

Revenir en arrière depuis le récapitulatif **retrouve la saisie intacte** :
les trois étapes vivent dans un seul écran, l'état ne transite pas par le
routeur.

### Deux points où l'application ne décide pas

**Le prix.** Aucune requête ne porte de montant. Le serveur le fige à partir de
la formule ; ce que l'écran affiche avant validation est une *estimation*, et
le récapitulatif le dit. `test/depot_demandes_test.dart` vérifie qu'aucun champ
de montant ne se glisse dans les charges utiles.

**La durée facturée d'une location.** Elle vient de la réponse du serveur, pas
d'une soustraction locale : la borne de fin est exclue et quelques heures se
facturent une journée. Deux calculs, ce sont deux résultats un jour.

### Le créneau pris entre la recherche et l'envoi

Rien ne peut l'empêcher — réserver pendant la réflexion immobiliserait le parc
pour des demandes jamais confirmées. Le serveur revérifie à l'enregistrement et
rend **409**. L'écran le traite comme un cas normal : il l'annonce, invalide la
liste devenue périmée et ramène à la recherche.

Les écrans de détail d'un dossier restent à construire ; ils affichent
« Écran de détail à venir » plutôt qu'un bouton inerte.

---

## 3. Deux jetons, deux rôles

L'API délivre un couple (voir [`docs/api.md`](../docs/api.md) § 2) :

| Jeton | Durée | Révocable |
|---|---|---|
| Accès (JWT) | 15 min | non — il expire, c'est tout |
| Renouvellement | 30 jours, à usage unique | oui |

Les deux vivent dans le Keystore. `IntercepteurAuthentification` pose le
premier sur chaque requête et le remplace quand il expire.

**Le piège que l'intercepteur évite** : un écran qui lance trois appels de
front essuie trois 401 simultanés. Trois renouvellements partiraient alors en
parallèle, et comme le serveur invalide le jeton présenté à chaque fois
(`single_use: true`), les deux derniers seraient refusés — l'utilisateur serait
déconnecté précisément parce que l'application a bien fait son travail. Le
premier 401 lance donc le renouvellement, les suivants attendent le même
`Future`.

C'est ce que vérifie `test/intercepteur_authentification_test.dart`, et c'est
le test à ne pas casser.

---

## 4. Développer

```bash
flutter pub get
flutter analyze          # doit rester à zéro
flutter test             # 123 tests, communs aux deux applications
```

Les deux applications se compilent séparément. Depuis qu'il existe des
variantes, `--flavor` n'est plus facultatif : Flutter refuse de construire
sans lui plutôt que de produire un binaire au hasard.

```bash
flutter build apk --flavor client     -t lib/main_client.dart     --debug
flutter build apk --flavor collecteur -t lib/main_collecteur.dart --debug
# build/app/outputs/flutter-apk/app-client-debug.apk
# build/app/outputs/flutter-apk/app-collecteur-debug.apk
```

Les deux APK portent des `applicationId` distincts
(`ci.methoservices.client` et `ci.methoservices.collecteur`) : un agent qui est
aussi client peut donc installer les deux sur le même téléphone.

### APK de distribution

Les commandes ci-dessus produisent des binaires de **débogage**, bons pour
essayer sur son propre téléphone. Ce qui part chez les utilisateurs se compile
autrement :

```powershell
.\construire_apk.ps1                        # les deux
.\construire_apk.ps1 -Application client    # une seule
.\construire_apk.ps1 -UrlApi https://…      # autre serveur
```

Le script pose ce qui ne se devine pas et ne se voit qu'après coup, une fois
l'APK installé chez quelqu'un :

- l'adresse de l'API, **gravée dans le binaire** par `--dart-define` — il
  n'existe aucun écran de réglage ;
- la signature de distribution (`android/key.properties`), sans laquelle
  l'application ne pourra jamais être mise à jour ;
- le refus de compiler contre un hôte HTTP absent de la politique réseau
  Android.

Il dépose les binaires et un manifeste `applications.json` dans `public/apk/`,
que le back office lit pour afficher version, taille, empreinte et QR code
(**Outils → Applications mobiles**). La mise en ligne est décrite dans
[`docs/deploiement.md`](../docs/deploiement.md).

### Version web

Servie par Apache depuis `public/mobile/`, **à la même origine que l'API** —
c'est ce qui dispense d'installer un bundle CORS côté Symfony.

```powershell
.\deployer_web.ps1                          # les deux, pour XAMPP
.\deployer_web.ps1 -Application collecteur  # une seule
.\deployer_web.ps1 -Cible production        # pour le VPS
```

`-Cible production` compile pour la **racine du domaine** ; sans lui, le
préfixe `/metho-services/public` du poste XAMPP est embarqué dans la page, qui
s'affiche alors sans jamais joindre l'API.

| | |
|---|---|
| Page de choix | `http://localhost/metho-services/public/mobile/` |
| Clients | `…/mobile/client/` |
| Collecteurs | `…/mobile/collecteur/` |

Le script existe parce que la commande porte trois réglages qui cassent en
silence si on les oublie : `--base-href` doit correspondre exactement au
dossier de destination, `API_BASE_URL` doit rester *relatif*, et le `.htaccess`
doit être recopié à la main — `flutter build` ignore les fichiers cachés, et
sans lui Apache renvoie le dossier vers le contrôleur frontal de Symfony.

### Conventions

- **Tout est en français** — noms de classes, de variables, de fichiers. Le
  code parle la même langue que le métier et que le back office.
- Les commentaires disent **pourquoi**, pas quoi.
- Un appel API ne se fait jamais depuis un widget : il passe par un dépôt
  (`lib/*/depot_*.dart`), exposé par un provider.

### Organisation

```
lib/
  agent/        missions affectées, dépenses, justificatifs, transitions
  api/          Dio, intercepteur de jetons, traduction des erreurs
  auth/         jetons, coffre, session
  marche/       détail et historique des commandes, suivi par sondage
  notifications/ service de notification et mémoire des étapes annoncées
  paiements/    initiation mobile money et attente du verdict
  catalogue/    formules, natures de prestation, disponibilité du parc
  config/       adresse de l'API
  demandes/     dépôt des demandes, pour les trois pôles
  dossiers/     dépôt des listes de dossiers
  ecrans/       un fichier par écran ; un sous-dossier par pôle
  modeles/      projections des réponses JSON
  navigation/   routeur et aiguillage
  theme/        couleurs, typographie, espacements, formats
  widgets/      briques partagées
```

---

## 5. Notifications : ce qui marche, ce qui manque

L'application affiche des notifications **locales** quand elle constate qu'une
commande a changé d'étape. Pour l'utilisateur, cela ressemble à du push : il
n'a pas à garder l'écran de suivi ouvert.

**Mais cela ne marche que tant que l'application tourne.** Application fermée,
plus personne n'interroge le serveur, donc plus rien ne s'affiche — et c'est
justement le cas qui compte pendant les trois heures d'une course.

Le vrai push exige trois pièces absentes, dont deux côté serveur : une table
d'appareils avec ses endpoints, un projet Firebase, et l'émission sur
transition de workflow. Le détail et l'ordre de construction sont dans
[`docs/notifications.md`](../docs/notifications.md).

`ServiceNotifications` a été écrit pour que la greffe soit courte : le rendu,
le canal, la permission et la déduplication existent déjà. Il n'y aura qu'à
changer la source de l'événement.

---

## 6. Ce qui reste à faire

- écrans de détail client : prestation, réservation ;
- écran de terrain pour les prestations affectées (côté agent) ;
- push réel (voir § 5) ;
- téléchargement des PDF (`GET /api/moi/documents/{id}/pdf`) ;
- police Montserrat embarquée — actuellement, Android retombe sur sa police
  système, ce qui décale légèrement le rendu par rapport à la maquette ;
- icône et écran de lancement aux couleurs de la marque.
