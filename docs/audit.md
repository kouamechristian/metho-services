# Journal d'audit (« mouchard »)

Le journal d'audit conserve une trace horodatée et non modifiable de chaque opération réalisée
sur les données sensibles de l'application : **qui**, **quoi**, **quand**, **depuis où**, et
**l'état des données avant et après**.

| Élément | Emplacement |
|---|---|
| Entité journal | [`src/Entity/AuditLog.php`](../src/Entity/AuditLog.php) |
| Marqueur des entités sensibles | [`src/Attribute/Auditable.php`](../src/Attribute/Auditable.php) |
| Journalisation automatique | [`src/EventSubscriber/AuditSubscriber.php`](../src/EventSubscriber/AuditSubscriber.php) |
| Consultation | `/admin/journal` — permission `AUDIT_LOG_VIEW` (administrateur) |

---

## 1. Rendre une entité auditable

Une seule ligne suffit — aucun appel à placer dans les contrôleurs ou les services :

```php
use App\Attribute\Auditable;

#[Auditable(libelle: 'Paiement', champsMasques: ['numeroCarte'])]
#[ORM\Entity(repositoryClass: PaiementRepository::class)]
class Paiement { … }
```

| Paramètre | Rôle |
|---|---|
| `libelle` | Nom lisible affiché dans le journal. Par défaut : le nom court de la classe. |
| `champsIgnores` | Champs totalement absents du journal (techniques, volumineux, sans intérêt). |
| `champsMasques` | Champs dont **la modification est tracée mais jamais la valeur** — remplacée par `••••••••`. À utiliser pour tout secret : mot de passe, coordonnées bancaires, jeton. |

Ajouter `__toString()` à l'entité est vivement recommandé : sa valeur est capturée dans
`entiteDescription`, ce qui rend le journal lisible — et reste la seule description disponible
après une suppression.

### État actuel du périmètre

Les tarifs, les commandes du pôle Marché, les prestations, le parc de véhicules, les réservations
et les règlements sont désormais journalisés.

**Paiement** l'est depuis sa création, sans autre modification que l'attribut : c'était le cas
d'usage annoncé par ce mécanisme, et il s'est vérifié tel quel. Aucun champ n'y est masqué —
l'entité ne porte ni numéro de carte ni coordonnées bancaires, seulement la référence publique
d'une transaction d'opérateur, dont la lecture est justement l'objet du rapprochement.

| Entité | Statut | Configuration |
|---|---|---|
| `User` | ✔ journalisée | `#[Auditable(libelle: 'Compte utilisateur', champsMasques: ['password'])]` |
| `Formule` | ✔ journalisée | `#[Auditable(libelle: 'Formule tarifaire')]` |
| `PalierTarifaire` | ✔ journalisée | `#[Auditable(libelle: 'Palier tarifaire')]` |
| `CommandeMarche` | ✔ journalisée | `#[Auditable(libelle: 'Commande marché')]` |
| `DepenseMarche` | ✔ journalisée | `#[Auditable(libelle: 'Dépense marché')]` |
| `Prestation` | ✔ journalisée | `#[Auditable(libelle: 'Prestation')]` |
| `Livrable` | ✔ journalisée | `#[Auditable(libelle: 'Livrable')]` |
| `Vehicule` | ✔ journalisée | `#[Auditable(libelle: 'Véhicule')]` |
| `Reservation` | ✔ journalisée | `#[Auditable(libelle: 'Réservation')]` |
| `Paiement` | ✔ journalisée | `#[Auditable(libelle: 'Paiement')]` |
| `DocumentCommercial` | ✔ journalisée | `#[Auditable(libelle: 'Document commercial')]` |

`Client` et `Agent` ne sont volontairement pas journalisés : ce sont des données de référence,
dont les évolutions n'engagent pas l'argent de l'agence. Il suffit d'y poser l'attribut si le
besoin apparaît.

Le journal d'audit et l'historique tarifaire sont complémentaires : le premier retient **qui** a
changé un prix et **quand**, le second **quel montant s'appliquait à quelle date**. Voir
[`docs/tarification.md`](tarification.md).

---

## 2. Ce qui est enregistré

