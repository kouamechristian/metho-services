# Habilitations — matrice rôles / permissions

Ce document décrit le système d'habilitation de Metho Services : les rôles, leur hiérarchie,
et la permission accordée à chacun.

> **Source de vérité** : la matrice est définie en PHP dans
> [`src/Security/Permission.php`](../src/Security/Permission.php) et appliquée par
> [`src/Security/PermissionVoter.php`](../src/Security/PermissionVoter.php).
> Le présent document en est la transcription lisible. Les deux sont maintenus cohérents
> par [`tests/Security/PermissionVoterTest.php`](../tests/Security/PermissionVoterTest.php),
> qui échoue si l'un diverge de l'autre.

---

## 1. Les deux niveaux d'habilitation

Le système fonctionne à deux étages, volontairement séparés :

| Niveau | Mécanisme | Répond à la question |
|---|---|---|
| **Gros grain** | `role_hierarchy` dans `config/packages/security.yaml` + `access_control` | « Cette personne a-t-elle le droit d'entrer dans le back office ? » |
| **Fin** | `App\Security\PermissionVoter` + matrice `App\Security\Permission` | « Cette personne a-t-elle le droit de *valider une facture* ? » |

Le code applicatif ne teste **jamais** un rôle en dur (`is_granted('ROLE_COMPTABLE')`) : il teste
une permission (`is_granted('FACTURE_VALIDATE')`). Faire évoluer les droits d'un rôle ne demande
alors qu'une modification de la matrice, sans toucher aux contrôleurs ni aux gabarits.

---

## 2. Les rôles

### Rôles métier (attribuables à un compte)

| Rôle | Libellé | Périmètre |
|---|---|---|
| `ROLE_ADMIN` | Administrateur | Administration complète : comptes, paramètres, dépôt des marchés. Dispose de **toutes** les permissions par construction. |
| `ROLE_SUPERVISEUR` | Superviseur | Encadrement opérationnel des trois pôles : création et validation des dossiers, marchés, collectes et réservations. |
| `ROLE_AGENT_COLLECTEUR` | Agent collecteur | Agent de terrain : saisie des collectes rattachées aux prestations. |
| `ROLE_CHAUFFEUR` | Chauffeur | Consultation de la flotte et suivi de ses propres courses. |
| `ROLE_COMPTABLE` | Comptable | Facturation, encaissements et rapports financiers. |
| `ROLE_CLIENT` | Client | **Externe à l'agence.** Espace client uniquement, jamais le back office. |

Cette liste est la liste blanche `User::ROLES` ; l'entité refuse à la validation tout rôle
qui n'y figure pas.

### Rôles techniques (jamais attribués, obtenus par héritage)

| Rôle | Rôle dans le modèle |
|---|---|
| `ROLE_USER` | Porté par tout compte authentifié, quel qu'il soit. |
| `ROLE_PERSONNEL` | Marque un collaborateur de l'agence. **C'est lui, et lui seul, qui ouvre le back office.** `ROLE_CLIENT` ne l'obtient pas. |

### Hiérarchie

```mermaid
graph BT
    ADMIN[ROLE_ADMIN] --> SUP[ROLE_SUPERVISEUR]
    SUP --> PERS[ROLE_PERSONNEL]
    CHF[ROLE_CHAUFFEUR] --> PERS
    AGC[ROLE_AGENT_COLLECTEUR] --> PERS
    CPT[ROLE_COMPTABLE] --> PERS
    PERS --> U[ROLE_USER]
    CLI[ROLE_CLIENT] --> U
```

*(une flèche se lit « hérite de »)*

Deux choix de conception méritent d'être explicités :

- **`ROLE_SUPERVISEUR` n'hérite pas des rôles opérationnels.** Ses droits sont énumérés un par un
  dans la matrice. C'est ce qui permet d'exprimer qu'il *supervise* la facturation
  (`FACTURE_VIEW`) sans pouvoir la *valider* (`FACTURE_VALIDATE`) — une séparation des tâches
  qu'un héritage `ROLE_SUPERVISEUR → ROLE_COMPTABLE` rendrait impossible à écrire.
- **`ROLE_CLIENT` est une branche séparée.** Il descend directement de `ROLE_USER`, sans passer
  par `ROLE_PERSONNEL`. Un client ne peut donc structurellement pas atteindre `/admin`, même si
  on lui ajoutait des permissions par erreur.

---

## 3. Matrice des permissions

Légende : ✔ accordée · non accordée

Colonnes : **ADM** Administrateur · **SUP** Superviseur · **AGC** Agent collecteur ·
**CHF** Chauffeur · **CPT** Comptable · **CLI** Client

