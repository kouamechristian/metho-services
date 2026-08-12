# Workflow d'une commande Marché

Le cycle de vie d'une commande est confié au composant **Symfony Workflow**, en machine à états
(`type: state_machine`) : une commande n'occupe qu'un statut à la fois.

| Élément | Emplacement |
|---|---|
| Définition des transitions | [`config/packages/workflow.yaml`](../config/packages/workflow.yaml) |
| Conversion place ⇄ énumération | [`src/Workflow/StatutCommandeMarcheMarkingStore.php`](../src/Workflow/StatutCommandeMarcheMarkingStore.php) |
| Habilitations par transition | [`src/Security/TransitionCommandeMarcheGuard.php`](../src/Security/TransitionCommandeMarcheGuard.php) |
| Écrans | `/admin/marche` — permission `MARCHE_VIEW` |

---

## 1. Le déroulé

```mermaid
graph LR
    NOUVELLE -- enregistrer_paiement --> PAYEE
    PAYEE -- affecter_collecteur --> AFFECTEE
    AFFECTEE -- demarrer_course --> EN_COURSE
    EN_COURSE -- terminer_achats --> ACHATS_TERMINES
    ACHATS_TERMINES -- partir_en_livraison --> EN_LIVRAISON
    EN_LIVRAISON -- livrer --> LIVREE
    NOUVELLE -- annuler --> ANNULEE
    EN_LIVRAISON -- annuler --> ANNULEE
```

*(l'annulation est ouverte depuis les six statuts non finaux ; seuls deux sont représentés)*

| Transition | Habilitation requise | Qui, en pratique |
|---|---|---|
| `enregistrer_paiement` | `MARCHE_COMMANDE_PAYER` | superviseur, comptable |
| `affecter_collecteur` | `MARCHE_COMMANDE_AFFECTER` | superviseur |
| `demarrer_course` | `MARCHE_COMMANDE_EXECUTER` | le collecteur affecté |
| `terminer_achats` | `MARCHE_COMMANDE_EXECUTER` | le collecteur affecté |
| `partir_en_livraison` | `MARCHE_COMMANDE_EXECUTER` | le collecteur affecté |
| `livrer` | `MARCHE_COMMANDE_EXECUTER` | le collecteur affecté |
| `annuler` | `MARCHE_COMMANDE_ANNULER` | superviseur |

**Source de vérité unique.** L'énumération `StatutCommandeMarche` ne redéclare pas les
transitions : le code interroge `getEnabledTransitions()` ou `can()`. Un test compare les places
du YAML aux cas de l'énumération et échoue si les deux divergent.

---

## 2. Le statut est une énumération

Le `MethodMarkingStore` de Symfony 6.4 ne sait pas manipuler une énumération PHP : il applique
`(string) $marking` en lecture et transmet une chaîne au mutateur. `StatutCommandeMarcheMarkingStore`
fait la conversion dans les deux sens, ce qui permet de conserver un `StatutCommandeMarche` typé
sur l'entité plutôt qu'une chaîne libre.

---

## 3. Les habilitations passent par le guard

Elles sont appliquées sur l'événement `workflow.commande_marche.guard`, et non par un contrôle
dans le contrôleur. La différence compte :

- la transition devient **réellement** impossible, d'où qu'elle soit déclenchée ;
- `getEnabledTransitions()` cesse de la proposer, donc **les boutons affichés correspondent
  exactement à ce que l'utilisateur a le droit de faire**.

Constaté sur la même commande : le superviseur voit « Marquer payée » et « Annuler », le
comptable ne voit que « Marquer payée ».

### Cloisonnement des collecteurs

La commande est passée en sujet au voter (`isGranted(MARCHE_COMMANDE_EXECUTER, $commande)`).
`PermissionVoter` accorde alors l'habilitation au collecteur **titulaire de cette commande**, et à
lui seul : un autre collecteur ne voit aucun bouton et reçoit un 403 s'il forge la requête.

---

## 4. La vue de suivi

`/admin/marche/{id}` affiche quatre tuiles recalculées à chaque affichage par
[`MarcheFinanceService`](../src/Service/MarcheFinanceService.php) :

| Tuile | Nature |
|---|---|
| Budget confié | argent du client |
| Dépenses saisies | décaissé |
| Monnaie à rendre *(ou Dépassement)* | dû au client *(ou à réclamer)* |
| Frais de service | **seul revenu de l'agence** |

Le code couleur reprend cette séparation : bleu pour l'argent du client, vert pour celui de
l'agence, rouge en cas de dépassement. L'équilibre des comptes est rappelé sous les tuiles.

Chaque dépense saisie met les montants à jour immédiatement — le message de confirmation annonce
la nouvelle monnaie à rendre. Les chiffres sont donc toujours ceux de l'instant, mais la page ne
se rafraîchit pas d'elle-même : une diffusion poussée vers un écran resté ouvert demanderait
Mercure ou Turbo Streams.

---

## 5. Journalisation

Aucun appel au journal n'est écrit dans le contrôleur. `AuditSubscriber` intercepte les écritures
Doctrine, si bien qu'aucune action ne peut lui échapper — y compris celles qu'on ajouterait plus
tard sans y penser. Un parcours complet laisse une piste de ce type :

| Action | Auteur | Trace |
|---|---|---|
| Enregistrement | superviseur | création, avec les frais figés |
| Marquer payée | comptable | `statut: nouvelle → payee` |
| Affectation | superviseur | `statut: payee → affectee`, `agentCollecteur: null → Agent#11` |
| Course, achats, livraison | collecteur | une entrée par transition |
| Chaque dépense | collecteur | création de la dépense |

Chaque entrée porte l'auteur et l'adresse IP.

---

## 6. Ajouter une étape

1. Déclarer la transition dans `workflow.yaml`.
2. Lui associer une habilitation dans `TransitionCommandeMarcheGuard::HABILITATIONS` — un test
   échoue si une transition n'en a pas.
3. Ajouter son libellé dans le tableau de correspondance de
   `templates/admin/marche/show.html.twig`.
4. Si un nouveau statut apparaît, l'ajouter à `StatutCommandeMarche` : le test de cohérence des
   places échoue tant que les deux listes diffèrent.
