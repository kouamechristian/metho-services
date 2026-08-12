# Devis et factures — génération PDF

Les trois pôles émettent des devis et des factures depuis le back office, au format PDF. Ce
document décrit ce qu'il faut renseigner avant la première émission, puis comment l'ensemble est
construit.

| Élément | Emplacement |
|---|---|
| Entité | [`src/Entity/DocumentCommercial.php`](../src/Entity/DocumentCommercial.php) |
| Lignes | [`src/Entity/LigneDocument.php`](../src/Entity/LigneDocument.php) |
| Numérotation | [`src/Service/NumeroteurDocuments.php`](../src/Service/NumeroteurDocuments.php) |
| Composition | [`src/Service/FabriqueDocuments.php`](../src/Service/FabriqueDocuments.php) |
| Rendu PDF | [`src/Service/GenerateurPdf.php`](../src/Service/GenerateurPdf.php) |
| Gabarit | [`templates/document/pdf.html.twig`](../templates/document/pdf.html.twig) |
| Écrans | `/admin/documents` — permission `FACTURE_VIEW` |

---

## 1. À renseigner avant la première émission

Les mentions légales ivoiriennes sont **obligatoires** sur une facture. Elles sont paramétrées par
l'environnement, pas écrites dans le gabarit, pour être renseignées au déploiement sans toucher au
code. Tant que le RCCM et le compte contribuable manquent, le document imprime un avertissement en
pied de page — visible, exprès.

| Variable | Contenu |
|---|---|
| `SOCIETE_NOM` | Raison sociale. |
| `SOCIETE_FORME` | Forme juridique (SARL, SAS, entreprise individuelle…). |
| `SOCIETE_CAPITAL` | Capital social, si la forme l'exige. |
| `SOCIETE_ADRESSE` | Siège social. |
| `SOCIETE_TELEPHONE`, `SOCIETE_EMAIL` | Coordonnées. |
| **`SOCIETE_RCCM`** | Registre du Commerce et du Crédit Mobilier. **Obligatoire.** |
| **`SOCIETE_COMPTE_CONTRIBUABLE`** | Numéro de compte contribuable (DGI). **Obligatoire.** |
| `SOCIETE_REGIME_FISCAL` | Régime d'imposition (réel normal, réel simplifié, entreprenant…). |
| `SOCIETE_BANQUE` | Coordonnées bancaires, imprimées sur les factures. |
| `SOCIETE_COULEUR` | Couleur de la charte. `#2f6fbb` par défaut. |
| `TVA_TAUX` | `18` en Côte d'Ivoire. |
| `TVA_ASSUJETTI` | `false` émet des documents sans TVA, avec la mention d'exonération. |

> **Facture normalisée.** La DGI impose aux assujettis un dispositif de facture normalisée
> (sticker ou facture normalisée électronique). Les documents produits ici portent toutes les
> mentions d'identification, mais **ne sont pas certifiés** : la certification passe par le
> dispositif agréé de la DGI. À traiter avec votre conseil fiscal avant toute émission réelle,
> selon votre régime.

---

## 2. La numérotation

Format : `FA-2026-00042` — série, année, rang sur cinq chiffres. Il se lit à l'œil nu, et le
remplissage par des zéros rend le tri alphabétique équivalent au tri numérique.

Deux séries indépendantes : `DV` pour les devis, `FA` pour les factures. Chaque année repart à un.

**Pourquoi un compteur dédié.** La numérotation des factures doit être continue, sans trou et sans
doublon : c'est une exigence comptable, opposable en contrôle. Trois solutions plus simples ont été
écartées :

| Solution | Pourquoi non |
|---|---|
| L'identifiant auto-incrémenté de la table | Laisse un trou à chaque transaction annulée, et MySQL ne rend jamais un numéro perdu. |
| `MAX(numero) + 1` à l'émission | Deux factures émises dans la même seconde lisent le même maximum et portent le même numéro. |
| Horodatage ou aléa | Ni continu, ni vérifiable. |

Reste le compteur en base, incrémenté sous **verrou pessimiste** (`SELECT … FOR UPDATE`) : la
seconde transaction attend que la première ait fini. Un index unique sur `numero` sert de dernier
rempart. Un numéro attribué l'est définitivement : s'il n'est finalement pas utilisé, il manquera à
la série — ce qui est préférable à un doublon.

---

## 3. Un document est une photographie

Tout ce qui s'imprime est **recopié** dans le document à l'émission : les lignes, les totaux, le
taux de TVA, jusqu'au nom et aux coordonnées du client. Rien n'est relu depuis le dossier au moment
d'imprimer.

C'est ce qui garantit qu'une facture rééditée dans deux ans sort à l'identique — même si la
prestation a changé, si la formule a été renommée, si le véhicule a quitté le parc ou si le client
a déménagé. C'est le principe de [`MontantFige`](tarification.md), appliqué à la présentation.