| Colonne | Contenu |
|---|---|
| `utilisateur` | Auteur de l'action (relation vers `User`), `NULL` pour une action système. |
| `utilisateur_email` | Instantané de l'e-mail : le journal reste lisible même si le compte change. |
| `action` | `creation`, `modification` ou `suppression`. |
| `entite_classe` / `entite_libelle` / `entite_id` | Objet concerné. |
| `entite_description` | Le `__toString()` de l'objet au moment de l'action. |
| `donnees_avant` / `donnees_apres` | JSON — voir ci-dessous. |
| `adresse_ip` | IP du client, `NULL` hors contexte HTTP. |
| `horodatage` | Date et heure de l'action. |

Contenu des colonnes JSON selon l'action :

| Action | `donnees_avant` | `donnees_apres` |
|---|---|---|
| Création | `NULL` | état complet de l'objet |
| Modification | **uniquement les champs modifiés**, ancienne valeur | **uniquement les champs modifiés**, nouvelle valeur |
| Suppression | état complet de l'objet | `NULL` |

Une modification qui ne touche que des champs `champsIgnores` ne produit aucune entrée.

---

## 3. Garanties et limites

**Ce sur quoi on peut compter**

- La journalisation est **automatique** : elle ne dépend pas du fait qu'un développeur pense à
  l'appeler. Elle capte aussi bien une action du back office qu'une commande console ou une
  modification faite par un service interne.
- Le journal est **non modifiable depuis l'application** : `AuditLog` est déclarée `readOnly`
  auprès de Doctrine, n'expose aucun mutateur, et le contrôleur n'offre que de la lecture.
- La suppression d'un compte ne détruit pas ses traces (`ON DELETE SET NULL` + e-mail conservé).
- Les secrets déclarés dans `champsMasques` ne transitent jamais vers le journal.

**Ce qu'il faut savoir**

- **Écriture séparée.** Le journal est écrit par un `INSERT` direct, après le commit de
  l'opération métier. Si l'écriture métier réussit et que la journalisation échoue, la donnée est
  enregistrée sans sa trace. Le compromis inverse — tout écrire dans la même transaction —
  interdirait de journaliser l'identifiant des objets qui viennent d'être créés.

  L'insertion directe est un choix délibéré plutôt qu'un `persist()` + `flush()` : un second
  `flush()` sur l'EntityManager partagé parcourt tout l'UnitOfWork, et n'importe quel objet resté
  en mémoire dans un état incohérent — par exemple une entité encore rattachée à un `User` qui
  vient d'être supprimé — ferait alors échouer la journalisation **et l'opération appelante**.
  Corollaire utile : `AuditLog` n'étant jamais persistée via l'ORM, elle ne peut pas déclencher
  sa propre journalisation.
- **Les collections ne sont pas suivies.** Ajouter ou retirer un élément dans un `OneToMany` ou un
  `ManyToMany` ne produit pas d'entrée : seuls les champs scalaires et les associations simples
  (`ManyToOne`, `OneToOne`) sont journalisés. Si un jour le suivi des collections devient
  nécessaire, c'est `UnitOfWork::getScheduledCollectionUpdates()` qu'il faudra exploiter.
- **Le DQL et le SQL direct passent au travers.** Un `UPDATE`/`DELETE` en DQL, une requête DBAL
  ou une migration ne déclenchent aucun événement Doctrine et ne sont donc pas journalisés.
  Toute opération sensible doit passer par l'`EntityManager`.
- **Croissance de la table.** Le journal grossit indéfiniment. Prévoir une purge ou un archivage
  au-delà de la durée de conservation retenue.

---

## 4. Consulter le journal

`/admin/journal`, accessible depuis la barre du back office aux titulaires de `AUDIT_LOG_VIEW`.

La liste est filtrable par action, type d'entité, auteur (fragment d'e-mail) et plage de dates,
et paginée par 25. La fiche de détail affiche un tableau comparatif avant / après, les lignes
réellement modifiées étant surlignées.

---

## 5. Vérifier que la journalisation fonctionne

```bash
# Une création par la console : l'auteur sera « Système (console) »
php bin/console app:create-admin --email=test@metho-services.fr --nom=Test \
    --prenom=Test --password=MotDePasse2026 --no-interaction

# Contrôle en base
php bin/console dbal:run-sql \
    "SELECT action, entite_libelle, entite_id, utilisateur_email FROM audit_log ORDER BY id DESC LIMIT 5"
```

Le champ `password` doit y apparaître masqué (`••••••••`) et jamais en clair.
