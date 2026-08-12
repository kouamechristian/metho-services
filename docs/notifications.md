# Notifications — push, SMS, et le service qui arbitre

Un client doit savoir que son collecteur est en route ; un agent, qu'une
mission lui échoit. Ce document décrit comment ces messages partent, par quel
canal, et pourquoi si peu.

| Élément | Emplacement |
|---|---|
| Service central | [`src/Notification/ServiceNotifications.php`](../src/Notification/ServiceNotifications.php) |
| Événements notifiables | [`src/Notification/EvenementNotifiable.php`](../src/Notification/EvenementNotifiable.php) |
| Canal push (FCM) | [`src/Notification/CanalPush.php`](../src/Notification/CanalPush.php) |
| Canal SMS | [`src/Notification/CanalSms.php`](../src/Notification/CanalSms.php) |
| Déclencheur | [`src/EventSubscriber/NotificationWorkflowSubscriber.php`](../src/EventSubscriber/NotificationWorkflowSubscriber.php) |
| Registre des appareils | [`src/Entity/AppareilMobile.php`](../src/Entity/AppareilMobile.php) |
| API d'enregistrement | [`src/Controller/Api/AppareilApiController.php`](../src/Controller/Api/AppareilApiController.php) |

---

## 1. Le chemin d'une notification

```
transition de workflow
   └─ NotificationWorkflowSubscriber        (workflow.*.completed)
        └─ NotificationAEnvoyer             (message, identifiants seulement)
             └─ file Messenger « async »
                  └─ NotificationAEnvoyerHandler
                       └─ ServiceNotifications
                            ├─ CanalPush  → Firebase → appareil
                            └─ CanalSms   → passerelle locale → téléphone
```

### Pourquoi le déclencheur est sur le workflow

Une commande passe « en livraison » depuis **trois endroits** : le back
office, l'API mobile de l'agent, et demain peut-être un traitement
automatique. Notifier depuis chaque appelant, c'est garantir qu'un des trois
sera oublié — et que le client sera prévenu ou non selon le chemin emprunté.

La machine à états, elle, est le passage obligé. Un seul abonné branché dessus
couvre tous les chemins, présents et à venir.

On écoute `completed` et non `transition` : à ce moment la transition est
faite. Notifier avant serait annoncer quelque chose qu'un garde peut encore
refuser.

### Pourquoi une file

Une transition s'exécute dans une requête que quelqu'un attend — un collecteur
qui déclare une livraison, debout dans la rue. Y greffer un appel à Firebase,
et peut-être un second à une passerelle SMS, ajouterait deux allers-retours à
sa requête et la ferait échouer si Google est lent.

Le message ne porte que des **identifiants**, jamais d'entités : une entité
Doctrine sérialisée dans une file est une source d'ennuis, et le gestionnaire
recharge depuis la base, où l'état fait foi au moment du traitement.

Le consommateur se lance par :

```bash
php bin/console messenger:consume async --time-limit=3600
```

À placer sous supervision (systemd ou supervisor) ; le `--time-limit` évite les
fuites mémoire d'un processus qui vivrait des semaines.

---

## 2. Ce qui est notifié — et surtout, ce qui ne l'est pas

Les workflows comptent une trentaine de transitions. **Neuf** donnent lieu à
une notification.

| Transition | Événement | Destinataire |
|---|---|---|
| `enregistrer_paiement` | Commande confirmée | client |
| `affecter_collecteur` | Agent affecté | client **et** agent |
| `partir_en_livraison` | En livraison | client |
| `livrer` | Livrée | client |
| `confirmer` (prestation) | Devis accepté | client |
| `livrer` (prestation) | Prestation livrée | client |
| `confirmer` (réservation) | Réservation confirmée | client **et** chauffeur |

`demarrer_course`, `terminer_achats`, `annuler` ne notifient personne.

**Pourquoi si peu.** Notifier chaque transition reviendrait à envoyer une
dizaine de messages par dossier. La seule réaction possible d'un utilisateur
est alors de couper les notifications de l'application — et une fois coupées,
elles ne se rallument jamais. Ne figurent donc ici que les étapes où quelque
chose change *pour le destinataire* : il doit se préparer, attendre quelqu'un,
ou son argent a bougé.

L'agent n'est averti qu'à **l'affectation** : c'est le seul moment où un
travail lui échoit. La suite, c'est lui qui la déclenche.

---

## 3. L'arbitrage entre canaux

**Le push d'abord, le SMS seulement à défaut.**

Un client qui a l'application n'a pas besoin d'un SMS payant pour la même
information, et recevoir les deux agace. Le SMS ne part que si :

1. aucun appareil n'est enregistré pour ce compte, **ou** le push a échoué ;
2. **et** l'événement le justifie — trois sur neuf.

Le SMS se facture à l'unité et arrive sans qu'on puisse le refuser. Il est
réservé à ce qui appelle une action ou une présence : commande confirmée, en
livraison, livrée. Un agent n'en reçoit jamais — l'application est son outil de
travail.

Un canal non configuré est **ignoré en silence** : on peut déployer sans
passerelle SMS, ou sans Firebase, sans que rien ne casse.

### Rien ne remonte jamais

Notifier est un service rendu, pas une opération métier. Aucun canal ne lève,
le service absorbe même les exceptions imprévues, et la mise en file elle-même
est protégée. Le pire cas acceptable est une notification perdue ; un
collecteur qui ne peut pas déclarer une livraison parce que Firebase est
tombé, non.

