# Site public — demandes en ligne et espace client

Le site public n'est pas une vitrine : c'est une **porte d'entrée du système**. Un visiteur y dépose
une commande de courses, une demande de devis ou une réservation de véhicule, et le dossier arrive
dans le back office au même endroit que s'il avait été saisi au comptoir.

| Élément | Emplacement |
|---|---|
| Dépôt des demandes | [`src/Controller/Site/DemandeController.php`](../src/Controller/Site/DemandeController.php) |
| Création des dossiers | [`src/Service/DepotDemandes.php`](../src/Service/DepotDemandes.php) |
| Inscription d'un client | [`src/Controller/Site/InscriptionController.php`](../src/Controller/Site/InscriptionController.php) |
| Création du compte | [`src/Service/InscriptionClient.php`](../src/Service/InscriptionClient.php) |
| Connexion par Google | [connexion-google.md](connexion-google.md) |
| Pièges à robots | [`src/Form/ProtectionAntiSpamType.php`](../src/Form/ProtectionAntiSpamType.php) |
| Formulaires | [`src/Form/Site/`](../src/Form/Site/) |
| Espace client | [`src/Controller/Site/EspaceClientController.php`](../src/Controller/Site/EspaceClientController.php) |
| Redirection après connexion | [`src/Security/RedirectionApresConnexion.php`](../src/Security/RedirectionApresConnexion.php) |
| Limitation de débit | [`config/packages/rate_limiter.yaml`](../config/packages/rate_limiter.yaml) |

---

## 1. Une seule façon de créer un dossier

Trois portes mènent aux mêmes dossiers : le back office, l'API mobile et les formulaires du site.
Si chacune créait les dossiers à sa manière, les règles divergeraient — un tarif figé ici et pas là,
une disponibilité vérifiée d'un seul côté.

[`DepotDemandes`](../src/Service/DepotDemandes.php) est donc le passage obligé. Les contrôleurs ne
font que traduire une requête en appel :

| Porte | Contrôleur | Appelle |
|---|---|---|
| Site public | `Site\DemandeController` | `DepotDemandes` |
| API mobile | `Api\MarcheApiController`, `Api\PrestationApiController`, `Api\ReservationApiController` | `DepotDemandes` |

Le service garantit quatre choses, quelle que soit la porte :

1. **Le tarif est figé** par le [`Tarificateur`](../src/Service/Tarificateur.php). Les signatures
   n'offrent aucun endroit où transmettre un montant : le demandeur ne décide pas de ce qu'il paie.
2. **La disponibilité fait autorité** — une réservation dont le créneau est pris n'est pas même
   enregistrée (voir [reservation-vehicule.md](reservation-vehicule.md)).
3. **Rien d'invalide n'atteint la base** : les contraintes portées par l'entité sont évaluées
   *avant* l'écriture, et un refus lève [`DemandeInvalideException`](../src/Exception/DemandeInvalideException.php).
   L'API en tire une réponse 422 détaillée champ par champ ; le site, lui, a déjà arrêté ces cas
   dans le formulaire.
4. **Le dossier naît au premier statut** de son cycle — commande `NOUVELLE`, prestation `DEVIS`,
   réservation `DEMANDE`. Un visiteur ne s'octroie pas un véhicule : c'est l'agence qui confirme.

### Pourquoi les formulaires n'appellent pas l'API

L'API exige un jeton et une fiche client ; un visiteur anonyme n'a ni l'un ni l'autre. Passer par
elle imposerait de délivrer un jeton à qui n'est pas encore client, c'est-à-dire de créer un compte
pour recevoir une simple demande. Les contrôleurs du site appellent donc le service directement — ce
qui revient au même, puisque c'est là que vivent les règles.

### La fiche client, retrouvée par le téléphone

Le numéro est la clé opérationnelle du métier : c'est par lui que passe la livraison, et c'est ce
qu'un client donne spontanément. `trouverOuCreerLeClient()` le ramène à ses seuls chiffres —
« +225 07 00 » et « 0700 » désignent le même abonné — puis retrouve la fiche ou en ouvre une.