### Accès aux espaces

| Permission | ADM | SUP | AGC | CHF | CPT | CLI |
| --- | :-: | :-: | :-: | :-: | :-: | :-: |
| `BACKOFFICE_ACCESS` | ✔ | ✔ | ✔ | ✔ | ✔ | · |
| `ESPACE_CLIENT_ACCESS` | ✔ | · | · | · | · | ✔ |

### Comptes

| Permission | ADM | SUP | AGC | CHF | CPT | CLI |
| --- | :-: | :-: | :-: | :-: | :-: | :-: |
| `CLIENT_VIEW` | ✔ | ✔ | · | · | ✔ | · |
| `CLIENT_MANAGE` | ✔ | ✔ | · | · | · | · |
| `USER_LIST` | ✔ | ✔ | · | · | · | · |
| `USER_CREATE` | ✔ | · | · | · | · | · |
| `USER_EDIT` | ✔ | · | · | · | · | · |
| `USER_TOGGLE_ACTIVE` | ✔ | · | · | · | · | · |

Il n'existe volontairement **pas** de permission de suppression de compte : un compte qui ne
doit plus servir est désactivé (`actif = false`), ce qui préserve l'historique des dossiers,
des collectes et des factures qui lui sont rattachés.

### Pôle Marché

| Permission | ADM | SUP | AGC | CHF | CPT | CLI |
| --- | :-: | :-: | :-: | :-: | :-: | :-: |
| `MARCHE_VIEW` | ✔ | ✔ | ✔ | · | ✔ | · |
| `MARCHE_CREATE` | ✔ | ✔ | · | · | · | · |
| `MARCHE_EDIT` | ✔ | ✔ | · | · | · | · |
| `MARCHE_SUBMIT` | ✔ | · | · | · | · | · |
| `MARCHE_COMMANDE_PAYER` | ✔ | ✔ | · | · | ✔ | · |
| `MARCHE_COMMANDE_AFFECTER` | ✔ | ✔ | · | · | · | · |
| `MARCHE_COMMANDE_EXECUTER` | ✔ | ✔ | · | · | · | · |
| `MARCHE_COMMANDE_ANNULER` | ✔ | ✔ | · | · | · | · |

Les quatre habilitations `MARCHE_COMMANDE_*` pilotent la machine à états d'une commande ; elles
sont appliquées par `TransitionCommandeMarcheGuard`, si bien qu'une transition interdite n'est
même pas proposée par l'interface. Voir [`docs/workflow-marche.md`](workflow-marche.md).

⚠️ `MARCHE_COMMANDE_EXECUTER` affiche `·` pour l'agent collecteur parce que la matrice s'évalue
**sans objet**. Face à une commande précise, `PermissionVoter` l'accorde au collecteur qui en est
titulaire — et à lui seul. C'est une règle affinée par sujet (section 4).