---

## 4. Ce qu'une notification ne dit jamais

Une notification s'affiche sur un **écran verrouillé**, à la vue de qui passe.

Les textes sont donc des **constantes**. Le seul emplacement variable est le
numéro du dossier, dans le titre. Ni montant, ni adresse, ni téléphone n'y
entre — et `EvenementNotifiableTest` le vérifie en interdisant tout autre
emplacement d'interpolation.

« Votre commande n°42 arrive » se publie. « Votre commande de 25 000 F pour
Cocody Angré arrive », non.

---

## 5. Configuration

### Push — Firebase Cloud Messaging (HTTP v1)

```dotenv
FCM_SERVICE_ACCOUNT=/etc/metho/firebase-compte-service.json
```

Console Firebase → Paramètres → Comptes de service → **Générer une nouvelle
clé privée**. Le fichier obtenu est un **secret** : il ouvre l'envoi de
notifications à tous les appareils du projet. Le déposer hors du dépôt, lisible
par le seul utilisateur du serveur web.

L'ancienne API à clé serveur est arrêtée ; HTTP v1 exige un jeton OAuth2 obtenu
par assertion JWT signée. [`JetonGoogle`](../src/Notification/JetonGoogle.php)
s'en charge en une quarantaine de lignes plutôt que d'ajouter les bibliothèques
Google et leurs vingt dépendances. Le jeton est mis en cache une heure.

### SMS — passerelle locale

```dotenv
SMS_GATEWAY_URL=https://api.monagregateur.ci/v1/sms
SMS_GATEWAY_KEY=...
SMS_GATEWAY_SENDER=MethoServ
SMS_GATEWAY_FIELD_FROM=from
SMS_GATEWAY_FIELD_TO=to
SMS_GATEWAY_FIELD_TEXT=message
```

**Pourquoi une passerelle locale.** Un SMS émis depuis l'étranger vers un
numéro ivoirien arrive avec un identifiant international, coûte plusieurs fois
le prix local, et se fait parfois filtrer. Les agrégateurs ivoiriens délivrent
depuis le réseau national avec un nom d'expéditeur enregistré.

Ils n'ont en revanche **aucune API commune** : les trois noms de champs sont
donc configurables, ce qui couvre les passerelles attendant `recipient`/`text`
ou `msisdn`/`body` sans toucher au code.

L'expéditeur doit être un nom **enregistré** auprès de l'opérateur. Un nom non
déclaré fait rejeter les messages, ou les fait arriver depuis un numéro court
anonyme — que le destinataire prend pour du démarchage.

Les numéros locaux sont mis au format international automatiquement ; un numéro
inexploitable n'est **pas** envoyé plutôt que reconstitué au jugé. Un SMS mal
adressé arrive chez quelqu'un, et il porte le nom de l'agence.

---

## 6. Le registre des appareils

`POST /api/moi/appareils` · `GET /api/moi/appareils` · `POST /api/moi/appareils/retrait`

Trois règles, et la troisième est la plus importante :

1. **Le jeton tourne.** Firebase le renouvelle sans prévenir ; l'application
   réenregistre, et l'unicité en base empêche les doublons.
2. **Un compte, plusieurs appareils.** Le téléphone personnel et celui de
   service reçoivent tous les deux.
3. **La déconnexion supprime le jeton.** Sans cela, le prochain utilisateur du
   même téléphone recevrait les notifications du précédent. Ce n'est pas une
   gêne, c'est une fuite.

Le nettoyage est automatique dans l'autre sens : quand Firebase répond
`UNREGISTERED`, `NOT_FOUND` ou `INVALID_ARGUMENT`, `CanalPush` **supprime la
ligne**. Sans cela, la table se remplirait de jetons morts qu'on retente
indéfiniment.

---

## 7. Ce qui reste à faire côté mobile

Le serveur est prêt et testé. Il manque, côté application :

| Étape | Ce qu'elle demande |
|---|---|
| 1. Projet Firebase | Créer le projet, télécharger `google-services.json` dans `mobile/android/app/` |
| 2. Dépendances | `flutter pub add firebase_core firebase_messaging` + le greffon Gradle `com.google.gms.google-services` |
| 3. Enregistrement | Appeler `DepotAppareils.enregistrer()` après connexion et sur `onTokenRefresh` |
| 4. Retrait | Appeler `DepotAppareils.retirerSansEchouer()` à la déconnexion |
| 5. Réception | Brancher `FirebaseMessaging.onMessage` sur `ServiceNotifications.afficher()` |

**L'étape 1 bloque les autres, et elle demande un compte Google.** Le greffon
Gradle fait échouer la compilation si `google-services.json` est absent :
ajouter les dépendances avant d'avoir le fichier casserait un projet qui
compile. C'est pourquoi elles ne sont pas encore là.

Les étapes 3 à 5 sont courtes par construction :
[`DepotAppareils`](../mobile/lib/notifications/depot_appareils.dart) existe
déjà, et
[`ServiceNotifications`](../mobile/lib/notifications/service_notifications.dart)
porte déjà le canal `suivi_commandes` — celui-là même que `CanalPush` désigne
dans sa charge utile, pour que la notification arrive dans le bon réglage
Android.

En attendant, l'application affiche des notifications **locales** quand elle
constate un changement d'étape : cela ne marche que si elle tourne, mais le
rendu est déjà celui qu'aura le push.