Le revers est assumé : quelqu'un qui saisirait le numéro d'un tiers rattacherait sa demande à la
fiche de ce tiers. **Rien ne lui est divulgué pour autant** — consulter un dossier exige un compte —
et la demande arrive au premier statut, sous les yeux de l'agence avant tout engagement.

---

## 2. Trois protections cumulées

Aucune ne suffit seule ; c'est leur superposition qui tient.

| Protection | Ce qu'elle arrête | Ce qu'elle laisse passer |
|---|---|---|
| Jeton CSRF | La soumission depuis un autre site | Un robot qui charge d'abord la page |
| Pièges anti-spam | Le robot ordinaire, qui remplit tout et poste aussitôt | Une attaque écrite pour ce site |
| Limitation de débit | La campagne délibérée, par adresse IP | Une demande isolée |

### Les deux pièges

**Le pot de miel** — un champ que personne ne voit (`hidden`, `tabindex="-1"`, `aria-hidden`), mais
qu'un robot remplit parce qu'il remplit tout. Son nom, `complement`, ressemble à un vrai champ : un
robot qui repérerait « honeypot » l'éviterait.

**Le temps de saisie** — un humain met plusieurs secondes à remplir un formulaire, un robot le poste
dans la seconde. L'horodatage d'ouverture voyage dans un champ caché. En deçà de
`DELAI_MINIMAL_SECONDES` (3 s), la soumission est refusée ; au-delà de `DELAI_MAXIMAL_SECONDES`
(2 h), la page est réputée périmée et doit être rechargée.

Le message de refus est **volontairement neutre** dans le premier cas : expliquer ce qui a trahi
reviendrait à publier le mode d'emploi du contournement. Dans le second, en revanche, le visiteur
est de bonne foi et doit savoir quoi faire — le message le lui dit.

##### Neutre ne veut pas dire muet

Le refus ne dit pas *pourquoi*, mais il doit dire *quoi faire*. Ce n'était pas le cas, et le
résultat était un cul-de-sac que rien ne signalait :

- la bannière annonçait « Corrigez les points signalés ci-dessous » **quelle que soit la cause**,
  alors qu'un refus des pièges ne met aucun champ en cause ;
- le seul texte affiché sous elle répétait la bannière au mot près.

Le visiteur cherchait donc un champ fautif qui n'existait pas. Deux règles en découlent, valables
pour tous les formulaires du site :

1. **La bannière ne promet que ce qu'elle peut tenir.** L'invitation à corriger des champs
   n'apparaît que s'il y a des erreurs de champ ; une erreur globale se suffit à elle-même.
2. **Le refus indique la sortie** — renvoyer le formulaire. L'horodatage voyage avec la soumission
   refusée, si bien que le second envoi est mesuré depuis l'affichage initial : le délai est alors
   écoulé, et le renvoi passe.

Le message précise en outre que **les mots de passe sont à ressaisir**. Symfony ne réaffiche jamais
un champ de mot de passe, par sécurité : sans cette mention, renvoyer « tel quel » un formulaire
d'inscription échouait sur « Choisissez un mot de passe » — un second refus, pour une raison encore
différente.

Ces deux règles sont verrouillées par
[`InscriptionTest`](../tests/Fonctionnel/Site/InscriptionTest.php).

#### Pourquoi pas un captcha

Un captcha fait payer à chaque visiteur légitime — souvent sur un téléphone, parfois avec une
connexion médiocre — le prix d'une nuisance qu'il ne cause pas. Il dépend en outre d'un service
tiers, donc d'une disponibilité et d'une confidentialité qu'on ne maîtrise pas. Les deux pièges
n'imposent rien à l'utilisateur : il ne les voit pas et n'a rien à prouver.

### La limitation de débit

