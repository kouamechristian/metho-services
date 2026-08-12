<?php

namespace App\Tests\Fonctionnel\Site;

use App\DataFixtures\JeuDeDonnees;
use App\Entity\User;
use App\Tests\Fonctionnel\CasApi;
use Symfony\Component\HttpFoundation\Response;

/**
 * La connexion, à la racine du site.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  CE QUE CES TESTS GARDENT
 *
 *  Connexion et déconnexion vivaient sous `/admin`, du temps où seul le
 *  personnel se connectait. Les en sortir a touché le pare-feu, le contrôle
 *  d'accès et une dizaine de liens : c'est le genre de déménagement dont on
 *  ne voit les oublis qu'en production, sous la forme d'un client qui ne
 *  parvient plus à entrer.
 *
 *  Sont donc vérifiés, en plus du parcours nominal :
 *
 *   • les **deux publics** entrent par la même porte et sortent chacun chez
 *     soi — un client sur son espace, un collaborateur sur le tableau de bord ;
 *   • les **anciennes adresses** redirigent, plutôt que de rendre un 404 ;
 *   • la déconnexion fonctionne **pour un client**, ce qui n'était pas le cas
 *     tant que son chemin commençait par `/admin` (le contrôle d'accès
 *     s'applique avant l'écouteur de déconnexion, et rendait un 403).
 * ═════════════════════════════════════════════════════════════════════════
 */
final class ConnexionTest extends CasApi
{
    // -----------------------------------------------------------------
    //  La page
    // -----------------------------------------------------------------

    public function testLaPageDeConnexionEstOuverteAuxAnonymes(): void
    {
        $this->client->request('GET', '/connexion');

        $this->assertStatut(Response::HTTP_OK, $this->client->getResponse());
    }

    /**
     * Le bouton « Mon Compte » du site public est la porte d'entrée des
     * clients : il ne doit plus mener à une adresse d'administration.
     */
    public function testLeSitePublicMeneALaConnexionEtNonAUneAdresseDAdministration(): void
    {
        $page = $this->client->request('GET', '/');

        self::assertGreaterThan(
            0,
            $page->filter('nav a[href="/connexion"]')->count(),
            'Le bouton « Mon Compte » doit mener à /connexion.',
        );
        self::assertSame(
            0,
            $page->filter('a[href^="/admin"]')->count(),
            'Aucun lien du site public ne doit pointer vers /admin.',
        );
    }

