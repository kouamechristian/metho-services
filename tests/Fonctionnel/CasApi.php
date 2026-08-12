<?php

namespace App\Tests\Fonctionnel;

use App\DataFixtures\JeuDeDonnees;
use App\Tests\Support\BaseDeTest;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Socle des tests fonctionnels de l'API.
 *
 * Ces tests passent par la pile HTTP complète : routage, pare-feu, sérialisation
 * et base de données réelles. Rien n'y est simulé — c'est précisément leur
 * raison d'être, les tests unitaires du dossier `tests/` couvrant déjà la
 * logique isolée.
 *
 * Les jetons sont obtenus en appelant réellement `/api/auth/connexion`, et non
 * fabriqués à la main : le scope inscrit dans le jeton, la vérification du
 * compte désactivé et le format de la réponse sont ainsi éprouvés du même
 * coup.
 */
abstract class CasApi extends WebTestCase
{
    protected KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();

        // Une adresse IP par test.
        //
        // Les formulaires publics sont protégés par une limitation de débit
        // (cinq dépôts par heure et par adresse — voir rate_limiter.yaml), dont
        // le compteur vit dans le cache et **survit** à la remise à zéro de la
        // base. Sans cette précaution, les tests se compteraient les uns les
        // autres comme un même visiteur trop insistant, et le premier d'entre
        // eux à dépasser le seuil ferait échouer les suivants — selon l'ordre
        // d'exécution, donc de façon imprévisible.
        //
        // Chaque cas de test se présente donc comme un visiteur distinct, ce
        // qu'il est. L'adresse est dérivée du nom du test : stable d'une
        // exécution à l'autre, ce qui garde les échecs reproductibles.
        $this->client = static::createClient([], ['REMOTE_ADDR' => $this->adresseDuTest()]);

        // Une exception d'API doit produire une réponse JSON, pas remonter
        // dans PHPUnit : c'est le comportement de production qu'on teste.
        $this->client->catchExceptions(true);

        BaseDeTest::reinitialiser(static::getContainer());
    }

    /**
     * Adresse IP propre au test courant, dans le bloc de documentation
     * 198.51.100.0/24 (RFC 5737) — réservé aux exemples, jamais routé.
     */
    private function adresseDuTest(): string
    {
        $empreinte = crc32(static::class.'::'.$this->name());

        return sprintf('198.51.100.%d', $empreinte % 254 + 1);
    }

    // -----------------------------------------------------------------
    //  Authentification
    // -----------------------------------------------------------------

    /**
     * Jeton d'accès pour l'adresse indiquée, obtenu par une vraie connexion.
     */
    protected function jeton(string $email, string $motDePasse = JeuDeDonnees::MOT_DE_PASSE): string
    {
        $reponse = $this->requete('POST', '/api/auth/connexion', [
            'email' => $email,
            'motDePasse' => $motDePasse,
        ]);

        self::assertSame(
            Response::HTTP_OK,
            $reponse->getStatusCode(),
            sprintf('La connexion de %s a échoué : %s', $email, (string) $reponse->getContent()),
        );

        $charge = $this->donnees($reponse);

        self::assertArrayHasKey('token', $charge, 'La réponse de connexion ne porte aucun jeton.');
        self::assertIsString($charge['token']);

        return $charge['token'];
    }

    /**
     * Requête authentifiée en tant que le compte indiqué.
     *
     * @param array<string, mixed>|null $corps
     */
    protected function requeteEnTantQue(
        string $email,
        string $methode,
        string $chemin,
        ?array $corps = null,
    ): Response {
        return $this->requete($methode, $chemin, $corps, $this->jeton($email));
    }

    // -----------------------------------------------------------------
    //  Requêtes
    // -----------------------------------------------------------------

    /**
     * @param array<string, mixed>|null $corps envoyé en JSON s'il est fourni
     */
    protected function requete(
        string $methode,
        string $chemin,
        ?array $corps = null,
        ?string $jeton = null,
    ): Response {
        $entetes = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        if (null !== $jeton) {
            $entetes['HTTP_AUTHORIZATION'] = 'Bearer '.$jeton;
        }

        $this->client->request(
            $methode,
            $chemin,
            server: $entetes,
            content: null !== $corps ? (string) json_encode($corps) : null,
        );

        return $this->client->getResponse();
    }

    // -----------------------------------------------------------------
    //  Lecture des réponses
    // -----------------------------------------------------------------

    /**
     * Corps de la réponse décodé, en exigeant que ce soit bien du JSON.
     *
     * @return array<array-key, mixed>
     */
    protected function donnees(Response $reponse): array
    {
        $contenu = (string) $reponse->getContent();
        $decode = json_decode($contenu, true);

        self::assertIsArray(
            $decode,
            sprintf('La réponse n\'est pas un document JSON : %s', mb_substr($contenu, 0, 400)),
        );

        return $decode;
    }

    /**
     * Vérifie le code de statut en affichant le corps en cas d'écart — sans
     * quoi un 500 inattendu ne dit rien de plus qu'« attendu 200, obtenu 500 ».
     */
    protected function assertStatut(int $attendu, Response $reponse, string $message = ''): void
    {
        self::assertSame(
            $attendu,
            $reponse->getStatusCode(),
            trim($message."\nCorps de la réponse : ".mb_substr((string) $reponse->getContent(), 0, 800)),
        );
    }

    // -----------------------------------------------------------------
    //  Accès aux entités
    // -----------------------------------------------------------------

    protected function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine.orm.entity_manager');

        return $em;
    }

    /**
     * Identifiant d'un dossier du jeu de données, retrouvé par son nom.
     *
     * Les fixtures ne conservent pas leurs références d'une requête à
     * l'autre : on relit donc l'entité en base, par un critère stable.
     *
     * @template T of object
     *
     * @param class-string<T>      $classe
     * @param array<string, mixed> $criteres
     *
     * @return T
     */
    protected function trouver(string $classe, array $criteres): object
    {
        $entite = $this->em()->getRepository($classe)->findOneBy($criteres);

        self::assertNotNull($entite, sprintf(
            'Le jeu de données ne contient aucun %s correspondant à %s.',
            $classe,
            json_encode($criteres),
        ));

        return $entite;
    }
}
