<?php

namespace App\Tests\Fonctionnel\Api;

use App\DataFixtures\JeuDeDonnees;
use App\Tests\Fonctionnel\CasApi;
use Symfony\Component\HttpFoundation\Response;

/**
 * Porte d'entrée de l'API : obtention d'un jeton, inscription, profil.
 *
 * C'est le premier endroit où une régression se paie cher — une application
 * mobile qui ne peut plus se connecter n'a plus accès à rien.
 */
final class AuthentificationApiTest extends CasApi
{
    // -----------------------------------------------------------------
    //  Connexion
    // -----------------------------------------------------------------

    public function testUneConnexionValideDelivreUnCoupleDeJetons(): void
    {
        $reponse = $this->requete('POST', '/api/auth/connexion', [
            'email' => JeuDeDonnees::EMAIL_CLIENT,
            'motDePasse' => JeuDeDonnees::MOT_DE_PASSE,
        ]);

        $this->assertStatut(Response::HTTP_OK, $reponse);

        $charge = $this->donnees($reponse);

        $this->assertArrayHasKey('token', $charge);
        $this->assertNotSame('', $charge['token']);

        // Le jeton d'accès expire vite : sans jeton de renouvellement,
        // l'application obligerait à ressaisir le mot de passe tous les quarts
        // d'heure.
        $this->assertArrayHasKey('refresh_token', $charge);
        $this->assertNotSame('', $charge['refresh_token']);
    }

    public function testUnMotDePasseErroneNeDelivreAucunJeton(): void
    {
        $reponse = $this->requete('POST', '/api/auth/connexion', [
            'email' => JeuDeDonnees::EMAIL_CLIENT,
            'motDePasse' => 'ce-n-est-pas-le-bon',
        ]);

        $this->assertStatut(Response::HTTP_UNAUTHORIZED, $reponse);
        $this->assertStringNotContainsString('token', (string) $reponse->getContent());
    }

    public function testUnCompteInconnuEstRefuseCommeUnMotDePasseErrone(): void
    {
        $reponse = $this->requete('POST', '/api/auth/connexion', [
            'email' => 'personne@nulle-part.test',
            'motDePasse' => JeuDeDonnees::MOT_DE_PASSE,
        ]);

        // Même code et même message qu'un mot de passe erroné : distinguer les
        // deux révélerait quelles adresses ont un compte.
        $this->assertStatut(Response::HTTP_UNAUTHORIZED, $reponse);
    }

    /**
     * Le compte existe, le mot de passe est le bon, et pourtant rien n'est
     * délivré : c'est tout l'objet de UserChecker. Un collaborateur parti ne
     * doit pas pouvoir rouvrir l'application.
     */
    public function testUnCompteDesactiveNObtientAucunJeton(): void
    {
        $reponse = $this->requete('POST', '/api/auth/connexion', [
            'email' => JeuDeDonnees::EMAIL_COMPTE_DESACTIVE,
            'motDePasse' => JeuDeDonnees::MOT_DE_PASSE,
        ]);

        $this->assertStatut(Response::HTTP_UNAUTHORIZED, $reponse);
    }

    // -----------------------------------------------------------------
    //  Profil
    // -----------------------------------------------------------------

    public function testLeProfilExposeLeCompteSaFicheClientEtSesScopes(): void
    {
        $reponse = $this->requeteEnTantQue(JeuDeDonnees::EMAIL_CLIENT, 'GET', '/api/moi');

        $this->assertStatut(Response::HTTP_OK, $reponse);

        $charge = $this->donnees($reponse);

        $this->assertSame(JeuDeDonnees::EMAIL_CLIENT, $charge['utilisateur']['email'] ?? null);

        // Un client a une fiche client et pas de fiche agent : c'est ce couple
        // qui dit à l'application mobile quels écrans ouvrir.
        $this->assertNotNull($charge['client'] ?? null, 'Un client doit voir sa fiche client.');
        $this->assertArrayHasKey('agent', $charge);
        $this->assertNull($charge['agent'], 'Un client n\'a pas de fiche agent.');

        $this->assertSame(['client'], $charge['scopes'] ?? null);
    }

    public function testLeProfilDUnAgentPorteLeScopeAgentEtSaFicheAgent(): void
    {
        $reponse = $this->requeteEnTantQue(JeuDeDonnees::EMAIL_COLLECTEUR, 'GET', '/api/moi');

        $this->assertStatut(Response::HTTP_OK, $reponse);

        $charge = $this->donnees($reponse);

        $this->assertSame(['agent'], $charge['scopes'] ?? null);
        $this->assertNotNull($charge['agent'] ?? null, 'Un collecteur doit voir sa fiche agent.');
        $this->assertArrayHasKey('client', $charge);
        $this->assertNull($charge['client'], 'Un collecteur n\'est pas client.');
    }