    // -----------------------------------------------------------------
    //  Les deux publics
    // -----------------------------------------------------------------

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function comptesEtDestinations(): iterable
    {
        yield 'client' => [JeuDeDonnees::EMAIL_CLIENT, '/espace-client'];
        yield 'administrateur' => [JeuDeDonnees::EMAIL_ADMIN, '/admin'];
        yield 'comptable' => [JeuDeDonnees::EMAIL_COMPTABLE, '/admin'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('comptesEtDestinations')]
    public function testChacunEstOrienteVersSonEspace(string $email, string $destination): void
    {
        $page = $this->client->request('GET', '/connexion');
        $formulaire = $page->filter('form')->form();
        $formulaire['email'] = $email;
        $formulaire['password'] = JeuDeDonnees::MOT_DE_PASSE;

        $this->client->submit($formulaire);

        $this->assertResponseRedirects($destination);
    }

    public function testUnCompteDesactiveNEntrePas(): void
    {
        $page = $this->client->request('GET', '/connexion');
        $formulaire = $page->filter('form')->form();
        $formulaire['email'] = JeuDeDonnees::EMAIL_COMPTE_DESACTIVE;
        $formulaire['password'] = JeuDeDonnees::MOT_DE_PASSE;

        $this->client->submit($formulaire);

        $this->assertResponseRedirects('/connexion');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function comptesDejaConnectes(): iterable
    {
        yield 'client' => [JeuDeDonnees::EMAIL_CLIENT, '/espace-client'];
        yield 'administrateur' => [JeuDeDonnees::EMAIL_ADMIN, '/admin'];
    }

    /**
     * Quelqu'un de déjà connecté n'a rien à faire sur le formulaire — et un
     * client renvoyé sur le tableau de bord s'y verrait refuser l'accès, ce
     * qui serait correct mais incompréhensible.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('comptesDejaConnectes')]
    public function testUnVisiteurDejaConnecteEstOrienteEtNonReinvite(
        string $email,
        string $destination,
    ): void {
        $this->client->loginUser($this->trouver(User::class, ['email' => $email]));

        $this->client->request('GET', '/connexion');

        $this->assertResponseRedirects($destination);
    }

    // -----------------------------------------------------------------
    //  La déconnexion
    // -----------------------------------------------------------------

    /**
     * @return iterable<string, array{string}>
     */
    public static function comptesQuiSeDeconnectent(): iterable
    {
        yield 'client' => [JeuDeDonnees::EMAIL_CLIENT];
        yield 'administrateur' => [JeuDeDonnees::EMAIL_ADMIN];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('comptesQuiSeDeconnectent')]
    public function testChacunPeutSeDeconnecter(string $email): void
    {
        $this->client->loginUser($this->trouver(User::class, ['email' => $email]));

        $this->client->request('GET', '/deconnexion');

        $this->assertResponseRedirects('/connexion');

        // La session est réellement close : l'espace client renvoie à l'entrée.
        $this->client->request('GET', '/espace-client');

        $this->assertResponseRedirects('http://localhost/connexion');
    }

    // -----------------------------------------------------------------
    //  Les anciennes adresses
    // -----------------------------------------------------------------

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function anciennesAdresses(): iterable
    {
        yield 'connexion' => ['/admin/connexion', '/connexion'];
        yield 'déconnexion' => ['/admin/deconnexion', '/deconnexion'];
    }

    /**
     * Une adresse de connexion se note, se met en signet et se transmet :
     * c'est celle qu'il ne faut pas casser en déménageant.
     *
     * La redirection est éprouvée sur un **collaborateur connecté**, et ce
     * n'est pas un détail : pour un anonyme, la règle `^/admin` renverrait
     * elle aussi vers `/connexion`, et le test passerait sans que la
     * redirection existe. C'est ce qu'il faisait avant d'être corrigé.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('anciennesAdresses')]
    public function testLAncienneAdresseRedirigeVersLaNouvelle(string $ancienne, string $nouvelle): void
    {
        $this->client->loginUser($this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_ADMIN]));

        $this->client->request('GET', $ancienne);

        $this->assertResponseRedirects($nouvelle);
    }

    /**
     * Et pour un anonyme, l'ancienne adresse de connexion doit aboutir sur la
     * nouvelle, quel que soit le mécanisme qui l'y mène.
     */
    public function testUnAnonymeSurLAncienneAdresseArriveSurLaConnexion(): void
    {
        $this->client->request('GET', '/admin/connexion');

        $this->assertResponseRedirects('/connexion');
    }

    public function testEnSuivantLaRedirectionOnArriveSurLaConnexion(): void
    {
        $this->client->request('GET', '/admin/connexion');
        $this->client->followRedirect();

        $this->assertStatut(Response::HTTP_OK, $this->client->getResponse());
        self::assertGreaterThan(
            0,
            $this->client->getCrawler()->filter('input[name="email"]')->count(),
            'La redirection doit aboutir sur le formulaire de connexion.',
        );
    }

    // -----------------------------------------------------------------
    //  Le back office reste fermé
    // -----------------------------------------------------------------

    /**
     * Le déménagement ne devait rien ouvrir : `^/admin` exige toujours
     * BACKOFFICE_ACCESS, et un client n'en a pas.
     */
    public function testUnClientNAccedePasAuBackOffice(): void
    {
        $this->client->loginUser($this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_CLIENT]));

        $this->client->request('GET', '/admin');

        $this->assertStatut(Response::HTTP_FORBIDDEN, $this->client->getResponse());
    }

    public function testUnAnonymeQuiVeutLeBackOfficeEstEnvoyeSeConnecter(): void
    {
        $this->client->request('GET', '/admin');

        $this->assertResponseRedirects('http://localhost/connexion');
    }
}
