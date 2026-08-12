# Passerelles de paiement mobile — configuration et exploitation

Trois opérateurs sont intégrés : **Wave**, **Orange Money** et **MTN MoMo**. Ce document décrit
d'abord ce qu'il faut renseigner pour les faire fonctionner, puis comment l'intégration est
construite et ce qui la sécurise.

Le suivi des soldes qui en découle est décrit dans [`docs/reglements.md`](reglements.md).

| Élément | Emplacement |
|---|---|
| Contrat commun | [`src/Passerelle/PaymentGatewayInterface.php`](../src/Passerelle/PaymentGatewayInterface.php) |
| Implémentations | `WaveGateway`, `OrangeMoneyGateway`, `MtnMomoGateway` dans [`src/Passerelle/`](../src/Passerelle/) |
| Vérification des signatures | [`src/Passerelle/SignatureWebhook.php`](../src/Passerelle/SignatureWebhook.php) |
| Réception des notifications | [`src/Controller/WebhookPaiementController.php`](../src/Controller/WebhookPaiementController.php) |
| Traitement | [`src/Service/RecepteurWebhookPaiement.php`](../src/Service/RecepteurWebhookPaiement.php) |
| Ouverture d'une transaction | [`src/Service/InitiateurPaiement.php`](../src/Service/InitiateurPaiement.php) |

---

## 1. Les clés d'API

**Aucune clé n'est écrite dans le dépôt.** Toutes viennent de l'environnement, avec la chaîne vide
pour seule valeur par défaut. Une passerelle sans clé se déclare *non configurée* et refuse
d'initier une transaction — l'application démarre donc parfaitement sans le moindre secret, ce qui
est exactement ce qu'on veut en développement et en intégration continue.

Les variables sont déclarées, vides, dans `.env` (versionné, elles doivent **y rester vides**) et
renseignées :

- en développement, dans **`.env.local`** — non versionné ;
- en production, dans l'environnement du serveur ou via `composer dump-env prod`.

### Wave — API Checkout

| Variable | Où l'obtenir |
|---|---|
| `WAVE_API_KEY` | Tableau de bord marchand Wave → *API keys*. Clé secrète, jamais la publique. |
| `WAVE_WEBHOOK_SECRET` | Tableau de bord Wave → *Webhooks*, à la création de l'abonnement. |
| `WAVE_API_URL` | Racine de l'API. Distincte en bac à sable et en production. |

### Orange Money — API Web Payment

| Variable | Où l'obtenir |
|---|---|
| `ORANGE_MONEY_API_KEY` | Portail développeur Orange, après validation du contrat marchand. |
| `ORANGE_MONEY_MERCHANT_KEY` | Clé marchand (`merchant_key`) remise avec le contrat. |
| `ORANGE_MONEY_WEBHOOK_SECRET` | Secret partagé convenu pour la signature des notifications. |
| `ORANGE_MONEY_API_URL` | Racine de l'API Web Payment. |

### MTN MoMo — API Collection

| Variable | Où l'obtenir |
|---|---|
| `MTN_MOMO_SUBSCRIPTION_KEY` | Portail développeur MTN → produit *Collections* → clé d'abonnement. |
| `MTN_MOMO_USER_ID` | Utilisateur d'API créé sur le portail (UUID). |
| `MTN_MOMO_API_KEY` | Clé associée à cet utilisateur. |
| `MTN_MOMO_WEBHOOK_SECRET` | Facultatif — voir § 5. |
| `MTN_MOMO_API_URL` | Racine de l'API. |
| `MTN_MOMO_ENVIRONNEMENT` | `sandbox` en bac à sable, nom du marché en production. |

### URL de notification à déclarer chez chaque opérateur

Une URL par opérateur, en **HTTPS** :

```
https://<votre-domaine>/webhooks/paiement/wave
https://<votre-domaine>/webhooks/paiement/orange-money
https://<votre-domaine>/webhooks/paiement/mtn-momo
```

Une URL distincte plutôt qu'une seule partagée : chaque opérateur a sa signature et son
vocabulaire, et deviner l'émetteur d'après la charge utile serait à la fois fragile et dangereux.

### Vérifier la configuration

