# Metho Services

Application web de gestion interne de **Metho Services**, entreprise organisée autour de trois pôles
d'activité : **Marché**, **Prestations** et **Location de véhicules**.

Le projet est une application web complète (rendu HTML côté serveur avec Twig, formulaires, sécurité),
et non une simple API.

---

## Les trois pôles

### 1. Pôle Marché
Suivi de l'activité commerciale liée aux marchés publics et privés :

- veille et enregistrement des appels d'offres ;
- constitution, dépôt et suivi des dossiers de candidature ;
- suivi d'exécution des marchés attribués (échéances, livrables, avenants) ;
- historique des attributions et des soumissionnaires.

Route d'entrée : `/marche` — `App\Controller\MarcheController`

### 2. Pôle Prestations
Gestion du catalogue de services et de leur réalisation :

- catalogue des prestations et grille tarifaire ;
- demandes clients, devis et bons de commande ;
- planification et suivi des interventions ;
- facturation et suivi des règlements.

Route d'entrée : `/prestations` — `App\Controller\PrestationController`

### 3. Pôle Location de véhicules
Gestion de la flotte et des contrats de location :

- parc de véhicules (état, documents, disponibilité) ;
- réservations et contrats de location ;
- états des lieux départ/retour ;
- entretien, assurances et échéances techniques.

Route d'entrée : `/location` — `App\Controller\LocationController`

---

## Stack technique

| Élément | Version / choix |
|---|---|
| PHP | 8.2+ |
| Framework | Symfony 6.4 LTS |
| Base de données | MariaDB 10.4 (XAMPP) |
| ORM | Doctrine ORM 3 + Doctrine Migrations |
| Templates | Twig |
| Formulaires / validation | Symfony Form + Validator |
| Sécurité | Symfony Security Bundle |
| Assets | AssetMapper (aucun build Node requis) |
| Outillage dev | MakerBundle, Web Profiler, Debug Bundle, PHPUnit |

---

## Structure du projet

```
metho-services/
├── assets/               # JS et CSS servis par AssetMapper
│   ├── app.js
│   └── styles/app.css
├── bin/console           # Console Symfony
├── config/
│   ├── packages/         # Configuration des bundles (doctrine, security, twig…)
│   └── routes/
├── migrations/           # Migrations Doctrine
├── public/               # Racine web (index.php, .htaccess)
├── src/
│   ├── Controller/       # HomeController + un contrôleur par pôle
│   ├── Entity/           # Entités Doctrine
│   ├── Form/             # Types de formulaires
│   ├── Repository/       # Repositories Doctrine
│   └── Service/          # Services métier
├── templates/
│   ├── base.html.twig    # Layout commun (en-tête, navigation, flash, pied de page)
│   ├── home/
│   ├── marche/
│   ├── prestation/
│   └── location/
├── tests/                # Tests unitaires, et tests/Fonctionnel/ bout en bout
├── translations/
└── var/                  # Cache et logs (non versionné)
```

---

## Installation

Prérequis : PHP 8.2+, Composer, MariaDB/MySQL (XAMPP), Git.

```bash
git clone <url-du-depot> metho-services
cd metho-services
composer install
```

### Configuration de la base de données

La connexion par défaut est définie dans `.env` :

```dotenv
DATABASE_URL="mysql://root:@127.0.0.1:3306/metho_services?serverVersion=mariadb-10.4.32&charset=utf8mb4"
```

Ne modifiez pas `.env` pour vos identifiants locaux : créez un fichier `.env.local`
(non versionné) qui surcharge la variable.

> **Note poste de développement actuel** : le port 3306 est occupé par le service Windows
> `MySQL97` (MySQL 9.7.1), et non par MariaDB de XAMPP. Le fichier `.env.local` pointe donc
> sur ce serveur avec `serverVersion=9.7.1`. Pour utiliser réellement MariaDB, arrêtez le
> service `MySQL97`, démarrez MySQL depuis le panneau XAMPP, puis remettez
> `serverVersion=mariadb-10.4.32` dans `.env.local`.

Puis :

```bash
php bin/console doctrine:database:create
php bin/console doctrine:migrations:migrate
```

### Lancer l'application

Avec le serveur PHP intégré :

```bash
php -S 127.0.0.1:8000 -t public
```

L'application est accessible sur <http://127.0.0.1:8000>.

Sous XAMPP, le projet étant placé dans `htdocs/`, il est également accessible via
<http://localhost/metho-services/public/> (un `.htaccess` est fourni dans `public/`).
Pour un usage réel, configurez un VirtualHost dont le `DocumentRoot` pointe sur `public/`.

---

## Commandes utiles

```bash
php bin/console cache:clear            # Vider le cache
php bin/console debug:router           # Lister les routes
php bin/console make:entity            # Créer / modifier une entité
php bin/console make:controller        # Créer un contrôleur
php bin/console make:form              # Créer un formulaire
php bin/console make:user              # Créer l'entité utilisateur (authentification)
php bin/console make:migration         # Générer une migration
php bin/console doctrine:migrations:migrate
```

### Tests

```bash
php vendor/bin/phpunit                       # Toute la suite
php vendor/bin/phpunit --testsuite unit      # Logique isolée, ~1 s
php vendor/bin/phpunit --testsuite fonctionnels  # Pile HTTP complète, ~20 s
```

La suite tourne sur une base SQLite recréée à chaque exécution : aucun serveur
de bases de données à préparer. Le jeu de données de test vit dans
`src/DataFixtures/`. Voir **[docs/tests.md](docs/tests.md)**.

---

## Sécurité

Le `SecurityBundle` est installé et configuré avec un provider en mémoire par défaut
(`config/packages/security.yaml`). L'authentification applicative reste à mettre en place :

```bash
php bin/console make:user          # entité User + provider Doctrine
php bin/console make:auth          # formulaire de connexion
```

---

## Environnements

| Fichier | Rôle |
|---|---|
| `.env` | valeurs par défaut, **versionné** — aucun secret |
| `.env.local` | surcharges locales, **non versionné** |
| `.env.test` | valeurs utilisées par les tests — base SQLite autonome |

En production : `APP_ENV=prod`, puis `composer install --no-dev --optimize-autoloader`
et `php bin/console cache:clear`.

---

## Mise en ligne

Le site est servi par <http://metho-services.31.207.39.182.nip.io>. La procédure complète —
VirtualHost, base, clés JWT, assets, publication des applications mobiles et passage en
HTTPS — est décrite dans **[docs/deploiement.md](docs/deploiement.md)**.

```bash
# sur le serveur, à chaque mise à jour
git pull && ./deploiement/mise_en_ligne.sh
```

```powershell
# sur le poste, quand les applications mobiles changent
cd mobile ; .\construire_apk.ps1 ; .\deployer_web.ps1 -Cible production
cd .. ; .\deploiement\transferer.ps1
```

Les binaires Android sont ensuite proposés sur `/telechargements` (page publique) et suivis
dans le back office, sous **Outils → Applications mobiles**.
