<?php

namespace App\Tests\Fonctionnel\Site;

use App\DataFixtures\JeuDeDonnees;
use App\Entity\User;
use App\Security\Google\IdentiteGoogle;
use App\Service\InscriptionClient;
use App\Tests\Fonctionnel\CasApi;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Définition et changement du mot de passe depuis l'espace client.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  CE QUE CES TESTS GARDENT
 *
 *  Deux garanties, de natures différentes.
 *
 *  **Un compte venu de Google doit pouvoir s'affranchir de Google.** Sans cet
 *  écran, perdre l'accès à son compte Google revenait à perdre celui-ci. Le
 *  test vérifie qu'après définition, la connexion par mot de passe fonctionne
 *  réellement — pas seulement que la colonne a changé.
 *
 *  **Une session ouverte ne suffit pas à confisquer un compte.** Le mot de
 *  passe actuel est exigé de qui en a un, et un mauvais est refusé sans rien
 *  écrire. C'est le seul rempart contre un téléphone laissé sur une table.
 * ═════════════════════════════════════════════════════════════════════════
 */
final class MotDePasseClientTest extends CasApi
{
    private const NOUVEAU = 'un-mot-de-passe-solide';

    private function hasheur(): UserPasswordHasherInterface
    {
        /** @var UserPasswordHasherInterface $hasheur */
        $hasheur = static::getContainer()->get(UserPasswordHasherInterface::class);

        return $hasheur;
    }

    /**
     * Un compte créé par Google : aucune empreinte de mot de passe.
     */
    private function compteGoogle(): User
    {
        /** @var InscriptionClient $inscription */
        $inscription = static::getContainer()->get(InscriptionClient::class);

        $client = $inscription->inscrireParGoogle(
            new IdentiteGoogle(
                sub: '117000000000000000042',
                email: 'venue.de.google@gmail.com',
                prenom: 'Awa',
                nom: 'Kouassi',
            ),
            ['telephone' => '+225 07 88 77 66 55', 'lieuHabitation' => 'Cocody Angré, Abidjan'],
        );

        return $client->getUser();
    }

    /**
     * @param array<string, string> $champs
     */
    private function soumettre(array $champs): void
    {
        $page = $this->client->request('GET', '/espace-client/mot-de-passe');
        $formulaire = $page->filter('form')->form();

        foreach ($champs as $nom => $valeur) {
            $formulaire[$nom] = $valeur;
        }

        $this->client->submit($formulaire);
    }

    // -----------------------------------------------------------------
    //  L'accès
    // -----------------------------------------------------------------

    public function testUnAnonymeNAtteintPasLEcran(): void
    {
        $this->client->request('GET', '/espace-client/mot-de-passe');

        $this->assertResponseRedirects(
            'http://localhost/connexion',
            null,
            'L\'écran est derrière l\'habilitation de l\'espace client.',
        );
    }