| Limiteur | Politique | Quota | Portée |
|---|---|---|---|
| `depot_demande_publique` | fenêtre glissante | 5 par heure | dépôt d'une demande |
| `inscription_publique` | fenêtre glissante | 3 par heure | création d'un compte client |
| `recherche_disponibilite` | fenêtre glissante | 60 par heure | recherche de véhicules libres |

Le quota est décompté **après** la validation du formulaire : corriger une faute de frappe ne doit
pas entamer le crédit de quelqu'un qui n'a encore rien déposé. Un dépassement rend une page dédiée
avec le code HTTP 429.

L'inscription est plus étroitement bornée que le dépôt : elle écrit un compte de connexion, pas
seulement un dossier, et on ne crée pas son compte quatre fois de suite. Une adresse déjà prise
consomme malgré tout son jeton — sonder les adresses connues est précisément ce contre quoi ce
quota protège.

---

## 3. Le module de réservation

La recherche et le dépôt sont deux requêtes distinctes, et c'est délibéré.

1. **Recherche** (`GET`) — le formulaire n'a pas de jeton CSRF et pas de préfixe de champ : l'URL
   obtenue est propre et se partage. Elle n'écrit rien.
2. **Dépôt** (`POST`) — chaque véhicule trouvé porte son propre sous-formulaire, avec son jeton.

Entre les deux, un créneau peut être pris par quelqu'un d'autre. `DepotDemandes` revérifie donc la
disponibilité au moment du dépôt, et le contrôleur rattrape `VehiculeIndisponibleException` pour
réafficher la recherche avec le motif exact — le seul traitement honnête de cette course.

---

## 4. L'espace client

Facultatif : **on peut commander sans compte**. Il n'apporte que le suivi — l'avancement des
dossiers, les devis et factures en PDF, et le solde restant à régler.

### La création du compte

`/inscription` ouvre un compte client depuis le site public. Le formulaire est atteint depuis la
page de connexion et depuis la confirmation d'une demande — les deux moments où quelqu'un constate
qu'il lui en faudrait un.

Comme les formulaires de demande, ce contrôleur n'ouvre pas un second chemin : il appelle
[`InscriptionClient`](../src/Service/InscriptionClient.php), **le service qu'appelle déjà
`POST /api/auth/inscription`** pour l'application mobile. Trois garanties en découlent, identiques
des deux côtés :

1. **Compte et fiche naissent ensemble**, dans une seule transaction. Un compte sans fiche se
   connecterait sur un espace vide, sans rien pouvoir faire.
2. **Seul `ROLE_CLIENT` est accordé.** Aucun rôle transmis n'est lu : il n'existe aucun chemin par
   lequel un inscrit se déclarerait collaborateur. Les comptes du personnel se créent depuis le
   back office, et de là seulement.
3. **Le seuil du mot de passe est celui du service** (`LONGUEUR_MINIMALE_MOT_DE_PASSE`). Le
   formulaire le reprend pour éviter un aller-retour, mais ne le redéclare pas.

Les trois protections de la section 2 s'appliquent telles quelles : jeton CSRF, pièges anti-robots,
limitation de débit.

Le visiteur est **connecté dans la foulée**, comme l'API délivre ses jetons : faire ressaisir un
mot de passe à qui vient de le choisir n'apporterait rien.

Un second chemin existe, sans mot de passe : la création de compte avec Google, décrite dans
[connexion-google.md](connexion-google.md). Elle aboutit au même endroit, par le même service.

#### Ce que l'inscription ne fait pas : récupérer une fiche existante

On peut commander sans compte ; une fiche est alors créée à partir du numéro de téléphone. Il
serait tentant, à l'inscription, d'y rattacher le nouveau compte pour que le visiteur y retrouve
ses commandes passées. **C'est refusé, et délibérément.**

Le rapprochement par téléphone est admis pour *déposer* une demande précisément parce qu'il ne
divulgue rien (voir « La fiche client, retrouvée par le téléphone »). S'en servir pour ouvrir un
compte inverserait la règle : il suffirait de connaître le numéro d'un tiers pour lire ses
dossiers, ses montants et son adresse. L'inscription crée donc sa propre fiche.