Le PDF, lui, **n'est pas stocké** : il est reconstruit à chaque téléchargement à partir de ces
données figées. Comme elles ne bougent plus, deux téléchargements donnent le même papier, sans
qu'il faille gérer un fichier de plus. Si l'archivage du binaire devient nécessaire — obligation
probatoire, horodatage —, `StockageFichiers` est prêt à le porter.

---

## 4. La règle de TVA

**La TVA ne porte que sur ce que l'agence gagne.**

| Pôle | Taxé | Hors champ |
|---|---|---|
| Prestations | tarif figé — intégralement un produit | — |
| Location | tarif de location | la **caution**, somme consignée puis rendue |
| Marché | **frais de service uniquement** | le **budget confié**, argent du client |

Taxer le budget confié reviendrait à percevoir une TVA sur des sommes qui ne nous appartiennent
pas. C'est le prolongement direct de la règle du pôle Marché
(voir [`docs/finance-marche.md`](finance-marche.md)), portée jusqu'au document imprimé.

Un document sans la moindre ligne taxable n'affiche aucun taux : annoncer « TVA 18 % — 0 FCFA »
serait trompeur. La TVA est arrondie au franc, le FCFA n'ayant pas de subdivision en usage.

---

## 5. La facture du pôle Marché

Elle fait apparaître les quatre montants distinctement, mais **ne facture que les frais** :

```
Budget confié (pour mémoire)        (25 000)   ← informatif
Dépenses justifiées                 (19 000)   ← informatif
Monnaie rendue au client             (6 000)   ← informatif
Frais de service Metho Services       2 000    ← seule ligne facturée
                                   ─────────
                            Total HT   2 000
                            TVA 18 %     360
                        Net à payer   2 360
```

Les montants entre parenthèses sont imprimés pour rendre compte, pas pour être payés : le client a
déjà remis le budget avant la course, et la monnaie lui est restituée à la livraison. Un encart
« Reddition des comptes » rappelle l'équation `budget confié = dépenses + monnaie rendue`.

Deux cas particuliers :

- **budget dépassé** — le collecteur a avancé au-delà du budget. La ligne « Complément avancé par
  l'agence » entre alors réellement au net à payer, hors taxe : ce sont les achats du client.
- **devis Marché** — émis avant la course, il réclame le budget à avancer (hors taxe) *et* les
  frais de service (taxés). Le net à payer est ce que le client doit remettre au comptoir.

---

## 6. Le choix de la bibliothèque

Trois candidats : `knplabs/knp-snappy` (wkhtmltopdf), `mpdf/mpdf` et `dompdf/dompdf`.

Le premier a été écarté d'emblée : il exige un **binaire installé sur le serveur**, ce qu'un
hébergement ISPConfig n'offre pas toujours et que le poste de développement XAMPP n'a pas.
Restaient deux bibliothèques PHP pures ; **Dompdf** a été retenu pour sa légèreté et son
intégration naturelle avec Twig — le document est un gabarit HTML comme les autres, et se relit
dans le navigateur pendant qu'on le met au point (`/admin/documents/{id}/apercu`, réservé à
l'administration).

La contrepartie est connue : Dompdf ne gère qu'un sous-ensemble de CSS. D'où un gabarit
volontairement sobre — tableaux, pas de grille ni de flexbox — et des styles en ligne plutôt qu'une
feuille externe. La police DejaVu, embarquée, porte les accents sans rien installer.

---

## 7. Émettre depuis le back office

Sur la fiche d'une commande Marché, d'une prestation ou d'une réservation, un bloc « Devis et
factures » propose l'émission et liste les documents déjà produits.

L'émission est un **POST avec jeton CSRF**, jamais un lien : elle consomme un numéro de série qu'un
aspirateur de pages ne doit pas pouvoir déclencher. La facture demande confirmation, le numéro
attribué n'étant jamais réutilisé.

| Geste | Habilitation |
|---|---|
| Consulter le registre et télécharger un PDF | `FACTURE_VIEW` |
| Émettre un devis | `DEVIS_CREATE` — superviseur, comptable |
| Émettre une facture | `FACTURE_CREATE` — comptable |
| Aperçu HTML du gabarit | `PARAMETRES_MANAGE` |

Le devis est un acte commercial, la facture un acte comptable : les deux habilitations sont
distinctes, et ne visent pas les mêmes rôles (voir [`docs/permissions.md`](permissions.md)).

---

## 8. Ce qui n'est pas encore fait

- **Aucun avoir.** Corriger une facture émise passe aujourd'hui par une nouvelle facture. Un type
  `AVOIR` s'ajouterait à `TypeDocument` avec sa propre série.
- **Aucun archivage du binaire** (voir § 3).
- **Aucune certification DGI** (voir § 1).
- Le registre n'exporte pas encore de journal des ventes.