    public function testLEspaceClientMeneALEcran(): void
    {
        $this->client->loginUser($this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_CLIENT]));

        $page = $this->client->request('GET', '/espace-client');

        self::assertGreaterThan(
            0,
            $page->filter('a[href="/espace-client/mot-de-passe"]')->count(),
            'L\'espace client doit mener à la gestion du mot de passe.',
        );
    }

    // -----------------------------------------------------------------
    //  Le compte venu de Google : définir un premier mot de passe
    // -----------------------------------------------------------------

    /**
     * Sans mot de passe, il n'y en a aucun à confirmer : exiger « l'actuel »
     * serait une impasse.
     */
    public function testUnCompteGoogleNeSeVoitPasDemanderSonMotDePasseActuel(): void
    {
        $this->client->loginUser($this->compteGoogle());

        $page = $this->client->request('GET', '/espace-client/mot-de-passe');

        $this->assertStatut(Response::HTTP_OK, $this->client->getResponse());
        self::assertSame(
            0,
            $page->filter('input[name="mot_de_passe[actuel]"]')->count(),
            'Le champ « mot de passe actuel » n\'a pas lieu d\'être.',
        );
    }

    public function testUnCompteGoogleDefinitSonMotDePasse(): void
    {
        $compte = $this->compteGoogle();
        self::assertFalse($compte->aUnMotDePasse(), 'Prérequis : le compte n\'en a pas.');

        $this->client->loginUser($compte);
        $this->soumettre([
            'mot_de_passe[nouveau][first]' => self::NOUVEAU,
            'mot_de_passe[nouveau][second]' => self::NOUVEAU,
        ]);

        $this->assertResponseRedirects('/espace-client');

        $this->em()->clear();

        $relu = $this->trouver(User::class, ['email' => 'venue.de.google@gmail.com']);

        self::assertTrue($relu->aUnMotDePasse());
        self::assertTrue(
            $this->hasheur()->isPasswordValid($relu, self::NOUVEAU),
            'Le mot de passe enregistré doit être celui qui a été choisi.',
        );
    }

    /**
     * Le test qui compte : après définition, la connexion par mot de passe
     * fonctionne réellement. Vérifier la colonne ne prouverait pas qu'on peut
     * entrer.
     */
    public function testApresDefinitionLaConnexionParMotDePasseFonctionne(): void
    {
        $this->client->loginUser($this->compteGoogle());
        $this->soumettre([
            'mot_de_passe[nouveau][first]' => self::NOUVEAU,
            'mot_de_passe[nouveau][second]' => self::NOUVEAU,
        ]);

        // On repart d'un visiteur anonyme, puis on se connecte pour de bon.
        $this->client->getCookieJar()->clear();

        $page = $this->client->request('GET', '/connexion');
        $formulaire = $page->filter('form')->form();
        $formulaire['email'] = 'venue.de.google@gmail.com';
        $formulaire['password'] = self::NOUVEAU;
        $this->client->submit($formulaire);

        $this->assertResponseRedirects('/espace-client');
    }

    /**
     * Le compte Google reste un compte Google : définir un mot de passe
     * ajoute une porte, il n'en ferme aucune.
     */
    public function testDefinirUnMotDePasseNeRompPasLeLienGoogle(): void
    {
        $this->client->loginUser($this->compteGoogle());
        $this->soumettre([
            'mot_de_passe[nouveau][first]' => self::NOUVEAU,
            'mot_de_passe[nouveau][second]' => self::NOUVEAU,
        ]);

        $this->em()->clear();

        self::assertSame(
            '117000000000000000042',
            $this->trouver(User::class, ['email' => 'venue.de.google@gmail.com'])->getGoogleId(),
        );
    }

    /**
     * Le client ne doit pas être déconnecté par l'écran qui vient de le
     * servir. C'est le piège de ce parcours : User::isEqualTo() compare le mot
     * de passe, et la session cesse de correspondre dès qu'il change.
     */
    public function testLeClientResteConnecteApresAvoirDefiniSonMotDePasse(): void
    {
        $this->client->loginUser($this->compteGoogle());
        $this->soumettre([
            'mot_de_passe[nouveau][first]' => self::NOUVEAU,
            'mot_de_passe[nouveau][second]' => self::NOUVEAU,
        ]);

        $this->client->followRedirect();

        $this->assertStatut(
            Response::HTTP_OK,
            $this->client->getResponse(),
            'Le client doit rester dans son espace, pas être renvoyé à la connexion.',
        );
    }

    // -----------------------------------------------------------------
    //  Le compte ordinaire : changer son mot de passe
    // -----------------------------------------------------------------

    public function testUnCompteOrdinaireChangeSonMotDePasse(): void
    {
        $this->client->loginUser($this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_CLIENT]));

        $this->soumettre([
            'mot_de_passe[actuel]' => JeuDeDonnees::MOT_DE_PASSE,
            'mot_de_passe[nouveau][first]' => self::NOUVEAU,
            'mot_de_passe[nouveau][second]' => self::NOUVEAU,
        ]);

        $this->assertResponseRedirects('/espace-client');

        $this->em()->clear();

        $relu = $this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_CLIENT]);

        self::assertTrue($this->hasheur()->isPasswordValid($relu, self::NOUVEAU));
        self::assertFalse(
            $this->hasheur()->isPasswordValid($relu, JeuDeDonnees::MOT_DE_PASSE),
            'L\'ancien mot de passe ne doit plus ouvrir le compte.',
        );
    }

    /**
     * Le rempart contre le téléphone laissé sur une table.
     */
    public function testUnMotDePasseActuelErroneNeChangeRien(): void
    {
        $this->client->loginUser($this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_CLIENT]));

        $this->soumettre([
            'mot_de_passe[actuel]' => 'ce-n-est-pas-le-bon',
            'mot_de_passe[nouveau][first]' => self::NOUVEAU,
            'mot_de_passe[nouveau][second]' => self::NOUVEAU,
        ]);

        $this->assertStatut(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse());

        $this->em()->clear();

        self::assertTrue(
            $this->hasheur()->isPasswordValid(
                $this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_CLIENT]),
                JeuDeDonnees::MOT_DE_PASSE,
            ),
            'Le mot de passe ne doit pas avoir changé.',
        );
    }

    public function testLeMotDePasseActuelEstExigeDeQuiEnAUn(): void
    {
        $this->client->loginUser($this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_CLIENT]));

        $page = $this->client->request('GET', '/espace-client/mot-de-passe');

        self::assertSame(
            1,
            $page->filter('input[name="mot_de_passe[actuel]"]')->count(),
        );
    }

    // -----------------------------------------------------------------
    //  Ce qui est refusé dans les deux cas
    // -----------------------------------------------------------------

    /**
     * Le seuil est celui d'InscriptionClient : il n'y en a qu'un dans
     * l'application, et l'espace client ne doit pas l'assouplir.
     */
    public function testUnMotDePasseTropCourtEstRefuse(): void
    {
        $compte = $this->compteGoogle();
        $this->client->loginUser($compte);

        $this->soumettre([
            'mot_de_passe[nouveau][first]' => 'court',
            'mot_de_passe[nouveau][second]' => 'court',
        ]);

        $this->em()->clear();

        self::assertFalse(
            $this->trouver(User::class, ['email' => 'venue.de.google@gmail.com'])->aUnMotDePasse(),
            'Un mot de passe trop court ne doit rien enregistrer.',
        );
    }

    public function testDeuxSaisiesDiscordantesSontRefusees(): void
    {
        $this->client->loginUser($this->compteGoogle());

        $this->soumettre([
            'mot_de_passe[nouveau][first]' => self::NOUVEAU,
            'mot_de_passe[nouveau][second]' => 'tout-autre-chose',
        ]);

        $this->em()->clear();

        self::assertFalse(
            $this->trouver(User::class, ['email' => 'venue.de.google@gmail.com'])->aUnMotDePasse(),
        );
    }

    /**
     * Le jeton CSRF du composant Formulaire doit être présent : cet écran
     * change une identité, il ne doit pas être soumissible depuis ailleurs.
     */
    public function testLeFormulairePorteSonJetonCsrf(): void
    {
        $this->client->loginUser($this->compteGoogle());

        $page = $this->client->request('GET', '/espace-client/mot-de-passe');

        self::assertGreaterThan(0, $page->filter('input[name="mot_de_passe[_token]"]')->count());
    }
}
