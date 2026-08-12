<?php

namespace App\Tests\Fonctionnel\Api;

use App\DataFixtures\JeuDeDonnees;
use App\Tests\Fonctionnel\CasApi;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cloisonnement des espaces client et agent.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  CE QUE CES TESTS PROTÈGENT
 *
 *  Le scope est inscrit dans le jeton signé, et vérifié à chaque requête. Sa
 *  raison d'être est de limiter les dégâts d'un jeton dérobé : un jeton pris
 *  sur le téléphone d'un agent de terrain ne doit ouvrir ni les factures, ni
 *  les soldes, ni l'historique commercial des clients.
 *
 *  C'est une propriété qui ne se vérifie qu'en bout de chaîne. Un test
 *  unitaire du souscripteur prouve qu'il refuse ce qu'on lui donne à refuser ;
 *  il ne prouve pas qu'il est effectivement branché sur les bonnes routes,
 *  ni que le scope arrive intact jusqu'à lui.
 * ─────────────────────────────────────────────────────────────────────────
 */
final class CloisonnementApiTest extends CasApi
{
    // -----------------------------------------------------------------
    //  L'espace client n'est ouvert qu'aux jetons de scope « client »
    // -----------------------------------------------------------------

    public function testUnClientAccedeASonEspace(): void
    {
        $reponse = $this->requeteEnTantQue(JeuDeDonnees::EMAIL_CLIENT, 'GET', '/api/moi/dossiers');

        $this->assertStatut(Response::HTTP_OK, $reponse);

        $charge = $this->donnees($reponse);

        $this->assertSame('Kouassi Awa', $charge['client']['nom'] ?? null);
        $this->assertNotEmpty($charge['commandes'] ?? [], 'Le client a des commandes dans le jeu de données.');
    }

    /**
     * Un collaborateur a des droits étendus dans le back office — et
     * justement aucun sur l'espace client, qui n'est pas le sien.
     */
    public function testUnJetonDAgentNOuvrePasLEspaceClient(): void
    {
        foreach (['/api/moi/dossiers', '/api/moi/soldes', '/api/moi/reglements', '/api/moi/documents'] as $chemin) {
            $reponse = $this->requeteEnTantQue(JeuDeDonnees::EMAIL_COLLECTEUR, 'GET', $chemin);

            $this->assertStatut(
                Response::HTTP_FORBIDDEN,
                $reponse,
                sprintf('Un jeton d\'agent ne doit pas ouvrir %s.', $chemin),
            );
        }
    }

    /**
     * Le superviseur cumule les habilitations les plus larges du back office.
     * Elles ne lui donnent pas pour autant l'espace client : ce n'est pas la
     * même question, et c'est tout l'objet du scope.
     */
    public function testMemeUnSuperviseurNAccedePasALEspaceClient(): void
    {
        $reponse = $this->requeteEnTantQue(JeuDeDonnees::EMAIL_SUPERVISEUR, 'GET', '/api/moi/soldes');

        $this->assertStatut(Response::HTTP_FORBIDDEN, $reponse);
    }

    // -----------------------------------------------------------------
    //  L'espace agent n'est ouvert qu'aux jetons de scope « agent »
    // -----------------------------------------------------------------

    public function testUnJetonDeClientNOuvrePasLEspaceAgent(): void
    {
        $reponse = $this->requeteEnTantQue(JeuDeDonnees::EMAIL_CLIENT, 'GET', '/api/agent/missions');

        $this->assertStatut(Response::HTTP_FORBIDDEN, $reponse);
    }

    public function testUnCollecteurAccedeAsesMissions(): void
    {
        $reponse = $this->requeteEnTantQue(JeuDeDonnees::EMAIL_COLLECTEUR, 'GET', '/api/agent/missions');

        $this->assertStatut(Response::HTTP_OK, $reponse);
    }

    // -----------------------------------------------------------------
    //  Ce que l'espace client rend
    // -----------------------------------------------------------------

    /**
     * Le témoin de cloisonnement : les dossiers du client de comptoir
     * existent et ne doivent apparaître dans l'espace de personne d'autre.
     */
    public function testLEspaceClientNeLaissePasFuirLesDossiersDAutrui(): void
    {
        $contenu = (string) $this->requeteEnTantQue(
            JeuDeDonnees::EMAIL_CLIENT,
            'GET',
            '/api/moi/dossiers',
        )->getContent();

        $this->assertStringNotContainsString('Entreprise Sikadi', $contenu);
        $this->assertStringNotContainsString('Fournitures de bureau', $contenu);
    }

    public function testUnClientSansDossierVoitUnEspaceVideEtNonUneErreur(): void
    {
        $reponse = $this->requeteEnTantQue(
            JeuDeDonnees::EMAIL_CLIENT_SANS_DOSSIER,
            'GET',
            '/api/moi/dossiers',
        );

        $this->assertStatut(Response::HTTP_OK, $reponse);

        $charge = $this->donnees($reponse);

        $this->assertSame([], $charge['commandes'] ?? null);
        $this->assertSame([], $charge['prestations'] ?? null);
        $this->assertSame([], $charge['reservations'] ?? null);
    }

    public function testLesSoldesSontRenduesDossierParDossierEtNonSeulementEnTotal(): void
    {
        $reponse = $this->requeteEnTantQue(JeuDeDonnees::EMAIL_CLIENT, 'GET', '/api/moi/soldes');

        $this->assertStatut(Response::HTTP_OK, $reponse);

        $charge = $this->donnees($reponse);

        // Un solde global ne dit pas d'où il vient : le détail doit rester.
        $this->assertArrayHasKey('ensemble', $charge);
        $this->assertArrayHasKey('dossiers', $charge);
        $this->assertNotEmpty($charge['dossiers']);
    }

    public function testLEspaceClientEstFermeSansJeton(): void
    {
        foreach (['/api/moi/dossiers', '/api/moi/soldes', '/api/agent/missions'] as $chemin) {
            $this->assertStatut(
                Response::HTTP_UNAUTHORIZED,
                $this->requete('GET', $chemin),
                sprintf('%s doit exiger un jeton.', $chemin),
            );
        }
    }
}
