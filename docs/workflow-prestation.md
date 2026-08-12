# Workflow d'une prestation

Le cycle de vie d'une prestation est confié au composant **Symfony Workflow**, en machine à états
(`type: state_machine`). Les mécanismes communs aux deux pôles — marking store, guard,
journalisation — sont décrits dans [`docs/workflow-marche.md`](workflow-marche.md) ; ce document
ne détaille que ce qui est propre aux prestations.

| Élément | Emplacement |
|---|---|
| Définition des transitions | [`config/packages/workflow.yaml`](../config/packages/workflow.yaml) (clé `prestation`) |
| Habilitations par transition | [`src/Security/TransitionPrestationGuard.php`](../src/Security/TransitionPrestationGuard.php) |
| Écrans | `/admin/prestations` — permission `PRESTATION_VIEW` |
| Fichiers livrés | [`src/Service/StockageLivrables.php`](../src/Service/StockageLivrables.php) |

---

## 1. Le déroulé

```mermaid
graph LR
    DEVIS -- confirmer --> CONFIRMEE
    CONFIRMEE -- planifier --> PLANIFIEE
    PLANIFIEE -- demarrer_realisation --> EN_REALISATION
    EN_REALISATION -- livrer --> LIVREE
    LIVREE -- facturer --> FACTUREE
    DEVIS -- annuler --> ANNULEE
    LIVREE -- annuler --> ANNULEE
```

*(l'annulation est ouverte depuis les cinq statuts non finaux ; deux sont représentés)*

| Transition | Habilitation | Qui, en pratique |
|---|---|---|
| `confirmer` | `PRESTATION_CONFIRMER` | superviseur |
| `planifier` | `PRESTATION_PLANIFIER` | superviseur |
| `demarrer_realisation` | `PRESTATION_REALISER` | l'agent affecté |
| `livrer` | `PRESTATION_REALISER` | l'agent affecté |
| `facturer` | `PRESTATION_FACTURER` | **comptable** |
| `annuler` | `PRESTATION_ANNULER` | superviseur |

**La facturation échappe à l'encadrement**, comme `FACTURE_VALIDATE` : c'est la même séparation
des tâches. Constaté sur une prestation livrée — le comptable voit le bouton « Facturer », le
superviseur ne le voit pas et se voit répondre « Habilitation PRESTATION_FACTURER requise » s'il
force la requête.

---

## 2. Une règle métier dans le guard

`livrer` n'est pas seulement affaire d'habilitation : le guard la bloque tant que **tous les
livrables ne sont pas remis**, et refuse une prestation qui n'en a aucun.

Conséquence visible : le bouton « Déclarer livrée » n'apparaît pas tant qu'il reste un livrable en
attente. Il surgit dès la remise du dernier — c'est le comportement observé en recette.

Un livrable ne peut lui-même être marqué remis que si son fichier a été déposé.

---

## 3. Établissement du devis

Le formulaire de devis puise dans le **catalogue de formules** filtré sur le pôle Prestations et
les formules actives. Le tarif n'est pas saisi : il est calculé puis figé.

Pour une formule facturée à la durée, c'est la **durée saisie en option** qui détermine le palier :

```
Formule « Reportage audiovisuel » (PAR_DUREE)
   1 min      0 → 60 s     12 000 FCFA
   1 min 30  61 → 90 s     17 000 FCFA
   3 min     91 → 180 s    30 000 FCFA

Devis avec duree_secondes = 90  →  tarif figé 17 000 FCFA
                                   « Reportage audiovisuel — 1 min 30 »
```

Le devis reste modifiable **tant que la prestation est au statut DEVIS** ; le tarif est alors
recalculé. Passé ce stade, le client a accepté : l'écran de modification est fermé.

---

## 4. Options

Stockées en JSON, avec des accesseurs typés pour les clés d'usage courant
(`dureeSecondes`, `formatCouleur`, `formatTaille`), ce qui permet aux formulaires de s'y relier
directement. Les valeurs sont validées : `sepia` est refusé pour le rendu, une durée négative
aussi.

---

## 5. Livrables

| Étape | Qui |
|---|---|
| Décrire un livrable | l'agent affecté |
| Déposer ou remplacer le fichier | l'agent affecté |
| Marquer remis au client | l'agent affecté, fichier obligatoire |
| Télécharger | tout titulaire de `PRESTATION_VIEW` |

Les fichiers sont stockés dans `var/uploads/livrables/`, **hors de `public/`**, selon le même
dispositif que les justificatifs (nom aléatoire, extension issue du type MIME détecté, liste
blanche revérifiée à l'écriture). Voir [`docs/justificatifs.md`](justificatifs.md).

Différences avec les justificatifs :

| | Justificatifs | Livrables |
|---|---|---|
| Formats | images seules | images, PDF, MP4, MP3, ZIP |
| Taille max | 8 Mo | 32 Mo |
| Remise au navigateur | `inline` (vignette) | `attachment` (téléchargement) |

Le répertoire est réglable par la variable d'environnement `LIVRABLES_DIR`.

---

## 6. Journalisation

Aucun appel au journal dans les contrôleurs : `AuditSubscriber` intercepte les écritures
Doctrine. Un parcours complet laisse une piste de ce type, chaque ligne portant son auteur :

| Action | Auteur | Trace |
|---|---|---|
| Devis établi | superviseur | création, avec le tarif figé et les options |
| Confirmation | superviseur | `statut: devis → confirmee` |
| Planification | superviseur | `statut`, `datePrevue`, `lieu`, `agentAffecte` en une entrée |
| Réalisation | agent | `statut: planifiee → en_realisation` |
| Livrables | agent | création, dépôt de fichier, remise |
| Livraison | agent | `statut: en_realisation → livree` |
| Facturation | comptable | `statut: livree → facturee` |
