# Logique financière du pôle Marché

## La règle

Deux sommes circulent dans une commande Marché. **Elles ne se mélangent jamais.**

| | Nature | Appartient à | Entre au chiffre d'affaires ? |
|---|---|---|---|
| **Budget confié** | Fonds détenus pour le compte du client | au client | **jamais** |
| **Frais de service** | Rémunération de l'agence | à l'agence | **oui, et seuls** |

Le budget confié est un **passif** : l'agence le doit intégralement au client, sous forme
d'achats et de monnaie rendue. Il ne devient pas un revenu lorsqu'il est dépensé, ni lorsque la
commande est livrée, ni à aucun autre moment. Le confondre avec un produit gonflerait le chiffre
d'affaires de sommes qui ne nous appartiennent pas.

Sur le jeu d'essai de vérification : 890 000 FCFA de budgets confiés, **6 000 FCFA** de chiffre
d'affaires.

---

## Où vit le calcul

Toute l'arithmétique est dans [`src/Service/MarcheFinanceService.php`](../src/Service/MarcheFinanceService.php).
`CommandeMarche` porte les données, le service porte les calculs — il n'existe volontairement
**aucune** méthode de montant sur l'entité, afin qu'il n'y ait qu'une seule source de vérité.

```php
$bilan = $finance->bilan($commande);

$bilan->fondsClient();     // argent du client
$bilan->revenuAgence();    // argent de l'agence
```

[`BilanMarche`](../src/Service/BilanMarche.php) expose ces deux natures par des accesseurs
distincts et **n'offre aucune méthode qui les additionne** : la séparation est structurelle, pas
seulement documentaire.

| Méthode | Réponse |
|---|---|
| `totalDepenses()` | somme réellement décaissée |
| `monnaieARendre()` | budget confié − dépenses, **borné à zéro** |
| `depassementBudget()` | dépenses − budget confié, borné à zéro |
| `fraisService()` | frais figés à la commande |
| `revenuDe()` | frais de service, ou 0 si la commande est annulée |
| `chiffreAffaires()` | somme des `revenuDe()` — ne lit aucun budget |
| `fondsClientsDetenus()` | budgets des commandes non finalisées (passif) |
| `coutTotalPourClient()` | dépenses réelles + frais — regard **en arrière**, à la clôture |
| `montantAEncaisser()` | budget confié + frais — regard **en avant**, ce qu'attend la caisse |
| `verifierCoherence()` | lève `IncoherenceFinanciereException` en cas d'écart |

`montantAEncaisser()` est le seul endroit du projet où budget et frais s'additionnent, et c'est
délibéré : c'est une somme à encaisser, jamais un chiffre d'affaires — seule la part « frais »
appartient à l'agence. C'est cette méthode qu'appelle
[`SuiviReglements`](../src/Service/SuiviReglements.php) pour connaître le dû d'une commande, plutôt
que de refaire l'addition chez lui (voir [`docs/reglements.md`](reglements.md)).

---

## L'équilibre des comptes

L'identité attendue dans le cas nominal est :

```
budget confié = total dépenses + monnaie à rendre
```

⚠️ **Elle cesse d'être vraie dès que le budget est dépassé.** Le collecteur a alors avancé de
l'argent, et cette avance doit figurer à l'équation. La forme générale, vérifiée par
`BilanMarche::estEquilibre()` dans tous les cas, est :

```
budget confié + dépassement = total dépenses + monnaie à rendre
```

C'est aussi pourquoi `monnaieARendre()` est bornée à zéro plutôt que de devenir négative : une
« monnaie à rendre de −3 500 FCFA » n'a aucun sens à l'accueil ni sur un reçu. Le dépassement est
une créance sur le client, exposée séparément par `depassementBudget()`.

Les frais de service n'entrent jamais dans cette équation : ils ne transitent pas par le budget.

---

## Contrôle de caisse

Au retour du collecteur, `verifierCoherence()` confronte la somme réellement remise au client à
celle qui était due :

```php
$finance->verifierCoherence($commande, monnaieRendueConstatee: 5000);
// IncoherenceFinanciereException :
// « 5000 FCFA remis au client, 5500 FCFA attendus (écart de -500 FCFA). »
```

Appelée sans second argument, elle se contente de valider l'équilibre interne.

> La somme effectivement remise n'est pas encore stockée : `CommandeMarche` n'a pas de champ
> `monnaieRendue`. Le contrôle s'exerce donc à la volée. Enregistrer la valeur constatée — pour
> pouvoir la rapprocher a posteriori — demanderait un champ supplémentaire et une migration.

---

## La liste par article n'est pas une troisième somme

Depuis [`ArticleCommande`](../src/Entity/ArticleCommande.php), la liste de courses se découpe en
lignes. Le tableau qui en résulte porte deux colonnes de montant, et **une seule est de l'argent**.

| Colonne | D'où elle vient | Ce que c'est |
|---|---|---|
| **Estimé** | `quantité × prixUnitaireEstime`, porté par l'article | une **prévision** de course |
| **Réel** | `article.depense.montant`, **lu au travers** de la dépense rattachée | de l'argent, celui du bilan |

Un article **ne porte aucune somme dépensée**. Il pointe vers la dépense qui l'a soldé ; il n'en
recopie pas le montant. C'est ce qui garantit qu'il n'existe qu'un seul chiffre : celui que
`MarcheFinanceService` compte, à partir des seules dépenses.

Sans cette règle, le tableau afficherait un total que le bilan pourrait contredire, et personne ne
saurait lequel croire.

Trois conséquences, toutes vérifiées par des tests :

- **Ajouter, retirer ou déclarer introuvable un article ne change rien au bilan.** Un article n'est
  pas une dépense (`ArticlesCommandeTest::testLeBilanNeBougePasQuandLaListeChange`).
- **« Acheté » se gagne en enregistrant une dépense**, jamais en cochant une case : le statut suit
  le rattachement (`ArticleCommande::setDepense()`). Aucun écran ne permet de déclarer un article
  payé sans qu'un franc soit sorti.
- **Supprimer une dépense délie l'article sans l'emporter** : la ligne de courses reste, à acheter
  de nouveau. Le déliage est fait explicitement par le contrôleur, et non laissé au
  `ON DELETE SET NULL` de la base — celui-ci n'est appliqué que si le moteur fait respecter les
  clés étrangères, ce que SQLite ne fait pas par défaut, et il laisserait de toute façon l'ORM avec
  un article pointant vers une dépense disparue.

L'estimation totale d'une commande est calculée par
`ArticleCommandeRepository::estimationPourCommande()`, jamais par `MarcheFinanceService` : la
séparation est dans les classes, pas seulement dans les intentions. Les articles déclarés
introuvables en sont exclus.

---

## Pièges à éviter

- **Ne pas sommer `budget_confie` dans un rapport de chiffre d'affaires.** C'est l'erreur que
  toute cette conception cherche à rendre difficile. Le CA se calcule par `chiffreAffaires()`.
- **Ne pas recalculer les montants ailleurs.** Une requête SQL d'agrégation qui refait les
  calculs à sa manière contournerait la règle des bornes et la mise à l'écart des annulées.
- **Une commande annulée ne produit aucun revenu**, même si des frais y sont figés.
- **Ne pas ajouter de `montantReel` à `ArticleCommande` « pour simplifier ».** Ce serait une
  seconde source de vérité, et le tableau finirait par contredire le bilan. Le montant se lit au
  travers de la dépense rattachée.