```bash
php bin/console debug:container --tag=app.passerelle_paiement   # les trois passerelles sont-elles chargées ?
php bin/console debug:router | grep webhook                      # la route est-elle exposée ?
```

---

## 2. Le cycle d'une transaction

```mermaid
graph LR
    A[initier] --> B[EN_ATTENTE]
    B --> C{notification}
    C -->|signature valide| D[CONFIRME]
    C -->|signature valide| E[ECHOUE]
    C -->|signature invalide| F[refusée, 401]
    B -->|webhook perdu| G[verifierStatut]
    G --> D
    G --> E
```

1. **Initiation** — `InitiateurPaiement::initier()` appelle l'opérateur, *puis* enregistre le
   règlement. L'ordre compte : si l'opérateur refuse ou reste injoignable, **rien n'est écrit**. Il
   ne reste pas en base de règlement fantôme, éternellement en attente, dont personne ne saurait
   quoi faire.
2. **Attente** — le règlement porte une *référence interne* (UUID v4). C'est le fil qui reliera la
   notification à venir : sans elle, un webhook serait impossible à rattacher.
3. **Notification** — l'opérateur appelle notre URL. Signature, puis traitement (§ 3).
4. **Rattrapage** — un webhook peut se perdre. `verifierStatut()` interroge l'opérateur et applique
   sa réponse. Le geste est sans risque : le traitement est idempotent.

Un webhook n'est jamais qu'une **annonce**. Il est signé, donc digne de foi, mais il peut arriver
deux fois, dans le désordre, ou jamais. Ce qui rend l'ensemble fiable, c'est l'idempotence du
traitement et la possibilité d'interroger l'opérateur — pas la confiance dans la notification.

---

## 3. Ce qui sécurise les webhooks

L'endpoint est **public** : les opérateurs appellent depuis leurs serveurs, sans session, sans
jeton applicatif, sans CSRF possible. La signature tient donc lieu d'authentification — il n'y en a
pas d'autre, et c'est délibéré.

Quatre gardes, dans cet ordre :

| # | Garde | Ce qu'elle empêche |
|---|---|---|
| 1 | **Signature HMAC-SHA256** | Qu'un tiers déclare ses propres règlements confirmés. |
| 2 | **Idempotence** | Qu'une retransmission compte le paiement deux fois — ou qu'un échec tardif défasse un encaissement acquis. |
| 3 | **Relecture à la source** | Qu'un callback non signé fasse foi (MTN, § 5). |
| 4 | **Concordance du montant** | Qu'une transaction de 100 FCFA solde une facture de 100 000. |

Trois précautions gouvernent la vérification de signature, et aucune n'est facultative :

- **comparaison à temps constant** (`hash_equals`) — une comparaison ordinaire s'arrête au premier
  caractère différent, et sa durée renseigne l'attaquant, qui peut reconstituer la signature octet
  par octet ;
- **condensat calculé sur le corps brut**, jamais sur des données re-sérialisées : `json_decode`
  puis `json_encode` réordonne les clés et change les espaces, donc le condensat ;
- **fenêtre de tolérance de 5 minutes** sur l'horodatage signé, sans laquelle une notification
  authentique interceptée pourrait être rejouée indéfiniment. Le futur est refusé au même titre que
  le passé.

### Codes de retour

Un opérateur retransmet tant qu'il ne reçoit pas de 2xx. On acquitte donc **tout ce qui a été
compris** :

| Situation | Code | Pourquoi |
|---|---|---|
| Traitée (confirmée, échouée, en cours) | `200` | Rien à retransmettre. |
| Référence inconnue, montant divergent | `200` | Retransmettre n'y changerait rien ; l'incident est journalisé. |
| Signature absente ou invalide | `401` | Sans détail : rien à apprendre à qui sonde l'URL. |
| Secret de webhook non configuré | `503` | **Notre** déploiement est en faute ; on refuse plutôt que d'accepter sans vérifier. |
| Charge utile illisible | `400` | La retransmettre ne servirait à rien. |
| Panne de notre côté | `500` | Seul cas où l'opérateur doit réessayer. |

---

## 4. Ajouter un opérateur