    public function testLeProfilEstRefuseSansJeton(): void
    {
        $reponse = $this->requete('GET', '/api/moi');

        $this->assertStatut(Response::HTTP_UNAUTHORIZED, $reponse);
    }

    public function testUnJetonContrefaitEstRefuse(): void
    {
        $jeton = $this->jeton(JeuDeDonnees::EMAIL_CLIENT);

        // On altère la signature sans toucher aux revendications : c'est
        // exactement ce que tenterait quelqu'un qui voudrait s'attribuer un
        // rôle ou un scope.
        $reponse = $this->requete('GET', '/api/moi', jeton: $jeton.'xyz');

        $this->assertStatut(Response::HTTP_UNAUTHORIZED, $reponse);
    }

    // -----------------------------------------------------------------
    //  Inscription
    // -----------------------------------------------------------------

    public function testUneInscriptionCreeLeCompteSaFicheClientEtDelivreLesJetons(): void
    {
        $reponse = $this->requete('POST', '/api/auth/inscription', [
            'email' => 'nouvelle.cliente@exemple.test',
            'motDePasse' => 'un-mot-de-passe-assez-long',
            'nom' => 'Bakayoko',
            'prenom' => 'Salimata',
            'telephone' => '+225 07 11 22 33 44',
            'lieuHabitation' => 'Marcory Résidentiel, Abidjan',
        ]);

        $this->assertStatut(Response::HTTP_CREATED, $reponse);

        $charge = $this->donnees($reponse);

        // Inscription et connexion en un appel : faire ressaisir des
        // identifiants qu'on vient de choisir n'apporterait rien.
        $this->assertArrayHasKey('token', $charge);
        $this->assertArrayHasKey('refresh_token', $charge);
        $this->assertNotNull($charge['client'] ?? null);
        $this->assertSame('nouvelle.cliente@exemple.test', $charge['utilisateur']['email'] ?? null);
    }

    /**
     * Le rôle demandé dans la requête ne doit pas être lu : sans quoi
     * n'importe qui s'inscrirait administrateur.
     */
    public function testUneInscriptionNAccordeQueLeRoleClientMemeSiElleEnReclameUnAutre(): void
    {
        $motDePasse = 'un-mot-de-passe-assez-long';

        $reponse = $this->requete('POST', '/api/auth/inscription', [
            'email' => 'ambitieux@exemple.test',
            'motDePasse' => $motDePasse,
            'nom' => 'Yeo',
            'prenom' => 'Drissa',
            'telephone' => '+225 07 55 66 77 88',
            'lieuHabitation' => 'Abobo, Abidjan',
            'roles' => ['ROLE_ADMIN'],
        ]);

        $this->assertStatut(Response::HTTP_CREATED, $reponse);

        $profil = $this->donnees($this->requete(
            'GET',
            '/api/moi',
            jeton: $this->jeton('ambitieux@exemple.test', $motDePasse),
        ));

        $this->assertSame(['client'], $profil['scopes'] ?? null, 'L\'inscription ne doit ouvrir que l\'espace client.');
        $this->assertNotContains('ROLE_ADMIN', $profil['utilisateur']['roles'] ?? []);
    }

    public function testUneAdresseDejaUtiliseeEstRefuseeAvecUnConflit(): void
    {
        $reponse = $this->requete('POST', '/api/auth/inscription', [
            'email' => JeuDeDonnees::EMAIL_CLIENT,
            'motDePasse' => 'un-mot-de-passe-assez-long',
            'nom' => 'Doublon',
            'prenom' => 'Test',
            'telephone' => '+225 07 99 88 77 66',
            'lieuHabitation' => 'Abidjan',
        ]);

        $this->assertStatut(Response::HTTP_CONFLICT, $reponse);
    }

    public function testUnMotDePasseTropCourtEstRefuseSansCreerDeCompte(): void
    {
        $reponse = $this->requete('POST', '/api/auth/inscription', [
            'email' => 'trop.court@exemple.test',
            'motDePasse' => 'court',
            'nom' => 'Test',
            'prenom' => 'Test',
            'telephone' => '+225 07 00 00 00 00',
            'lieuHabitation' => 'Abidjan',
        ]);

        $this->assertStatut(Response::HTTP_UNPROCESSABLE_ENTITY, $reponse);

        // Le refus doit être total : pas de compte à moitié créé.
        $reconnexion = $this->requete('POST', '/api/auth/connexion', [
            'email' => 'trop.court@exemple.test',
            'motDePasse' => 'court',
        ]);
        $this->assertStatut(Response::HTTP_UNAUTHORIZED, $reconnexion);
    }
}
