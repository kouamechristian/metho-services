# Règlements clients — paiements et suivi des soldes

Un règlement est un mouvement d'argent reçu d'un client, quel que soit le pôle concerné. Le sujet
tient en deux pièces : l'entité [`Paiement`](../src/Entity/Paiement.php), qui enregistre le
mouvement, et [`SuiviReglements`](../src/Service/SuiviReglements.php), qui répond à la seule
question qui compte au comptoir — **combien reste-t-il à payer ?**

| Élément | Emplacement |
|---|---|
| Entité | [`src/Entity/Paiement.php`](../src/Entity/Paiement.php) |
| Dossiers réglables | [`src/Entity/Reglable.php`](../src/Entity/Reglable.php) |
| Suivi des soldes | [`src/Service/SuiviReglements.php`](../src/Service/SuiviReglements.php) |
| Résultats | [`BilanReglement`](../src/Service/BilanReglement.php), [`BilanClient`](../src/Service/BilanClient.php) |
| Requêtes | [`src/Repository/PaiementRepository.php`](../src/Repository/PaiementRepository.php) |

---

## 1. Les deux règles

Tout le reste en découle.

### Règle 1 — seul un règlement CONFIRMÉ compte comme payé

Un paiement mobile saisi mais non confirmé par l'opérateur **ne réduit aucun solde**. Il est
annoncé à part (`totalEnAttente`), et `soldeSiConfirmations()` dit ce que deviendrait le solde s'il
aboutissait — sans jamais se substituer au solde réel. Un règlement échoué n'a jamais existé pour
la caisse.

Faute de cette règle, l'agence tiendrait pour payé de l'argent qu'elle n'a pas reçu.

### Règle 2 — ce qui est dû n'est pas ce qui est gagné

Deux sommes sont dues au comptoir sans appartenir à l'agence :

- le **budget confié** d'une commande Marché, qui revient au client en achats et en monnaie ;
- la **caution** d'une location, consignée puis rendue.

Elles sont comptées dans `totalDu` — la caisse les attend bel et bien — et isolées dans
`partConsignee`. `partRevenu()` donne le reste. **Aucune méthode ne présente le total dû comme un
chiffre d'affaires**, prolongement direct de la règle du pôle Marché
(voir [`docs/finance-marche.md`](finance-marche.md)).

---

## 2. Le rattachement polymorphe

Un paiement se rapporte à **un dossier et un seul** : commande Marché, prestation ou réservation.

La forme habituelle du polymorphisme — un couple `(type, identifiant)` — a été écartée : elle prive
la base de toute intégrité référentielle, et rien n'empêcherait alors un règlement de pointer vers
une commande supprimée. L'entité porte donc **trois clés étrangères nullables**, dont une seule est
renseignée.

| | Colonnes | Intégrité | Requête « payé pour ce dossier » |
|---|---|---|---|
| Couple (type, id) | 2 | aucune | un `WHERE` sur deux colonnes |
| **Trois FK nullables** | 3 | **garantie par la base** | un `WHERE` sur la bonne colonne |
| Héritage Doctrine | — | garantie | trois tables, jointures partout |

Le coût est une colonne vide de plus par ligne. Le gain : la base refuse elle-même un rattachement
fantôme, et le `ON DELETE RESTRICT` empêche de supprimer un dossier qui porte des règlements —
l'historique de caisse reste lisible.

**Les appelants n'en voient rien.** `Paiement::getReglable()` rend le dossier, quel qu'il soit,
derrière l'interface `Reglable` ; `rattacherA()` détache l'ancien en attachant le nouveau, si bien
que la règle « un et un seul » tient par construction, et pas seulement à la validation — laquelle
refuse tout de même le paiement orphelin et le paiement à deux dossiers, ceinture et bretelles.

`Reglable` ne porte **aucune méthode de montant**. Ce qu'un client doit ne se lit pas sur le
dossier : cela se calcule, et le calcul appartient aux services qui font autorité. Y poser un
`getMontantDu()` remettrait de l'arithmétique financière dans les entités, ce que le projet
s'interdit.

---

## 3. Ce que vaut chaque dossier

| Dossier | Total dû | Part consignée |
|---|---|---|
| `CommandeMarche` | budget confié + frais de service | le budget confié |
| `Prestation` | tarif figé au devis | néant — le tarif est acquis |
| `Reservation` | tarif figé + caution non encore réglée | la caution |

Pour le pôle Marché, le suivi **ne calcule rien lui-même** : il appelle
`MarcheFinanceService::montantAEncaisser()`. Il n'existe donc qu'un seul endroit au monde où budget
et frais s'additionnent, et son docblock porte la justification. Cette méthode regarde en avant —
ce que la caisse attend avant le départ du collecteur — là où `coutTotalPourClient()` regarde en
arrière, dépenses réelles à l'appui.

Une caution **déjà réglée** (restituée ou retenue) n'est plus à encaisser : le mouvement a eu lieu,
elle sort du dû.

---

## 4. Espèces et monnaie électronique

| Moyen | Référence de transaction | Statut à la saisie |
|---|---|---|
| Espèces | sans objet — le reçu papier en tient lieu | **CONFIRME** : l'argent est en caisse |
| Wave, Orange Money, MTN MoMo | **obligatoire** | EN_ATTENTE, jusqu'à confirmation |

La distinction n'est pas cosmétique. Une transaction mobile laisse une trace chez l'opérateur : sans
sa référence, le règlement est invérifiable et ne peut pas être rapproché du relevé. La validation
la refuse donc absente, et un index unique sur `(moyen, référence)` interdit d'encaisser deux fois
la même transaction — MySQL n'appliquant pas l'unicité aux valeurs `NULL`, les espèces ne sont pas
concernées.

Un statut est **définitif** une fois confirmé ou échoué : corriger une erreur passe par un nouveau
mouvement, jamais par la réécriture du précédent. L'entité est `Auditable` : chaque changement est
journalisé (voir [`docs/audit.md`](audit.md)).

---

## 5. Lire un solde

```php
$bilan = $suivi->bilan($commande);

$bilan->totalDu;              // 27 000 — budget 25 000 + frais 2 000
$bilan->totalPaye;            // 10 000 — confirmés seulement
$bilan->soldeRestant();       // 17 000
$bilan->partConsignee;        // 25 000 — l'argent du client
$bilan->partRevenu();         //  2 000 — la part de l'agence
$bilan->tauxDeReglement();    // 37 %
```

Deux bornes valent d'être notées : `soldeRestant()` ne descend jamais sous zéro — un trop-perçu est
décrit par `tropPercu()`, un solde négatif sur un relevé client n'aurait aucun sens — et
`tauxDeReglement()` est plafonné à 100.

Côté client, `bilanClient()` agrège les trois pôles **en conservant le détail dossier par
dossier** : un solde global de 150 000 FCFA ne dit pas s'il vient d'une commande impayée ou de
trois locations partiellement réglées, et c'est cette seconde information qui sert à relancer.
`dossiersNonSoldes()` et `dossiersImpayes()` donnent les deux listes.

---

## 6. Ce qui n'est pas encore fait

Aucun écran de back office n'accompagne pour l'instant cette mécanique : l'entité, le dépôt et le
service existent et sont testés, mais rien ne permet encore de **saisir** un règlement depuis
l'interface. Le jour venu, l'encaissement relèvera de `PAIEMENT_RECORD` et la consultation de
`FACTURE_VIEW` (voir [`docs/permissions.md`](permissions.md)) ; les deux habilitations existent
déjà dans la matrice.