Rattacher un historique antérieur reste possible, mais c'est un **acte d'agence**, après
vérification de l'identité. La page d'inscription et la confirmation de demande le disent au
visiteur plutôt que de le laisser découvrir un espace vide.

### Le suivi d'une commande Marché

`/espace-client/commandes/{id}` reprend la maquette `suivi_de_ma_commande_marche.html` : frise
d'avancement, collecteur, bilan budgétaire, liste déposée, dépenses et galerie de preuves.

**La frise ne montre pas les sept statuts internes.** « Affectée », « en course » et « achats
terminés » sont trois moments qui comptent pour l'agence et pour personne d'autre : le client n'en
retient qu'une chose, son collecteur est au marché. Le regroupement en quatre repères — *Confirmée ·
En collecte · En livraison · Livrée* — vit dans
[`StatutCommandeMarche::etapesDeSuivi()`](../src/Enum/StatutCommandeMarche.php), et non dans un
gabarit : c'est une règle métier, et le `match` exhaustif oblige à trancher le jour où un statut
sera ajouté.

> La maquette en prévoyait trois. Une quatrième a été ajoutée : « en livraison » est le seul statut
> qui réponde à la question que le client se pose vraiment — c'est parti, ça arrive. La fondre dans
> « livrée » afficherait la commande comme remise alors qu'elle est encore en route.

La même frise habille la fiche du back office, par le gabarit partagé
[`_frise_commande.html.twig`](../templates/_frise_commande.html.twig) : l'agence et le client
regardent le même avancement, il n'y en a qu'un à décrire.

#### Les justificatifs, ouverts au client

Le budget confié **reste l'argent du client** : il est dépensé sur justificatifs, et le reliquat lui
est rendu à la livraison (voir [finance-marche.md](finance-marche.md)). Lui refuser la vue des reçus
reviendrait à lui demander de croire sur parole le décompte de ce qu'on a pris dans sa poche.

`/espace-client/justificatifs/{id}` sert donc la pièce — bornée au client résolu depuis le compte
connecté, jamais depuis l'identifiant d'URL. Une dépense qui n'est pas la sienne répond
« introuvable », comme un dossier étranger. Deux routes pour un même fichier, comme pour les devis
et les factures : chacune porte une règle d'accès, et une seule.

#### Le tableau par article

La liste de courses se découpe en lignes — article, quantité, estimé, réel, statut — par
[`ArticleCommande`](../src/Entity/ArticleCommande.php). Le tableau est rendu par le gabarit partagé
[`_articles_commande.html.twig`](../templates/_articles_commande.html.twig), le même des deux côtés.

Le texte libre déposé par le client **reste** : c'est la demande, mot pour mot, et elle ne se
réécrit pas. Les articles en sont la transcription de travail, qui se corrige et se coche au marché.
Les deux écrans donnent accès à l'un et à l'autre.

La colonne « réel » est **lue au travers de la dépense** rattachée, jamais recopiée : c'est ce qui
garantit que le tableau ne puisse pas contredire le bilan. Voir
[finance-marche.md](finance-marche.md), § « La liste par article n'est pas une troisième somme ».

Les boutons de gestion des lignes n'apparaissent que pour qui détient
`MARCHE_COMMANDE_EXECUTER` — le gabarit le décide lui-même, sans paramètre : un client ne les voit
donc jamais, et il n'existe pas d'appel maladroit qui les ferait apparaître.

#### Ce que la maquette prévoit et que le modèle ne porte pas

| La maquette | Ce qui est affiché |
|---|---|
| Bouton « Chat » | Rien — aucune messagerie n'existe |
| Bouton « Appeler » le collecteur | Rien — publier le téléphone d'un collaborateur ne se décide pas dans un gabarit |
| Carte de localisation *(fiche back office)* | Rien — aucune position n'est enregistrée |

