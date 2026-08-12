# Tarification

Tous les montants facturés par Metho Services proviennent de la base de données et se
paramètrent depuis le back office. **Aucun prix n'est écrit en dur dans le code**, et
l'application ne se rabat jamais sur une valeur par défaut : un paramétrage incomplet lève une
exception plutôt que de produire un montant inventé.

| Élément | Emplacement |
|---|---|
| Formule tarifaire | [`src/Entity/Formule.php`](../src/Entity/Formule.php) |
| Palier | [`src/Entity/PalierTarifaire.php`](../src/Entity/PalierTarifaire.php) |
| Historique des prix | [`src/Entity/TarifHistorique.php`](../src/Entity/TarifHistorique.php) |
| Montant figé sur une commande | [`src/Entity/MontantFige.php`](../src/Entity/MontantFige.php) |
| Calcul des montants | [`src/Service/Tarificateur.php`](../src/Service/Tarificateur.php) |
| Historisation automatique | [`src/EventSubscriber/TarifHistoriqueSubscriber.php`](../src/EventSubscriber/TarifHistoriqueSubscriber.php) |
| Back office | `/admin/tarifs` — permissions `TARIF_VIEW` / `TARIF_MANAGE` (administrateur) |

Les montants sont des **entiers en FCFA**. Le franc CFA n'ayant pas de subdivision en usage,
aucun flottant n'intervient dans les calculs : pas d'arrondi parasite.

---

## 1. Formules et paliers

Une **formule** porte un libellé, un pôle (Marché, Prestations, Location), un type de tarif, un
montant de base et un indicateur d'activité.

| Type de tarif | Sens | Paliers |
|---|---|:-:|
| `FORFAIT` | Montant unique | — |
| `PAR_DUREE` | Dépend d'une durée | ✔ |
| `PAR_JOUR` | Montant × nombre de jours | — |
| `PAR_OPTION` | Dépend de l'option retenue | ✔ |

Un **palier** est un montant associé à une tranche. Exemple d'une prestation audiovisuelle :

| Libellé | Bornes (secondes) | Montant |
|---|---|---|
| 1 min | 0 → 60 | 12 000 FCFA |
| 1 min 30 | 61 → 90 | 17 000 FCFA |
| 3 min | 91 → 180 | 30 000 FCFA |

**Règle de priorité : le palier retenu prime sur le montant de base.** Le montant de base sert
de repli lorsqu'aucun palier ne couvre la valeur mesurée. Un palier sans bornes n'entre jamais
dans la sélection automatique — il se choisit explicitement.

Deux paliers actifs dont les bornes se chevauchent sont refusés à la validation : la sélection
automatique serait sinon ambiguë, le premier trouvé l'emportant silencieusement.

---

## 2. Calculer un montant

Le service `Tarificateur` est le point d'entrée unique. Il n'a aucune dépendance et se contente
de lire les entités qu'on lui passe.

```php
// Montant de base
$tarificateur->montantActuel($formule);                 // 15 000

// Palier choisi explicitement
$tarificateur->montantActuel($formule, $palier);        // 17 000

// Palier déduit d'une durée de 75 secondes
$tarificateur->montantPourValeur($formule, 75);         // 17 000

// Durée hors de tout palier : repli sur le montant de base
$tarificateur->montantPourValeur($formule, 600);        // 15 000
```

Chacun de ces appels lève `TarifNonConfigureException` si le montant demandé n'est pas
paramétré, si le palier n'appartient pas à la formule, ou si l'un des deux est désactivé.

---

## 3. Historisation : deux mécanismes complémentaires

L'exigence « une commande déjà passée conserve son montant d'origine » est tenue par deux
dispositifs distincts, qui ne répondent pas à la même question.

### a) `TarifHistorique` — « quel prix pratiquions-nous le 12 mars ? »

Chaque montant occupe une ligne bornée par `dateDebut` / `dateFin`. La ligne dont `dateFin` est
`NULL` porte le prix en vigueur. Les périodes sont ouvertes et closes **automatiquement** par
`TarifHistoriqueSubscriber` : la création d'une formule ou d'un palier ouvre une période, tout
changement de montant clôt la période courante et en ouvre une nouvelle. Une modification qui ne
touche pas au montant — libellé, description, bornes, activation — ne crée aucune ligne.

```php
$historiques->montantALaDate($formule, null, new \DateTimeImmutable('2026-03-12'));
```

L'historique complet d'une formule est consultable sur sa fiche dans le back office.

### b) `MontantFige` — le montant réellement porté par la commande

C'est ce dispositif qui **garantit** l'exigence. Au moment où un tarif est appliqué, la valeur
est **recopiée** dans la commande ; elle n'est jamais relue depuis la formule.

```php
$tarif = $tarificateur->figer($formule, $palier);
// ou, à partir d'une durée mesurée :
$tarif = $tarificateur->figerPourValeur($formule, 75);

$commande->setTarif($tarif);
```

Le libellé est recopié lui aussi : une facture rééditée deux ans plus tard reste lisible même si
la formule a été renommée entre-temps. Les identifiants de formule et de palier sont conservés à
titre indicatif, sous forme de simples entiers et non de relations — la commande ne doit pas
dépendre de l'existence future de la formule.

Premier utilisateur en place : `CommandeMarche` embarque ses frais de service ainsi.

```php
#[ORM\Embedded(class: MontantFige::class, columnPrefix: 'frais_')]
private MontantFige $fraisService;
```

Les colonnes `frais_montant`, `frais_libelle`, `frais_formule_id`, `frais_palier_id` et
`frais_date_application` de `commande_marche` en découlent. Le comportement est vérifié : après
passage de la formule de 2 000 à 3 500 FCFA, une commande antérieure relue depuis la base porte
toujours 2 000 FCFA.

> Les futures entités facturables (prestations, locations) doivent suivre le même schéma. Une
> commande qui relirait `$formule->getMontant()` au moment d'éditer sa facture perdrait la
> garantie.

---

## 4. Suppression : préférer la désactivation

Une formule ou un palier **désactivé** reste en base et demeure lisible dans l'historique, mais
ne peut plus être appliqué : `figer()` refuse une formule inactive.

La suppression définitive existe dans le back office (avec confirmation) et emporte l'historique
des prix associé, par cascade. Elle est destinée à corriger une formule créée par erreur. Pour
une formule qui a déjà servi, **désactivez-la**.

Lorsque l'entité `Commande` existera, la suppression devra en outre être refusée dès qu'une
commande référence la formule. Les commandes déjà passées, elles, ne seront pas affectées :
leur montant est figé.

---

## 5. Limites connues

- **Le DQL et le SQL direct échappent à l'historisation.** Un `UPDATE formule SET montant = …`
  ne déclenche aucun événement Doctrine : aucune période ne serait ouverte. Les montants doivent
  être modifiés via l'`EntityManager`, donc via le back office.
- **Précision à la seconde.** Les bornes de période sont des `DATETIME` sans fraction. Deux
  changements de prix dans la même seconde produiraient une période de durée nulle — situation
  hors d'atteinte par l'interface.
- **Les formules et les paliers sont journalisés** dans le journal d'audit
  (voir [`docs/audit.md`](audit.md)) : chaque changement de prix y figure avec son auteur.
