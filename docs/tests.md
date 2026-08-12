# Tests

La suite se lance sans installation préalable : ni serveur de bases de données
à démarrer, ni schéma à créer, ni jeu de données à charger à la main.

```bash
php vendor/bin/phpunit
```

---

## Deux suites, deux usages

Elles ne coûtent pas la même chose, et ne servent pas au même moment.

| Suite | Contenu | Durée | Quand la lancer |
|---|---|---|---|
| `unit` | Logique isolée, dépendances simulées. N'allume ni noyau ni base. | ~1 s | À chaque sauvegarde |
| `fonctionnels` | Pile HTTP complète : routage, pare-feu, base réelle. | ~20 s | Avant de pousser |

```bash
php vendor/bin/phpunit --testsuite unit
php vendor/bin/phpunit --testsuite fonctionnels
php vendor/bin/phpunit --filter ReservationParcoursTest
```

### Ce que chacune prouve

La suite `unit` vérifie qu'une règle est **correctement calculée** :
l'arithmétique du pôle Marché, la règle de chevauchement des périodes, les
places et transitions d'une machine à états.

La suite `fonctionnels` vérifie qu'elle est **effectivement appliquée**. C'est
une question distincte, et elle ne se pose qu'en bout de chaîne : un guard peut
être parfaitement écrit sans être branché sur le bon workflow ; un contrôleur
peut oublier de consulter le vérificateur de disponibilité. Aucun test unitaire
ne voit ces défauts-là — ils ne vivent pas dans le code testé, mais dans
l'assemblage.

---

## La base de test

`.env.test` la fait pointer sur un fichier SQLite, `var/test.db`, et non sur
MySQL. Le but est qu'un poste neuf, ou une intégration continue, puisse lancer
la suite sans rien préparer.

Le schéma est produit à partir des **métadonnées Doctrine**, pas des
migrations : celles-ci sont écrites pour MariaDB et ne s'appliqueraient pas à
SQLite. C'est un compromis assumé — la suite valide le modèle tel que le code le
décrit. Que les migrations y soient conformes est une autre question, qui se
vérifie contre MySQL :

```bash
php bin/console doctrine:schema:validate
```

### Isolement entre deux tests

Reconstruire le schéma et rejouer les fixtures avant chaque test serait la
méthode évidente, et la plus lente. `App\Tests\Support\BaseDeTest` procède
autrement : le schéma et les fixtures sont produits **une fois** par exécution,
le fichier obtenu est conservé comme gabarit, et chaque test suivant se contente
de le recopier. Un `copy()` remplace des centaines de requêtes.

L'isolement reste celui d'une base neuve : chaque test part exactement du jeu de
données décrit ci-dessous, quoi qu'ait écrit le test précédent.

Les fichiers `var/test.db*` sont recréés à chaque exécution et ne sont pas
versionnés.

---

## Le jeu de données

Il vit dans `src/DataFixtures/` et son vocabulaire est centralisé dans
`JeuDeDonnees` — comptes, montants, immatriculations, repères de dates. Les
tests s'y réfèrent par constantes plutôt que par chaînes : renommer une
référence casse alors l'analyse statique, et non l'exécution.

Le jeu est **déterministe**. Aucune donnée aléatoire, aucune date relative
calculée à la génération : les périodes s'expriment en jours autour d'un pivot
fixe (`JeuDeDonnees::jour()`), ce qui permet à un test d'affirmer qu'un créneau
est pris ou libre sans que le résultat dépende du jour où la suite tourne.

### Comptes

Tous partagent le mot de passe `JeuDeDonnees::MOT_DE_PASSE`. Les tests
fonctionnels s'authentifient réellement — ils appellent `/api/auth/connexion` et
utilisent le jeton obtenu, plutôt que de simuler un utilisateur connecté.

| Compte | Rôle | Raison d'être |
|---|---|---|
| `EMAIL_ADMIN` | `ROLE_ADMIN` | Habilitations maximales |
| `EMAIL_SUPERVISEUR` | `ROLE_SUPERVISEUR` | Pilote les dossiers |
| `EMAIL_COMPTABLE` | `ROLE_COMPTABLE` | Encaisse et facture |
| `EMAIL_COLLECTEUR` | `ROLE_AGENT_COLLECTEUR` | Exécute sur le terrain |
| `EMAIL_CHAUFFEUR` | `ROLE_CHAUFFEUR` | Conduit |
| `EMAIL_CHAUFFEUR_EN_CONGE` | `ROLE_CHAUFFEUR` | **Doit être écarté** des affectations |
| `EMAIL_CLIENT` | `ROLE_CLIENT` | Porte tous les dossiers |
| `EMAIL_CLIENT_SANS_DOSSIER` | `ROLE_CLIENT` | Espace vide, pas en erreur |
| `EMAIL_COMPTE_DESACTIVE` | `ROLE_SUPERVISEUR` | **N'obtient aucun jeton** |