### Le suivi d'une prestation et d'une réservation

Les deux fiches suivent la même construction que le suivi d'une commande : frise d'avancement,
disposition en bento, solde du dossier et pièces émises. Ce qui leur est propre tient au métier.

| | Prestation | Réservation |
|---|---|---|
| Frise | Devis · Planifiée · En réalisation · Livrée | Demande · Confirmée · En cours · Terminée |
| Bloc propre | Les **livrables**, téléchargeables une fois remis | La **caution**, présentée à part du montant |

Les frises viennent des énumérations, comme celle des commandes — `etapesDeSuivi()` et
`rangDeSuivi()` sur les trois statuts de dossier. Le gabarit
[`_frise_commande.html.twig`](../templates/_frise_commande.html.twig) les rend toutes les trois, la
teinte suivant le pôle.

Pour une réservation, les quatre statuts non finaux correspondent un pour un aux quatre repères :
rien à regrouper. La méthode existe malgré tout, pour que les trois pôles répondent de la même façon
au gabarit partagé.

#### Les livrables, enfin téléchargeables

`/espace-client/livrables/{id}` comble un manque : l'espace annonçait « 2 sur 3 remis » sans
permettre d'obtenir les fichiers. Le client voyait qu'on avait livré et devait réclamer les pièces
par un autre canal.

**Un livrable non remis n'est pas téléchargeable** : la date de livraison fait foi, pas la présence
du fichier sur le disque. Un montage déposé pour relecture interne n'est pas une pièce remise. Le
cloisonnement est celui de tout l'espace client.

#### La caution n'est pas un paiement

C'est le point que la fiche doit rendre évident : une somme **consignée**, rendue au retour du
véhicule, déduction faite des retenues justifiées. Elle n'entre pas dans le montant de la location,
et l'écran la présente dans un bloc distinct — consignée, retenue, statut, motif — plutôt que sur
une ligne du décompte, où elle passerait pour un règlement.

### Le périmètre

Tout ce que rend `EspaceClientController` est borné au client **résolu depuis le compte connecté**,
jamais depuis un identifiant transmis dans l'URL. Il n'existe donc aucun paramètre à modifier pour
voir le dossier d'un autre. Un dossier étranger, ou sans propriétaire, donne la même réponse qu'un
dossier inexistant : « Dossier introuvable. » Les distinguer permettrait de sonder l'existence des
dossiers d'autrui, un numéro après l'autre.

C'est exactement la règle de l'API (voir [`AccesApi`](../src/Api/AccesApi.php) et
[api.md](api.md)) : les deux portes donnent sur les mêmes dossiers, elles se ferment pareil.

L'accès entier est soumis à l'habilitation `ESPACE_CLIENT_ACCESS` — posée sur la classe, pas action
par action — et toutes les routes d'`EspaceClientController` sont en `GET` : une écriture sur un
dossier qui s'y glisserait échapperait aux machines à états du back office.

### Le compte lui-même

Une seule écriture est ouverte au client, et elle ne porte sur aucun dossier : son mot de passe.
Elle vit donc dans un contrôleur distinct,
[`CompteClientController`](../src/Controller/Site/CompteClientController.php), pour que l'invariant
ci-dessus reste vrai sans exception.

`/espace-client/mot-de-passe` couvre deux situations :

| Le compte | Ce que l'écran demande |
|---|---|
| A déjà un mot de passe | L'actuel, puis le nouveau deux fois |
| Créé par Google, sans mot de passe | Le nouveau deux fois — il n'y a rien à confirmer |

**Le mot de passe actuel est exigé**, et ce n'est pas une formalité : une session laissée ouverte
sur un téléphone posé sur une table suffirait sinon à confisquer le compte. Le connaître est la
seule chose qui distingue le titulaire de qui passait par là.

Le second cas est la raison d'être de l'écran. Jusqu'ici, un client inscrit par Google ne pouvait
entrer que par Google : le jour où il perdait l'accès à son compte Google, il perdait le nôtre avec.
Une fois le mot de passe défini, **les deux façons d'entrer coexistent**.