`MARCHE_SUBMIT` (dépôt d'un dossier de candidature) date de la lecture « appels d'offres » du pôle
décrite dans le README. Le modèle `CommandeMarche` implémente une autre activité — les courses
au marché pour le compte d'un client. Aucun écran n'utilise `MARCHE_SUBMIT` à ce jour.

### Pôle Prestations

| Permission | ADM | SUP | AGC | CHF | CPT | CLI |
| --- | :-: | :-: | :-: | :-: | :-: | :-: |
| `PRESTATION_VIEW` | ✔ | ✔ | ✔ | · | ✔ | ✔ |
| `PRESTATION_CREATE` | ✔ | ✔ | · | · | · | · |
| `PRESTATION_EDIT` | ✔ | ✔ | · | · | · | · |
| `PRESTATION_CONFIRMER` | ✔ | ✔ | · | · | · | · |
| `PRESTATION_PLANIFIER` | ✔ | ✔ | · | · | · | · |
| `PRESTATION_REALISER` | ✔ | ✔ | · | · | · | · |
| `PRESTATION_FACTURER` | ✔ | · | · | · | ✔ | · |
| `PRESTATION_ANNULER` | ✔ | ✔ | · | · | · | · |
| `COLLECTE_RECORD` | ✔ | · | ✔ | · | · | · |
| `COLLECTE_VALIDATE` | ✔ | ✔ | · | · | · | · |

Les cinq habilitations `PRESTATION_CONFIRMER` … `PRESTATION_ANNULER` pilotent la machine à états
d'une prestation, appliquées par `TransitionPrestationGuard`. La facturation revient à la
comptabilité, et non à l'encadrement : c'est la même séparation des tâches que pour
`FACTURE_VALIDATE`.

⚠️ `PRESTATION_REALISER` affiche `·` pour l'agent collecteur parce que la matrice s'évalue **sans
objet**. Face à une prestation précise, `PermissionVoter` l'accorde à l'agent qui en est
titulaire — et à lui seul (section 4).

Saisie par l'agent (`COLLECTE_RECORD`), validation par l'encadrement (`COLLECTE_VALIDATE`) :
la séparation est volontaire, un agent ne valide pas sa propre collecte.

### Pôle Location de véhicules

| Permission | ADM | SUP | AGC | CHF | CPT | CLI |
| --- | :-: | :-: | :-: | :-: | :-: | :-: |
| `VEHICULE_VIEW` | ✔ | ✔ | · | ✔ | · | · |
| `VEHICULE_MANAGE` | ✔ | ✔ | · | · | · | · |
| `RESERVATION_VIEW` | ✔ | ✔ | · | ✔ | ✔ | ✔ |
| `RESERVATION_CREATE` | ✔ | ✔ | · | · | · | ✔ |
| `RESERVATION_VALIDATE` | ✔ | ✔ | · | · | · | · |
| `COURSE_UPDATE_STATUS` | ✔ | · | · | ✔ | · | · |

Un client peut demander une réservation (`RESERVATION_CREATE`) mais ne peut pas la confirmer :
la validation reste à l'agence.

Le départ et le retour du véhicule relèvent du chauffeur (`COURSE_UPDATE_STATUS`), mais
`TransitionReservationGuard` les accepte **aussi** de la part de qui détient
`RESERVATION_VALIDATE` : sans cela, une location *sans chauffeur* — véhicule confié au client —
n'aurait personne pour marquer la sortie du véhicule. C'est la seule transition du projet adossée
à deux habilitations ; voir [`docs/reservation-vehicule.md`](reservation-vehicule.md).

### Facturation et comptabilité

| Permission | ADM | SUP | AGC | CHF | CPT | CLI |
| --- | :-: | :-: | :-: | :-: | :-: | :-: |
| `DEVIS_CREATE` | ✔ | ✔ | · | · | ✔ | · |
| `FACTURE_VIEW` | ✔ | ✔ | · | · | ✔ | ✔ |
| `FACTURE_CREATE` | ✔ | · | · | · | ✔ | · |
| `FACTURE_VALIDATE` | ✔ | · | · | · | ✔ | · |
| `PAIEMENT_RECORD` | ✔ | · | · | · | ✔ | · |
| `RAPPORT_FINANCIER_VIEW` | ✔ | · | · | · | ✔ | · |

Le **devis** est un acte commercial : il engage une proposition de prix, se refait autant de fois
qu'il le faut, et relève de qui négocie le dossier — d'où `DEVIS_CREATE` ouvert au superviseur.
La **facture** est un acte comptable : elle constate une créance, consomme un numéro de série qui
ne sera jamais réattribué, et reste au comptable. Voir [`docs/documents.md`](documents.md).

### Tarification

| Permission | ADM | SUP | AGC | CHF | CPT | CLI |
| --- | :-: | :-: | :-: | :-: | :-: | :-: |
| `TARIF_VIEW` | ✔ | · | · | · | · | · |
| `TARIF_MANAGE` | ✔ | · | · | · | · | · |

La grille tarifaire (`/admin/tarifs`) engage l'entreprise sur les trois pôles à la fois :
consultation comme modification restent à l'administration. Les deux permissions sont distinctes
pour permettre, le jour venu, d'ouvrir la seule consultation au comptable ou au superviseur sans
leur donner la main sur les prix. Voir [`docs/tarification.md`](tarification.md).

### Paramétrage et supervision

| Permission | ADM | SUP | AGC | CHF | CPT | CLI |
| --- | :-: | :-: | :-: | :-: | :-: | :-: |
| `PARAMETRES_MANAGE` | ✔ | · | · | · | · | · |
| `AUDIT_LOG_VIEW` | ✔ | · | · | · | · | · |
| `TABLEAU_BORD_VIEW` | ✔ | ✔ | · | · | · | · |

Le **tableau de bord de pilotage** (`/admin/pilotage`) réunit le chiffre d'affaires des trois pôles
et l'activité **nominative** des agents : c'est une vue d'encadrement, pas un écran de travail. Le
comptable dispose de `RAPPORT_FINANCIER_VIEW` pour ses propres états ; il n'a pas à connaître le
rendement de chaque collecteur. Voir [`docs/tableau-de-bord.md`](tableau-de-bord.md).

`AUDIT_LOG_VIEW` ouvre le journal d'audit (`/admin/journal`), qui trace l'activité de tous les
collaborateurs. Sa consultation reste volontairement réservée à l'administration — y compris
vis-à-vis du superviseur, dont les propres actions y figurent.
Voir [`docs/audit.md`](audit.md).

---

## 4. Règles affinées par sujet

Certaines décisions ne dépendent pas seulement du rôle, mais aussi de **l'objet visé**. Elles
sont appliquées par `PermissionVoter::affiner()`, par-dessus la matrice :

| Permission | Sujet | Règle |
|---|---|---|
| `USER_EDIT` | l'utilisateur courant | **Élargit** : chacun peut modifier sa propre fiche, même sans habilitation sur les comptes. |
| `USER_TOGGLE_ACTIVE` | l'utilisateur courant | **Restreint** : personne ne peut se désactiver soi-même, y compris un administrateur — cela permettrait au dernier administrateur de se verrouiller hors de l'application. |
| `MARCHE_COMMANDE_EXECUTER` | une `CommandeMarche` | **Élargit** : le collecteur affecté à la commande peut l'exécuter et y saisir des dépenses. Sans commande en sujet, ou sur la commande d'un collègue, il n'obtient rien. |
| `PRESTATION_REALISER` | une `Prestation` | **Élargit** : l'agent affecté à la prestation peut la réaliser et y déposer les livrables. Sans prestation en sujet, ou sur celle d'un collègue, il n'obtient rien. |

Ces règles s'invoquent en passant le sujet en second argument :

```php
$this->denyAccessUnlessGranted(Permission::USER_TOGGLE_ACTIVE, $compteCible);
```

```twig
{% if is_granted('USER_EDIT', compte) %}<a href="…">Modifier</a>{% endif %}
```

### Toutes les autres règles

Deux garde-fous s'appliquent avant toute évaluation de la matrice :

- un **visiteur anonyme** n'obtient aucune permission ;
- un **compte désactivé** (`actif = false`) n'obtient aucune permission, même si son jeton de
  session existe encore.

---

## 5. Portée des données (à traiter au niveau des requêtes)

⚠️ **Une permission autorise une *fonctionnalité*, pas un *périmètre de données*.**

`FACTURE_VIEW` accordé à `ROLE_CLIENT` signifie « un client peut consulter des factures », et non
« un client peut consulter toutes les factures ». Le filtrage sur les données appartenant à
l'utilisateur relève des repositories, et **reste à implémenter** au fur et à mesure que les
entités métier seront créées :

| Rôle | Filtrage attendu |
|---|---|
| `ROLE_CLIENT` | ses propres prestations, réservations et factures uniquement |
| `ROLE_CHAUFFEUR` | les courses qui lui sont affectées uniquement |
| `ROLE_AGENT_COLLECTEUR` | les collectes de sa tournée uniquement |

Lorsque ces entités existeront, deux compléments seront nécessaires : une méthode de repository
qui restreint la requête, et — si l'accès à un objet précis doit être contrôlé — une branche
supplémentaire dans `PermissionVoter::affiner()` recevant l'objet en sujet.

---

## 6. Ajouter une permission

1. Déclarer la constante dans `App\Security\Permission`, dans la section correspondante.
2. L'ajouter à `Permission::matrix()` avec les rôles qui l'accordent.
   Ne pas y citer `ROLE_ADMIN`, sauf s'il en est le seul détenteur : l'administrateur obtient
   tout par construction.
3. Ajouter la ligne dans la table de la section 3 de ce document.
4. Lancer `php bin/phpunit tests/Security/PermissionVoterTest.php` : le test échoue tant que
   le code et le document divergent.

L'utiliser ensuite dans le code :

```php
#[IsGranted(Permission::FACTURE_CREATE)]
public function nouvelleFacture(): Response { … }
```

```twig
{% if is_granted('FACTURE_CREATE') %}
    <a href="{{ path('app_admin_facture_new') }}">Nouvelle facture</a>
{% endif %}
```

```yaml
# config/packages/security.yaml
access_control:
    - { path: ^/admin/comptabilite, roles: RAPPORT_FINANCIER_VIEW }
```

---

## 7. Attribuer un rôle à un compte

Le compte administrateur initial se crée en ligne de commande :

```bash
php bin/console app:create-admin
```

Les autres comptes sont créés depuis le back office par un administrateur
(`USER_CREATE`). En attendant l'écran de gestion des comptes, un rôle peut être positionné
directement en base :

```sql
UPDATE `user` SET roles = '["ROLE_COMPTABLE"]' WHERE email = 'prenom.nom@metho-services.fr';
```

Un compte peut cumuler plusieurs rôles (`["ROLE_CHAUFFEUR","ROLE_AGENT_COLLECTEUR"]`) : les
permissions obtenues sont alors l'union de celles de chaque rôle.
