# Réservation de véhicule — workflow et disponibilité

Le pôle Location repose sur deux pièces : la **machine à états** qui conduit une réservation de la
demande au retour du véhicule, et le **vérificateur de disponibilité** qui interdit qu'un même
véhicule soit engagé deux fois sur la même période. Les mécanismes communs aux trois pôles —
marking store, guard, journalisation — sont décrits dans
[`docs/workflow-marche.md`](workflow-marche.md) ; ce document ne détaille que ce qui est propre aux
réservations.

| Élément | Emplacement |
|---|---|
| Définition des transitions | [`config/packages/workflow.yaml`](../config/packages/workflow.yaml) (clé `reservation`) |
| Habilitations et règles de blocage | [`src/Security/TransitionReservationGuard.php`](../src/Security/TransitionReservationGuard.php) |
| Disponibilité et conflits (véhicule **et** chauffeur) | [`src/Service/VerificateurDisponibilite.php`](../src/Service/VerificateurDisponibilite.php) |
| Définition du chevauchement | [`src/Entity/Periode.php`](../src/Entity/Periode.php) |
| Caution | [`src/Entity/Caution.php`](../src/Entity/Caution.php) |
| Grille du calendrier | [`src/Service/CalendrierParc.php`](../src/Service/CalendrierParc.php) |
| Écrans | `/admin/reservations` — permission `RESERVATION_VIEW` |

---

## 1. Le déroulé

```mermaid
graph LR
    DEMANDE -- confirmer --> CONFIRMEE
    CONFIRMEE -- demarrer --> EN_COURS
    EN_COURS -- terminer --> TERMINEE
    DEMANDE -- annuler --> ANNULEE
    EN_COURS -- annuler --> ANNULEE
```