Le client est **reconnecté dans la foulée**, et c'est nécessaire :
[`User::isEqualTo()`](../src/Entity/User.php) compare le mot de passe, si bien que la session en
cours cesse de correspondre au compte à l'instant où il change — l'écran qui vient de servir le
client le déconnecterait. Les *autres* sessions, elles, tombent : c'est précisément ce qu'on attend
d'un changement de mot de passe.

### Après la connexion

Le formulaire de connexion est unique. [`RedirectionApresConnexion`](../src/Security/RedirectionApresConnexion.php)
oriente ensuite selon le compte :

1. la page demandée avant la connexion, si elle existe ;
2. sinon le tableau de bord, pour qui a `BACKOFFICE_ACCESS` ;
3. sinon l'espace client.

Un compte client qui n'a pas encore de fiche voit une page l'expliquant, plutôt qu'un écran vide.

### Une porte à la racine : `/connexion` et `/deconnexion`

Les deux routes vivaient sous `/admin`, du temps où seul le personnel se connectait. L'adresse était
devenue fausse deux fois.

**Pour le visiteur.** Le bouton « Mon Compte » du site public menait à une adresse
d'administration. Rien n'y invite un client — et c'est pourtant là que se trouve « Continuer avec
Google ».

**Pour la configuration.** La règle `access_control` `^/admin` s'applique **avant** l'écouteur de
déconnexion. Il avait donc fallu exempter `^/admin/connexion$` pour que les anonymes puissent
entrer, puis `^/admin/deconnexion$` parce qu'un client — qui n'a pas `BACKOFFICE_ACCESS` — recevait
un 403 en cliquant sur « Se déconnecter » et restait connecté sans moyen de sortir. Deux exceptions
dont la seule cause était le préfixe.

À la racine, les deux routes ne rencontrent aucune règle : elles sont ouvertes parce que rien ne les
ferme. [`SecurityController`](../src/Controller/SecurityController.php) a quitté `Controller\Admin`
pour la même raison — il n'appartient pas au back office, il mène aux deux espaces.

Les anciennes adresses **redirigent** (voir `config/routes.yaml`) : une adresse de connexion se
note, se met en signet et se transmet, c'est celle qu'il ne faut pas casser en déménageant. Elles
restent les deux seules entrées `PUBLIC_ACCESS` sous `^/admin`, sans quoi la règle les
intercepterait avant que la redirection ne s'exécute ; elles disparaîtront ensemble.

> Le déménagement n'ouvre rien : `^/admin` exige toujours `BACKOFFICE_ACCESS`, et
> [`ConnexionTest`](../tests/Fonctionnel/Site/ConnexionTest.php) vérifie qu'un client y reste
> refusé, que chacun est orienté vers son espace, et que les deux publics peuvent sortir.

---

## 5. Ce que la couverture de tests garantit

| Test | Ce qu'il verrouille |
|---|---|
| [`ProtectionAntiSpamTypeTest`](../tests/Form/ProtectionAntiSpamTypeTest.php) | Les deux pièges arrêtent le robot **sans gêner l'humain** ; aucun formulaire de `src/Form/Site` n'est publié sans protection |
| [`DepotDemandesTest`](../tests/Service/DepotDemandesTest.php) | Tarif figé, statut initial, refus avant écriture, créneau pris refusé — pour les trois portes à la fois |
| [`EspaceClientPerimetreTest`](../tests/Controller/EspaceClientPerimetreTest.php) | Un identifiant deviné n'ouvre rien, et le refus ne révèle pas l'existence du dossier |
| [`InscriptionTest`](../tests/Fonctionnel/Site/InscriptionTest.php) | L'inscription n'accorde que `ROLE_CLIENT`, crée compte **et** fiche, connecte dans la foulée ; adresse déjà prise, mot de passe trop court, pièges et quota refusent sans rien créer ; un client peut se déconnecter |
