# Tableau de bord de pilotage

`/admin/pilotage` réunit les indicateurs des trois pôles sur une période choisie : chiffre
d'affaires, volumes par statut, occupation du parc et charge des agents.

| Élément | Emplacement |
|---|---|
| Agrégation | [`src/Service/TableauDeBord.php`](../src/Service/TableauDeBord.php) |
| Résultats | [`SyntheseTableauDeBord`](../src/Service/SyntheseTableauDeBord.php), [`IndicateursPole`](../src/Service/IndicateursPole.php), [`OccupationParc`](../src/Service/OccupationParc.php), [`ActiviteAgent`](../src/Service/ActiviteAgent.php) |
| Écran | [`src/Controller/Admin/PilotageController.php`](../src/Controller/Admin/PilotageController.php) — permission `TABLEAU_BORD_VIEW` |

L'accès est réservé à l'**encadrement** — administrateur et superviseur. L'écran réunit deux
informations qui n'ont pas à circuler plus loin : le chiffre d'affaires des trois pôles et
l'activité **nominative** des agents. Le tableau de bord général de `/admin` reste ouvert à tout le
personnel.

---

## 1. Les deux règles du chiffre d'affaires

### Le chiffre d'affaires n'est que du revenu

Pour le pôle Marché, **seuls les frais de service** en relèvent : le budget confié est l'argent du
client. Le calcul n'est d'ailleurs pas fait ici — il est demandé à `MarcheFinanceService`, qui en
porte l'autorité (voir [`docs/finance-marche.md`](finance-marche.md)). Les **cautions** de location
sont écartées pour la même raison.

Ces sommes ne disparaissent pas pour autant : elles sont publiées dans **« Fonds clients
détenus »**, comptablement un passif. Aucune méthode ne les additionne au chiffre d'affaires.

> Conséquence à connaître en lisant l'écran : le pôle Marché pèse peu en chiffre d'affaires alors
> qu'il peut brasser beaucoup d'argent. C'est normal — l'agence n'y gagne que des frais de service.

### Un dossier annulé ou non engagé ne produit rien

| Pôle | Compte dans le CA | N'y compte pas |
|---|---|---|
| Marché | toute commande non annulée | annulée |
| Prestations | confirmée et au-delà | **devis** non accepté, annulée |
| Location | confirmée et au-delà | **demande** non validée, annulée |

Un devis en attente d'acceptation et une demande de réservation non validée sont des **intentions**,
pas des ventes : les compter gonflerait le chiffre d'affaires de sommes qui pourraient ne jamais
entrer. Elles restent visibles dans le nombre de dossiers et dans la répartition par statut.

---

## 2. La période

Cinq raccourcis (mois en cours, mois dernier, trois derniers mois, année, douze derniers mois) et
deux dates libres. Les dates saisies à la main l'emportent sur le raccourci.

Les dossiers sont rattachés à leur **date d'engagement**, jamais à leur date d'achèvement :

| Pôle | Date retenue |
|---|---|
| Marché | date de commande |
| Prestations | date du devis |
| Location | date de début de location |

Une affaire appartient à l'exercice où elle est prise. La livraison peut intervenir bien plus tard,
parfois l'année suivante ; la rattacher à sa date d'achèvement ferait bouger le passé à chaque
clôture de dossier.

La période est bornée à 36 mois : au-delà, le graphique d'évolution devient illisible et la page
lente.

---

## 3. Le taux d'occupation du parc

L'unité est le **véhicule-jour** : un parc de 4 véhicules observé sur 30 jours offre 120
véhicules-jours. Compter en réservations donnerait un taux insensible à la durée — dix locations
d'une journée pèseraient autant que dix locations d'une semaine.

```
taux d'occupation = véhicules-jours loués / (véhicules × jours)
```

Deux choix méritent d'être connus :

- **Les journées de maintenance restent au dénominateur.** Un véhicule immobilisé n'a pas cessé
  d'appartenir au parc ; l'écarter donnerait un taux flatteur qui masquerait précisément le
  problème. Elles sont publiées à part, dans « taux d'immobilisation ».
- **L'occupation et la facturation ne comptent pas pareil.** Une location du 2 à 8 h au 5 à 8 h se
  facture 3 jours (tranches de 24 h) mais immobilise 4 journées de calendrier — le véhicule n'est
  pas disponible le matin du 5. Les deux mesures sont justes et ne répondent pas à la même
  question.

La grille est produite par [`CalendrierParc`](../src/Service/CalendrierParc.php), le même service
qui dessine le calendrier des disponibilités : l'indicateur et l'affichage ne peuvent donc pas
diverger.

---

## 4. L'activité des agents

| Métier | Ce qui est mesuré |
|---|---|
| Collecteur | commandes affectées, livrées, en cours, budget client manié |
| Chauffeur | locations affectées, terminées, en cours, journées de conduite |

Les agents sont classés du plus sollicité au moins sollicité : c'est le **déséquilibre de charge**
qu'on cherche à voir, et il saute aux yeux quand les extrêmes se font face. Un agent sans
affectation est signalé.

> **Ce sont des indicateurs de charge, pas de rendement.** Ils disent qui est sollicité et qui ne
> l'est pas, ce dont l'encadrement a besoin pour répartir. En tirer une évaluation individuelle
> serait un détournement : le nombre de courses dépend d'abord de ce qu'on affecte à chacun. La
> mention figure sur l'écran lui-même.

---

## 5. Les graphiques

Aucune bibliothèque JavaScript n'a été ajoutée. Les graphiques sont du HTML et du CSS :

- **barres horizontales** pour les répartitions (part de chaque pôle, dossiers par statut) ;
- **colonnes empilées** pour l'évolution mensuelle, une couleur par pôle ;
- **barre empilée** pour l'occupation du parc (loué / maintenance / libre).

Une couleur par pôle, tenue dans tous les graphiques de la page : bleu pour le Marché, violet pour
les Prestations, vert pour la Location. Les mois sans activité sont conservés dans l'évolution —
les omettre produirait une courbe qui saute d'octobre à janvier sans qu'on voie le creux.

Ce choix garde la page imprimable, rapide, et sans dépendance à maintenir. Le jour où une
visualisation vraiment interactive deviendra nécessaire, elle se greffera sur les mêmes données.

---

## 6. Ce qui n'est pas encore fait

- **Aucun export** du tableau de bord (CSV, PDF). Les documents commerciaux, eux, s'exportent déjà
  (voir [`docs/documents.md`](documents.md)).
- **Aucune comparaison à la période précédente** : les variations se lisent aujourd'hui à l'œil sur
  le graphique d'évolution.
- Les **encaissements réels** ne figurent pas : le tableau montre ce qui est facturable, pas ce qui
  est rentré. Le suivi des règlements le donne dossier par dossier (voir
  [`docs/reglements.md`](reglements.md)) ; le consolider ici serait le prolongement naturel.