Les trois derniers cas existent pour être refusés quelque part : c'est leur
seule utilité, et elle est essentielle.

### Parc et dossiers

Le parc compte un véhicule libre, un véhicule porteur d'une réservation ferme
(jours +10 à +12), et un véhicule en maintenance — jamais engageable, quelle que
soit la période.

Une demande concurrente vise le même véhicule aux mêmes dates que la
réservation ferme. Elle n'immobilise rien, mais la confirmer reviendrait à louer
deux fois la même voiture : c'est le scénario central de
`tests/Fonctionnel/Workflow/ReservationParcoursTest`.

Les dossiers du **client de comptoir** (`Entreprise Sikadi`, sans compte de
connexion) servent de témoin : aucun ne doit jamais apparaître dans l'espace
d'un autre client.

Les commandes Marché couvrent les trois situations financières : budget
partiellement consommé, budget dépassé, commande annulée.

---

## Ce qui est couvert

### Services financiers — `tests/Service/MarcheFinanceServiceTest`

La frontière entre l'argent du client et celui de l'agence. Le budget confié
n'est jamais un revenu, pas même entièrement dépensé ; les frais de service sont
l'unique produit du pôle. Voir `docs/finance-marche.md`.

Sont éprouvés en particulier : la monnaie à rendre qui ne devient jamais
négative, le dépassement de budget et son équation d'équilibre, la distinction
entre le montant à encaisser au comptoir et le coût final pour le client.

### Disponibilité — `tests/Service/VerificateurDisponibiliteTest`

La double réservation, véhicule comme chauffeur. La règle de chevauchement est
éprouvée sur `Periode`, où elle est définie ; sa transcription en SQL est
vérifiée à part.

Le pendant fonctionnel est dans `tests/Fonctionnel/Api/ReservationApiTest` :
c'est là qu'on vérifie que la règle tient réellement de bout en bout, HTTP et
SQL compris.

### Endpoints d'API — `tests/Fonctionnel/Api/`

| Fichier | Objet |
|---|---|
| `AuthentificationApiTest` | Connexion, inscription, profil, jeton contrefait |
| `CatalogueApiTest` | Accès anonyme, formules retirées, absence de fuite |
| `MarcheApiTest` | Périmètre client, bilan financier, dépôt |
| `ReservationApiTest` | Disponibilité, double réservation, chevauchement partiel |
| `CloisonnementApiTest` | Séparation des scopes client / agent |

### Workflows de statut — `tests/Fonctionnel/Workflow/`

Les trois machines à états parcourues par l'API, chaque étape franchie par le
compte qui en a réellement l'habilitation. Trois propriétés y sont vérifiées que
les tests unitaires de workflow ne peuvent pas atteindre :

- les **guards** sont branchés et appliquent leur habilitation ;
- le statut est **relu en base** après transition — donc réellement enregistré ;
- un refus produit un **409**, et n'écrit rien.

---

## Écrire un test fonctionnel

Hériter de `App\Tests\Fonctionnel\CasApi`, qui démarre le client, réinitialise la
base et fournit les gestes courants :

```php
final class MonTest extends CasApi
{
    public function testQuelqueChose(): void
    {
        $reponse = $this->requeteEnTantQue(
            JeuDeDonnees::EMAIL_CLIENT,
            'GET',
            '/api/marche/commandes',
        );

        $this->assertStatut(Response::HTTP_OK, $reponse);
        $this->assertNotEmpty($this->donnees($reponse)['commandes']);
    }
}
```

`assertStatut()` affiche le corps de la réponse en cas d'écart — sans quoi un
500 inattendu ne dit rien de plus qu'« attendu 200, obtenu 500 ».

`trouver()` relit une entité du jeu de données par un critère stable : les
références de fixtures ne survivent pas à la requête HTTP.

Après une transition, appeler `$this->em()->clear()` avant de relire une entité,
sinon c'est l'instance déjà en mémoire qui répond.
