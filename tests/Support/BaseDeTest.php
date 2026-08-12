<?php

namespace App\Tests\Support;

use Doctrine\Bundle\FixturesBundle\Loader\SymfonyFixturesLoader;
use Doctrine\Common\DataFixtures\Executor\ORMExecutor;
use Doctrine\Common\DataFixtures\Purger\ORMPurger;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Remise à zéro de la base entre deux tests fonctionnels.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  POURQUOI UN GABARIT PLUTÔT QU'UN RECHARGEMENT
 *
 *  Reconstruire le schéma et rejouer les fixtures avant chaque test est la
 *  méthode évidente, et la plus lente : une trentaine de tables créées puis
 *  peuplées, multipliées par le nombre de tests, se paient en dizaines de
 *  secondes.
 *
 *  La base de test étant un simple fichier SQLite, on procède autrement. Le
 *  schéma et les fixtures ne sont produits **qu'une fois** par exécution ; le
 *  fichier obtenu est conservé comme gabarit, et chaque test suivant se
 *  contente de le recopier par-dessus la base courante. Un `copy()` de
 *  quelques centaines de kilo-octets remplace des centaines de requêtes.
 *
 *  L'isolement est celui d'une base neuve : chaque test part exactement du
 *  jeu de données décrit par App\DataFixtures, quoi qu'ait écrit le test
 *  précédent.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * Le schéma est produit à partir des **métadonnées Doctrine**, et non des
 * migrations : celles-ci sont écrites pour MariaDB et ne s'appliqueraient pas
 * à SQLite. C'est un compromis assumé — la suite valide le modèle tel que le
 * code le décrit, pas le script de migration. La conformité des migrations au
 * modèle relève de `doctrine:schema:validate`, lancé contre MySQL.
 */
final class BaseDeTest
{
    /**
     * Le gabarit n'est bâti qu'une fois par processus PHPUnit. La propriété
     * est statique pour survivre à la destruction du cas de test, qui est
     * réinstancié à chaque méthode.
     */
    private static bool $gabaritPret = false;

    private function __construct()
    {
    }

    /**
     * Replace la base dans l'état décrit par les fixtures.
     *
     * À appeler après `createClient()` et avant toute requête : le conteneur
     * doit exister, mais la connexion ne doit pas encore avoir servi.
     */
    public static function reinitialiser(ContainerInterface $conteneur): void
    {
        /** @var EntityManagerInterface $em */
        $em = $conteneur->get('doctrine.orm.entity_manager');
        $connexion = $em->getConnection();

        $fichier = self::fichier($connexion);
        $gabarit = $fichier.'.gabarit';

        if (!self::$gabaritPret) {
            self::construireGabarit($conteneur, $em, $fichier, $gabarit);
            self::$gabaritPret = true;

            // Le gabarit vient d'être copié *depuis* la base courante : elle
            // est déjà dans l'état voulu, inutile de la réécrire.
            return;
        }

        // SQLite garde le fichier ouvert : on ferme avant de le remplacer,
        // la connexion se rouvrira d'elle-même à la requête suivante.
        $connexion->close();

        if (!@copy($gabarit, $fichier)) {
            throw new \RuntimeException(sprintf(
                'Impossible de restaurer la base de test depuis le gabarit « %s ».',
                $gabarit,
            ));
        }
    }

    /**
     * Oublie le gabarit. Utile à un test qui aurait modifié le schéma lui-même
     * — cas rare, mais qui rendrait le gabarit faux pour la suite.
     */
    public static function invaliderGabarit(): void
    {
        self::$gabaritPret = false;
    }

    private static function construireGabarit(
        ContainerInterface $conteneur,
        EntityManagerInterface $em,
        string $fichier,
        string $gabarit,
    ): void {
        $repertoire = \dirname($fichier);

        if (!is_dir($repertoire) && !@mkdir($repertoire, 0777, true) && !is_dir($repertoire)) {
            throw new \RuntimeException(sprintf('Répertoire de la base de test inaccessible : %s.', $repertoire));
        }

        $outil = new SchemaTool($em);
        $metadonnees = $em->getMetadataFactory()->getAllMetadata();

        if ([] === $metadonnees) {
            throw new \RuntimeException('Aucune entité Doctrine n\'a été trouvée : le schéma de test serait vide.');
        }

        // Repartir d'une base vide, y compris si un fichier traîne d'une
        // exécution précédente interrompue.
        $outil->dropSchema($metadonnees);
        $outil->createSchema($metadonnees);

        self::chargerFixtures($conteneur, $em);

        $em->getConnection()->close();

        if (!@copy($fichier, $gabarit)) {
            throw new \RuntimeException(sprintf(
                'Impossible d\'enregistrer le gabarit de la base de test dans « %s ».',
                $gabarit,
            ));
        }
    }

    private static function chargerFixtures(ContainerInterface $conteneur, EntityManagerInterface $em): void
    {
        /** @var SymfonyFixturesLoader $chargeur */
        $chargeur = $conteneur->get('doctrine.fixtures.loader');

        // Groupe « test » seulement.
        //
        // Le dépôt porte aussi un jeu de démonstration, bien plus fourni, qui
        // sert à peupler une base de développement (`--group=demo`). Le charger
        // ici fausserait tous les décomptes — « deux véhicules disponibles »,
        // « aucune commande pour ce client » — sur lesquels la suite s'appuie.
        $fixtures = $chargeur->getFixtures(['test']);

        if ([] === $fixtures) {
            throw new \RuntimeException(
                'Aucune fixture du groupe « test » n\'a été chargée : le jeu de données est vide. '
                .'Vérifier que DoctrineFixturesBundle est actif en environnement de test, '
                .'et que les fixtures déclarent bien getGroups() === [\'test\'].'
            );
        }

        // Le schéma vient d'être créé : il n'y a rien à purger, et le purgeur
        // ferait un tour de table inutile sur chaque table.
        $executeur = new ORMExecutor($em, new ORMPurger($em));
        $executeur->execute($fixtures, append: true);
    }

    /**
     * Chemin du fichier SQLite adossé à la connexion.
     */
    private static function fichier(Connection $connexion): string
    {
        $parametres = $connexion->getParams();
        $chemin = $parametres['path'] ?? null;

        if (!\is_string($chemin) || '' === $chemin) {
            throw new \RuntimeException(
                'La base de test n\'est pas un fichier SQLite. '
                .'Vérifier DATABASE_URL dans .env.test — voir la note de tête de cette classe.'
            );
        }

        return $chemin;
    }
}
