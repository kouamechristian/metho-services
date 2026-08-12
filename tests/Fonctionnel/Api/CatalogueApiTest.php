<?php

namespace App\Tests\Fonctionnel\Api;

use App\DataFixtures\JeuDeDonnees;
use App\Tests\Fonctionnel\CasApi;
use Symfony\Component\HttpFoundation\Response;

/**
 * Catalogue public.
 *
 * C'est le seul pan de l'API ouvert aux anonymes : un visiteur doit pouvoir
 * consulter les formules et le parc avant de créer un compte. Deux règles s'y
 * croisent, et les deux comptent — l'accès sans jeton doit rester ouvert, et
 * ce qui est exposé doit se limiter à ce qu'un inconnu peut voir.
 */
final class CatalogueApiTest extends CasApi
{
    public function testLeCatalogueDesFormulesEstOuvertAuxAnonymes(): void
    {
        $reponse = $this->requete('GET', '/api/catalogue/formules');

        $this->assertStatut(Response::HTTP_OK, $reponse);
        $this->assertNotEmpty($this->donnees($reponse));
    }

    public function testLeCatalogueDesVehiculesEstOuvertAuxAnonymes(): void
    {
        $reponse = $this->requete('GET', '/api/catalogue/vehicules');

        $this->assertStatut(Response::HTTP_OK, $reponse);
    }

    /**
     * Une formule retirée du catalogue ne doit plus être proposée : le client
     * pourrait sinon demander un tarif que l'agence n'applique plus.
     */
    public function testUneFormuleDesactiveeNEstPasProposee(): void
    {
        $reponse = $this->requete('GET', '/api/catalogue/formules');
        $this->assertStatut(Response::HTTP_OK, $reponse);

        $libelles = $this->libelles($this->donnees($reponse));

        $this->assertContains('Frais de service — course simple', $libelles);
        $this->assertNotContains(
            'Ancienne formule événementiel',
            $libelles,
            'Une formule désactivée ne doit plus figurer au catalogue public.',
        );
    }

    /**
     * L'anonyme ne doit pas savoir quels véhicules sont immobilisés : c'est
     * une information d'exploitation, pas une information commerciale.
     */
    public function testLeParcPublicNExposePasLesVehiculesEnMaintenance(): void
    {
        $reponse = $this->requete('GET', '/api/catalogue/vehicules');
        $this->assertStatut(Response::HTTP_OK, $reponse);

        $contenu = (string) $reponse->getContent();

        $this->assertStringContainsString('AA-111-BB', $contenu, 'Le véhicule libre doit figurer au catalogue.');
        $this->assertStringNotContainsString(
            'EE-333-FF',
            $contenu,
            'Un véhicule en maintenance n\'a pas à être proposé.',
        );
    }

    /**
     * Le catalogue est public, mais ce qu'il rend ne doit pas l'être moins
     * pour autant : aucune donnée de client ne doit s'y glisser.
     */
    public function testLeCataloguePublicNeDivulgueAucuneDonneeDeClient(): void
    {
        $contenu = (string) $this->requete('GET', '/api/catalogue/vehicules')->getContent();

        $this->assertStringNotContainsString(JeuDeDonnees::EMAIL_CLIENT, $contenu);
        $this->assertStringNotContainsString('Kouassi Awa', $contenu);
    }

    /**
     * @param array<array-key, mixed> $charge
     *
     * @return list<string>
     */
    private function libelles(array $charge): array
    {
        $libelles = [];

        array_walk_recursive($charge, static function (mixed $valeur, string|int $cle) use (&$libelles): void {
            if ('libelle' === $cle && \is_string($valeur)) {
                $libelles[] = $valeur;
            }
        });

        return $libelles;
    }
}