*(l'annulation est ouverte depuis les trois statuts non finaux ; deux sont représentés)*

| Transition | Habilitation | Qui, en pratique |
|---|---|---|
| `confirmer` | `RESERVATION_VALIDATE` | superviseur |
| `demarrer` | `COURSE_UPDATE_STATUS` **ou** `RESERVATION_VALIDATE` | le chauffeur, ou l'encadrement |
| `terminer` | `COURSE_UPDATE_STATUS` **ou** `RESERVATION_VALIDATE` | le chauffeur, ou l'encadrement |
| `annuler` | `RESERVATION_VALIDATE` | superviseur |

Le départ et le retour relèvent du chauffeur, mais l'encadrement peut les saisir à sa place : sans
cela, une **location sans chauffeur** — véhicule confié au client — n'aurait personne pour marquer
la sortie du véhicule. C'est la seule transition du projet adossée à deux habilitations, et la
raison en est là.

Un client peut demander une réservation (`RESERVATION_CREATE`) mais ne peut pas la confirmer : la
validation reste à l'agence. Voir [`docs/permissions.md`](permissions.md).

---

## 2. Deux niveaux d'occupation

C'est le point de conception central du pôle : **toutes les réservations n'immobilisent pas le
véhicule.**

| Statut | Immobilise le véhicule ? | Conséquence |
|---|---|---|
| `DEMANDE` | non | Plusieurs clients peuvent solliciter le même véhicule aux mêmes dates. |
| `CONFIRMEE` | **oui** | Aucune autre réservation ne peut être confirmée sur la période. |
| `EN_COURS` | **oui** | Le véhicule est sorti. |
| `TERMINEE` | non | Le créneau est libéré. |
| `ANNULEE` | non | N'a jamais occupé le véhicule. |

Deux demandes concurrentes ne sont donc pas une anomalie : c'est la situation normale d'une agence
qui reçoit plusieurs sollicitations. **C'est la confirmation qui tranche**, et elle élimine les
autres. Le back office le signale à la saisie (« 2 autres demandes visent ce véhicule sur la même
période ») plutôt que de refuser.

En revanche, confirmer une réservation dont le créneau est déjà pris est **impossible** : le guard
interroge le vérificateur de disponibilité et bloque la transition. Le bouton « Confirmer la
réservation » disparaît alors de la vue de suivi, et forcer la requête donne le motif exact — quel
véhicule, quelle période, quel client.

---

## 3. Ce qu'est un chevauchement

La définition tient en une ligne, dans [`src/Entity/Periode.php`](../src/Entity/Periode.php) :
l'intervalle est **semi-ouvert**, `[début, fin[`.

```
Réservation A : 10 h ──────────────► 14 h
Réservation B :                      14 h ──────────► 18 h   → aucun conflit
Réservation C :              13 h ──────────► 16 h           → conflit avec A
```

Une location qui s'achève à 14 h libère le véhicule à 14 h : deux locations peuvent s'enchaîner le
même jour sans qu'un conflit fictif soit déclaré. La condition SQL de
`ReservationRepository::findChevauchant()` transcrit exactement ce prédicat
(`debut < :fin AND fin > :debut`) — **toute évolution de l'un doit se répercuter sur l'autre**.

Un véhicule **en maintenance** est en outre écarté quelles que soient les dates : il est immobilisé
sans date de retour connue. L'état « loué », lui, ne dit rien de l'avenir — ce sont les
réservations, et elles seules, qui décrivent les périodes occupées.

---

## 4. Où la disponibilité est vérifiée

Trois fois, volontairement :

1. **à la saisie** (`ReservationController::new()` et `edit()`) — inutile d'enregistrer une demande
   que le créneau condamne déjà ; le refus est immédiat et explicite ;
2. **à la confirmation** (guard) — c'est le moment où le véhicule est réellement engagé, et le seul
   contrôle qui fasse autorité : entre la saisie et la confirmation, une autre réservation a pu
   être confirmée ;
3. **au départ** (guard) — les dates ont pu être déplacées entre-temps.

Aucun contrôleur ne décide seul qu'un véhicule est libre : tout passe par
`VerificateurDisponibilite`. Une réservation en cours de modification **s'exclut elle-même** du
contrôle, faute de quoi elle entrerait en conflit avec sa propre période.

---

## 5. L'état du véhicule suit la réservation

`EtatVehicule` décrit **où se trouve le véhicule aujourd'hui** ; la réservation décrit **une
période**. Les deux sont tenus cohérents par le contrôleur au moment des transitions :

| Transition | Effet sur le véhicule |
|---|---|
| `demarrer` | passe à `LOUE` |
| `terminer` | revient à `DISPONIBLE` |
| `annuler` depuis `EN_COURS` | revient à `DISPONIBLE` |
| `annuler` depuis `DEMANDE` ou `CONFIRMEE` | **aucun effet** — le véhicule n'était pas sorti |

Un véhicule en maintenance n'est jamais ramené à « disponible » par une réservation : son
immobilisation relève de l'atelier, pas de la location.

---

## 6. L'affectation d'un chauffeur

Une location « avec chauffeur » se prend souvent **sans savoir encore qui conduira** : le chauffeur
s'affecte depuis la fiche de la réservation, et se remplace jusqu'au départ du véhicule.

La règle est la même que pour le parc : **nul ne conduit deux véhicules à la fois.** Le
vérificateur applique au chauffeur exactement le prédicat de chevauchement qu'il applique au
véhicule, sur les mêmes statuts fermes — plusieurs demandes peuvent viser le même chauffeur, la
confirmation tranche. Deux courses jointives (rendue à 12 h, repartie à 12 h) ne sont pas un
conflit.

S'y ajoutent trois refus tenant au chauffeur lui-même :

| Situation | Réponse |
|---|---|
| L'agent n'est pas de type `CHAUFFEUR` | refusé — « n'est pas un chauffeur » |
| Disponibilité déclarée ≠ *disponible* (congé, indisponible) | refusé — l'état général de la fiche agent prime |
| Compte utilisateur désactivé | refusé — `Agent::estAffectable()` |

Le formulaire d'affectation **ne propose que les chauffeurs réellement libres sur la période** :
la liste est construite par `VerificateurDisponibilite::chauffeursDisponibles()` et passée au
`FormType`, plutôt qu'assemblée par une requête qui ignorerait les dates. Le contrôle est refait à
la soumission — la liste affichée a pu vieillir — et le chauffeur déjà affecté reste dans la liste,
faute de quoi le champ ne pourrait pas afficher sa propre valeur.

Le chauffeur est en outre vérifié **à la saisie** de la réservation et **au départ** du véhicule,
où le guard refuse de laisser partir une location avec chauffeur sans conducteur désigné. Le
retrait d'un chauffeur est fermé pendant la course : le véhicule roule avec quelqu'un.

> Les affectations sur des *prestations* (pôle Prestations) ne sont pas confrontées à celles des
> locations : un agent peut donc être planifié sur les deux. Les deux pôles restent aujourd'hui
> indépendants ; le jour où cela poserait problème, la vérification aurait sa place ici.

---

## 7. Le contrat de location

`/admin/reservations/{id}/contrat` produit un contrat prêt à imprimer et à signer : parties,
véhicule, durée, conduite, prix, caution et blocs de signature.

Trois choix de conception :

- **Il n'est pas stocké.** C'est la restitution en clair des données de la réservation à l'instant
  où on l'édite. Le rééditer après une correction donne un contrat à jour, sans version fantôme
  qui traînerait en base.
- **Son numéro est dérivé**, non tiré d'un compteur : `CL-<année de la demande>-<identifiant sur
  5 chiffres>`. Il est donc stable, unique, et ne demande aucune table de séquence.
- **Il n'est éditable qu'à partir de la confirmation.** Une simple demande n'engage personne, et
  une réservation annulée n'a plus de contrat.

La mise en page est du HTML imprimable — pas de dépendance PDF ajoutée au projet. `@media print`
masque l'interface du back office ; le navigateur produit le PDF si besoin.

---

## 8. Tarif et caution

Le tarif est figé à l'enregistrement via [`MontantFige`](../src/Entity/MontantFige.php), comme
partout ailleurs (voir [`docs/tarification.md`](tarification.md)). La location introduit un cas
propre : une formule de type **`PAR_JOUR`** porte un prix journalier, que
`Tarificateur::figerPourJours()` multiplie par la durée. C'est la seule multiplication de
l'application, et elle est dans le service qui fait autorité sur les montants — nulle part ailleurs.

La durée retenue est le **nombre de jours entamés, plancher à 1** (`Periode::nombreDeJours()`) :
une location de trois heures se facture une journée.

La **caution** est portée par la réservation mais n'est pas un revenu : c'est une somme consignée
puis rendue au retour du véhicule. Elle n'est additionnée au tarif nulle part, exactement comme le
budget confié d'une commande Marché n'est jamais mêlé aux frais de service.

### Le cycle de la caution

[`Caution`](../src/Entity/Caution.php) est un objet-valeur immuable — comme `MontantFige` et
`Periode` — portant le montant, le statut, la part retenue, le motif et la date de règlement.
L'immuabilité est ce qui garantit qu'une caution ne peut pas être « à moitié modifiée » : montant
changé sans statut, retenue sans motif.

```mermaid
graph LR
    CONSIGNEE -- restituer --> RESTITUEE
    CONSIGNEE -- retenir --> RETENUE
```

| Statut | Ce que détient l'agence |
|---|---|
| *(aucun)* | Pas de caution demandée. |
| `CONSIGNEE` | La somme est détenue mais reste due au client. |
| `RESTITUEE` | Rendue en totalité. |
| `RETENUE` | Tout ou partie conservée, **motif obligatoire**. |

Trois règles encadrent le règlement :

1. **Il n'a lieu qu'une fois la location close** — statut `TERMINEE` ou `ANNULEE`. Tant que le
   véhicule est dehors, rien ne dit encore ce qu'il adviendra de la somme.
2. **Il ne se rejoue pas.** Une caution réglée est réglée ; le mouvement est journalisé (l'entité
   est `Auditable`), le comptable en a la trace.
3. **Le compte est toujours juste** : `retenu + rendu = consigné`. Une retenue partielle laisse le
   solde à restituer ; une retenue supérieure à la caution est ramenée au montant consigné.

Modifier le montant d'une caution la remet à l'état consigné — changer la somme d'une caution déjà
réglée n'aurait pas de sens.

Le règlement demande `RESERVATION_VALIDATE` : la caution se rend au comptoir, au moment où l'on
clôt la location. Une caution retenue est une **indemnité**, pas un chiffre d'affaires de location ;
les deux ne sont additionnés nulle part.

---

## 9. Le calendrier du parc

`/admin/reservations/calendrier` présente une ligne par véhicule et une colonne par journée, sur
une fenêtre de 7 à 60 jours. La grille est construite par
[`CalendrierParc`](../src/Service/CalendrierParc.php), service sans dépendance qui ne lit que les
véhicules et les réservations qu'on lui passe : il est donc testable sans base.

Lorsque plusieurs réservations couvrent la même journée — le cas de demandes concurrentes —, **la
plus engageante l'emporte** à l'affichage : une location en cours prime sur une confirmation, qui
prime sur une demande. Une case ne présente donc jamais comme libre un véhicule qui est sorti.
