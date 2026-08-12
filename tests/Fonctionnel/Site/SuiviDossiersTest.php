<?php

namespace App\Tests\Fonctionnel\Site;

use App\DataFixtures\JeuDeDonnees;
use App\Entity\Livrable;
use App\Entity\Prestation;
use App\Entity\Reservation;
use App\Entity\User;
use App\Enum\StatutPrestation;
use App\Enum\StatutReservation;
use App\Tests\Fonctionnel\CasApi;
use Symfony\Component\HttpFoundation\Response;

/**
 * Suivi d'une prestation et d'une réservation dans l'espace client.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  MÊME TROU QUE POUR LES COMMANDES
 *
 *  Ces deux fiches n'étaient rendues par aucun test : EspaceClientPerimetreTest
 *  appelle le contrôleur sans gabarit, et les tests de workflow passent par
 *  l'API. Elles pouvaient donc casser en silence — ce qui est d'autant plus
 *  fâcheux qu'elles viennent d'être réécrites.
 *
 *  Ces tests les ouvrent dans chacun de leurs états, et vérifient ce qu'elles
 *  affichent : la frise, le solde, la caution, et l'accès aux livrables.
 * ═════════════════════════════════════════════════════════════════════════
 */
final class SuiviDossiersTest extends CasApi
{
    private function enTantQueClient(): void
    {
        $this->client->loginUser($this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_CLIENT]));
    }

    private function prestation(StatutPrestation $statut): Prestation
    {
        /** @var Prestation|null $prestation */
        $prestation = $this->em()->getRepository(Prestation::class)->findOneBy(['statut' => $statut]);

        self::assertNotNull($prestation, sprintf('Aucune prestation %s dans le jeu de données.', $statut->value));

        return $prestation;
    }

    private function reservation(StatutReservation $statut): Reservation
    {
        /** @var Reservation|null $reservation */
        $reservation = $this->em()->getRepository(Reservation::class)->findOneBy(['statut' => $statut]);

        self::assertNotNull($reservation, sprintf('Aucune réservation %s dans le jeu de données.', $statut->value));

        return $reservation;
    }

    // -----------------------------------------------------------------
    //  Les pages s'affichent
    // -----------------------------------------------------------------

    /**
     * @return iterable<string, array{StatutPrestation}>
     */
    public static function etatsDePrestation(): iterable
    {
        yield 'devis' => [StatutPrestation::DEVIS];
        yield 'planifiée' => [StatutPrestation::PLANIFIEE];
        yield 'en réalisation' => [StatutPrestation::EN_REALISATION];
        yield 'livrée' => [StatutPrestation::LIVREE];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('etatsDePrestation')]
    public function testLaFichePrestationSAffiche(StatutPrestation $statut): void
    {
        $this->enTantQueClient();

        $this->client->request('GET', '/espace-client/prestations/'.$this->prestation($statut)->getId());

        $this->assertStatut(Response::HTTP_OK, $this->client->getResponse());
    }

    /**
     * @return iterable<string, array{StatutReservation}>
     */
    public static function etatsDeReservation(): iterable
    {
        yield 'demande' => [StatutReservation::DEMANDE];
        yield 'confirmée' => [StatutReservation::CONFIRMEE];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('etatsDeReservation')]
    public function testLaFicheReservationSAffiche(StatutReservation $statut): void
    {
        $this->enTantQueClient();

        $this->client->request('GET', '/espace-client/reservations/'.$this->reservation($statut)->getId());

        $this->assertStatut(Response::HTTP_OK, $this->client->getResponse());
    }

    // -----------------------------------------------------------------
    //  Les frises
    // -----------------------------------------------------------------

    public function testLaPrestationPorteSaFriseAQuatreReperes(): void
    {
        $this->enTantQueClient();

        $page = $this->client->request(
            'GET',
            '/espace-client/prestations/'.$this->prestation(StatutPrestation::PLANIFIEE)->getId(),
        );

        self::assertCount(4, $page->filter('ol li'));
        self::assertSame(1, $page->filter('ol li[aria-current="step"]')->count());
        self::assertStringContainsString('Planifiée', $page->filter('ol')->text());
    }

    public function testLaReservationPorteSaFriseAQuatreReperes(): void
    {
        $this->enTantQueClient();

        $page = $this->client->request(
            'GET',
            '/espace-client/reservations/'.$this->reservation(StatutReservation::CONFIRMEE)->getId(),
        );

        self::assertCount(4, $page->filter('ol li'));
        self::assertStringContainsString('Confirmée', $page->filter('ol')->text());
    }

    /**
     * Une demande n'immobilise pas le véhicule, et la page doit le dire : c'est
     * la source d'incompréhension la plus fréquente de ce parcours.
     */
    public function testUneDemandeAnnonceQuelleNImmobilisePasLeVehicule(): void
    {
        $this->enTantQueClient();

        $page = $this->client->request(
            'GET',
            '/espace-client/reservations/'.$this->reservation(StatutReservation::DEMANDE)->getId(),
        );

        self::assertStringContainsString('n\'immobilise pas encore le véhicule', $page->text());
    }

    // -----------------------------------------------------------------
    //  Les montants
    // -----------------------------------------------------------------

    public function testLaFichePrestationAfficheLeSoldeDuDossier(): void
    {
        $this->enTantQueClient();

        $page = $this->client->request(
            'GET',
            '/espace-client/prestations/'.$this->prestation(StatutPrestation::DEVIS)->getId(),
        );
        $texte = preg_replace('/\s+/u', ' ', $page->text()) ?? '';

        self::assertStringContainsString('Montant dû', $texte);
        self::assertStringContainsString('Déjà réglé', $texte);
    }

    /**
     * La caution n'est pas un paiement : la page doit la présenter à part, et
     * le dire.
     */
    public function testLaCautionEstPresenteeCommeUneSommeConsignee(): void
    {
        $this->enTantQueClient();

        $page = $this->client->request(
            'GET',
            '/espace-client/reservations/'.$this->reservation(StatutReservation::CONFIRMEE)->getId(),
        );
        $texte = preg_replace('/\s+/u', ' ', $page->text()) ?? '';

        self::assertStringContainsString('Caution', $texte);
        self::assertStringContainsString('consignée', $texte);
        self::assertStringContainsString('100 000', $texte, 'Le montant consigné du jeu de données.');
    }

    // -----------------------------------------------------------------
    //  Les livrables
    // -----------------------------------------------------------------

    /**
     * Le manque que cette réécriture comble : une prestation se solde par des
     * fichiers, et le client ne pouvait pas les obtenir.
     */
    public function testUnLivrableRemisEstProposeAuTelechargement(): void
    {
        $this->enTantQueClient();

        $remis = $this->em()->getRepository(Livrable::class)->createQueryBuilder('l')
            ->where('l.dateLivraison IS NOT NULL')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        if (null === $remis) {
            self::markTestSkipped('Le jeu de données ne porte aucun livrable remis.');
        }

        $page = $this->client->request(
            'GET',
            '/espace-client/prestations/'.$remis->getPrestation()?->getId(),
        );

        self::assertGreaterThan(
            0,
            $page->filter('a[href="/espace-client/livrables/'.$remis->getId().'"]')->count(),
            'Un livrable remis doit être téléchargeable depuis la fiche.',
        );
    }

    /**
     * Un livrable non remis n'est pas téléchargeable, même en devinant l'URL :
     * un montage déposé pour relecture interne n'est pas une pièce remise.
     */
    public function testUnLivrableNonRemisNeSeTelechargePas(): void
    {
        $this->enTantQueClient();

        $enCours = $this->em()->getRepository(Livrable::class)->findOneBy(['dateLivraison' => null]);

        if (null === $enCours) {
            self::markTestSkipped('Le jeu de données ne porte aucun livrable en préparation.');
        }

        $this->client->request('GET', '/espace-client/livrables/'.$enCours->getId());

        $this->assertStatut(Response::HTTP_NOT_FOUND, $this->client->getResponse());
    }

    public function testUnAnonymeNObtientAucunLivrable(): void
    {
        $livrable = $this->em()->getRepository(Livrable::class)->findOneBy([]);

        self::assertNotNull($livrable);

        $this->client->request('GET', '/espace-client/livrables/'.$livrable->getId());

        $this->assertResponseRedirects('http://localhost/connexion');
    }

    // -----------------------------------------------------------------
    //  Le cloisonnement, à travers la pile HTTP
    // -----------------------------------------------------------------

    public function testLaReservationDAutruiEstIntrouvable(): void
    {
        $this->enTantQueClient();

        $autrui = $this->trouver(Reservation::class, ['id' => $this->idDeLaReservationDAutrui()]);

        $this->client->request('GET', '/espace-client/reservations/'.$autrui->getId());

        $this->assertStatut(Response::HTTP_NOT_FOUND, $this->client->getResponse());
    }

    private function idDeLaReservationDAutrui(): int
    {
        $comptoir = $this->em()->getRepository(\App\Entity\Client::class)
            ->findOneBy(['nom' => 'Kouadio Yao']);

        $reservation = $this->em()->getRepository(Reservation::class)->createQueryBuilder('r')
            ->join('r.client', 'c')
            ->where('c.user IS NULL')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        self::assertNotNull($reservation, 'Le jeu de données porte une réservation d\'un client sans compte.');

        return (int) $reservation->getId();
    }
}