Écrire une classe qui implémente `PaymentGatewayInterface`, et ajouter sa valeur à
`App\Enum\MoyenPaiement`. Le conteneur la collecte automatiquement (`_instanceof` + `!tagged_iterator`
dans `config/services.yaml`) : **aucune liste n'est à tenir à jour**, ni dans le registre, ni dans le
contrôleur. Les trois lignes de configuration suivent le modèle des autres.

---

## 5. Ce qui doit être confirmé auprès de l'opérateur

Cette section est la plus importante de ce document. L'intégration est construite sur les schémas
d'API publiés par les trois opérateurs, mais **plusieurs points dépendent de votre contrat marchand
et de la version d'API qui vous est ouverte**. Ils sont tous paramétrés — aucun n'est figé dans le
code — mais ils doivent être vérifiés en bac à sable avant toute mise en production.

### Wave

- Le schéma de signature retenu est `Wave-Signature: t=<horodatage>, v1=<condensat>`, le condensat
  portant sur `horodatage + corps brut`. **À confirmer** : la présence d'un séparateur entre les
  deux. `SignatureWebhook::verifierHorodatee()` prend un paramètre `$separateur` — un caractère à
  changer si nécessaire, dans `WaveGateway::verifierSignature()`.
- Les noms de champs lus (`data.client_reference`, `data.payment_status`, `data.id`, `data.amount`)
  sont tolérants : plusieurs chemins sont essayés pour chacun.

### Orange Money

- **L'authentification.** L'implémentation envoie `ORANGE_MONEY_API_KEY` en jeton porteur. Si votre
  contrat impose un jeton OAuth2 obtenu auprès du point d'entrée `/oauth/v3/token`, c'est dans
  `OrangeMoneyGateway` — et **seulement là** — qu'il faut l'intercaler ; rien d'autre dans
  l'application n'en dépend.
- **La signature des notifications.** Le nom de l'en-tête est `OrangeMoneyGateway::EN_TETE_SIGNATURE`
  (`X-Orange-Signature` par défaut) ; le condensat porte sur le corps brut. Si votre contrat prévoit
  un `notif_token` plutôt qu'un HMAC, c'est cette méthode qu'il faut adapter.

### MTN MoMo

- **MTN ne signe pas ses callbacks de façon normalisée.** L'intégration en tient compte :
  `MtnMomoGateway::exigeUneConfirmationParStatut()` rend `true`, ce qui fait que la notification
  n'est jamais crue sur parole — l'état réel est systématiquement relu via
  `GET /collection/v1_0/requesttopay/{referenceId}`. La notification sert à savoir *quand* regarder,
  jamais *quoi* écrire.
- Si votre contrat prévoit un secret partagé, renseignez `MTN_MOMO_WEBHOOK_SECRET` : la signature
  sera alors vérifiée **en plus** de la relecture. Attention — dès qu'un secret est configuré, une
  notification non signée est refusée : on ne retombe jamais silencieusement sur le mode non signé.
- La référence interne est un **UUID v4** parce que MTN l'exige dans `X-Reference-Id`. Wave et
  Orange acceptent une chaîne libre ; un format unique pour les trois évite un cas particulier.

---

## 6. Exploitation

- **Un règlement bloqué en attente** : le client dit avoir payé, rien n'est arrivé. Interroger
  l'opérateur avec `InitiateurPaiement::rafraichir()` ; l'application de la réponse est idempotente.
- **Journalisation.** Les initiations, confirmations et échecs sont tracés avec l'identifiant du
  règlement et la référence de transaction. **Aucune clé ni signature n'est journalisée.** Les
  montants divergents et références inconnues sortent en `warning`/`alert` : ce sont eux qu'il faut
  surveiller, ils trahissent soit une erreur de configuration, soit une tentative de fraude.
- **Audit.** L'entité `Paiement` est `Auditable` : chaque changement de statut est journalisé, y
  compris ceux venus d'un webhook — l'auteur est alors nul, ce que le journal sait représenter
  (voir [`docs/audit.md`](audit.md)).

---

## 7. Ce qui n'est pas encore fait

Aucun écran de back office ne déclenche encore un paiement mobile : `InitiateurPaiement` est prêt et
testé, mais rien ne l'appelle depuis l'interface. Il manque également le rapprochement automatique
des relevés d'opérateur. Ces deux chantiers sont indépendants de la couche décrite ici.
