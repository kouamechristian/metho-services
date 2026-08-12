<?php

namespace App\Tests\Service;

use App\Entity\Client;
use App\Entity\CommandeMarche;
use App\Entity\MontantFige;
use App\Entity\Paiement;
use App\Entity\Periode;
use App\Entity\Prestation;
use App\Entity\Reglable;
use App\Entity\Reservation;
use App\Entity\Vehicule;
use App\Enum\CategorieVehicule;
use App\Enum\MoyenPaiement;
use App\Enum\StatutPaiement;
use App\Enum\TypePaiement;
use App\Enum\TypePrestation;
use App\Repository\CommandeMarcheRepository;
use App\Repository\PaiementRepository;
use App\Repository\PrestationRepository;
use App\Repository\ReservationRepository;
use App\Service\MarcheFinanceService;
use App\Service\SuiviReglements;
use PHPUnit\Framework\TestCase;

/**
 * Deux points critiques sont couverts ici :
 *
 *  • un règlement non confirmé ne réduit aucun solde — sans quoi l'agence
 *    tiendrait pour payé de l'argent qu'elle n'a pas reçu ;
 *  • les sommes consignées (budget confié, caution) sont dues au comptoir mais
 *    ne sont pas un revenu : le bilan les compte sans jamais les confondre.
 *
 * Le dépôt de paiements est simulé : ce qui est éprouvé, c'est l'arithmétique
 * du suivi, pas le SQL d'agrégation.
 */
class SuiviReglementsTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Total dû, par nature de dossier
    // ---------------------------------------------------------------------

    public function testLeDuDUnePrestationEstSonTarifFige(): void
    {
        $prestation = $this->prestation(150000);

        $this->assertSame(150000, $this->suivi()->montantDu($prestation));
        $this->assertSame(0, $this->suivi()->partConsignee($prestation), 'Un tarif est acquis en totalité.');
    }

    /**
     * La caisse attend le budget confié **et** les frais : c'est ce que le
     * client remet avant que le collecteur ne parte.
     */
    public function testLeDuDUneCommandeMarcheEstLeBudgetPlusLesFrais(): void
    {
        $commande = $this->commande(budget: 25000, frais: 2000);

        $this->assertSame(27000, $this->suivi()->montantDu($commande));
        $this->assertSame(25000, $this->suivi()->partConsignee($commande));
    }

    public function testLeDuDUneReservationComprendLaCautionConsignee(): void
    {
        $reservation = $this->reservation(90000, caution: 50000);

        $this->assertSame(140000, $this->suivi()->montantDu($reservation));
        $this->assertSame(50000, $this->suivi()->partConsignee($reservation));
    }

    public function testUneCautionDejaRegleeNEstPlusAEncaisser(): void
    {
        $reservation = $this->reservation(90000, caution: 50000)->restituerCaution();

        $this->assertSame(90000, $this->suivi()->montantDu($reservation));
        $this->assertSame(0, $this->suivi()->partConsignee($reservation));
    }

    public function testUneLocationSansCautionNeDoitQueSonTarif(): void
    {
        $this->assertSame(90000, $this->suivi()->montantDu($this->reservation(90000)));
    }

    // ---------------------------------------------------------------------
    // Seul un règlement confirmé compte comme payé
    // ---------------------------------------------------------------------

    public function testSeulsLesReglementsConfirmesReduisentLeSolde(): void
    {
        $prestation = $this->prestation(150000);
        $suivi = $this->suivi([
            StatutPaiement::CONFIRME->value => 100000,
            StatutPaiement::EN_ATTENTE->value => 30000,
            StatutPaiement::ECHOUE->value => 20000,
        ]);

        $bilan = $suivi->bilan($prestation);

        $this->assertSame(150000, $bilan->totalDu);
        $this->assertSame(100000, $bilan->totalPaye);
        $this->assertSame(30000, $bilan->totalEnAttente);
        $this->assertSame(20000, $bilan->totalEchoue);
        $this->assertSame(50000, $bilan->soldeRestant(), 'L\'attente et l\'échec ne paient rien.');
        $this->assertFalse($bilan->estSolde());
        $this->assertTrue($bilan->aDesReglementsEnAttente());
        $this->assertSame(20000, $bilan->soldeSiConfirmations());
    }

    public function testUnDossierEntierementRegleEstSolde(): void
    {
        $bilan = $this->suivi([StatutPaiement::CONFIRME->value => 150000])
            ->bilan($this->prestation(150000));

        $this->assertTrue($bilan->estSolde());
        $this->assertSame(0, $bilan->soldeRestant());
        $this->assertSame(100, $bilan->tauxDeReglement());
        $this->assertFalse($bilan->estImpaye());
    }

    public function testUnDossierSansAucunReglementEstImpaye(): void
    {
        $bilan = $this->suivi()->bilan($this->prestation(150000));

        $this->assertTrue($bilan->estImpaye());
        $this->assertFalse($bilan->estEntame());
        $this->assertSame(150000, $bilan->soldeRestant());
        $this->assertSame(0, $bilan->tauxDeReglement());
    }

    /**
     * Un trop-perçu ne se présente pas comme un solde négatif : au comptoir,
     * cela n'aurait aucun sens.
     */
    public function testUnTropPercuNeProduitPasDeSoldeNegatif(): void
    {
        $bilan = $this->suivi([StatutPaiement::CONFIRME->value => 180000])
            ->bilan($this->prestation(150000));

        $this->assertSame(0, $bilan->soldeRestant());
        $this->assertSame(30000, $bilan->tropPercu());
        $this->assertTrue($bilan->estSolde());
        $this->assertSame(100, $bilan->tauxDeReglement(), 'Le taux est borné à 100 %.');
    }

    public function testLeTauxDeReglementSuitLAvancement(): void
    {
        foreach ([[0, 0], [50000, 33], [75000, 50], [149999, 99], [150000, 100]] as [$paye, $attendu]) {
            $bilan = $this->suivi([StatutPaiement::CONFIRME->value => $paye])
                ->bilan($this->prestation(150000));

            $this->assertSame($attendu, $bilan->tauxDeReglement(), sprintf('%d payés sur 150 000.', $paye));
        }
    }

    // ---------------------------------------------------------------------
    // Ce qui est dû n'est pas ce qui est gagné
    // ---------------------------------------------------------------------

    public function testLaPartConsigneeEstIsoleeDuRevenu(): void
    {
        // 25 000 de budget client + 2 000 de frais : seuls les frais
        // rémunèrent l'agence.
        $bilan = $this->suivi()->bilan($this->commande(budget: 25000, frais: 2000));

        $this->assertSame(27000, $bilan->totalDu);
        $this->assertSame(25000, $bilan->partConsignee);
        $this->assertSame(2000, $bilan->partRevenu());
    }

    public function testLaPartRevenuDUneReservationExclutLaCaution(): void
    {
        $bilan = $this->suivi()->bilan($this->reservation(90000, caution: 50000));

        $this->assertSame(140000, $bilan->totalDu);
        $this->assertSame(90000, $bilan->partRevenu());
    }

    public function testUnDossierSansPartConsigneeEstIntegralementUnRevenu(): void
    {
        $bilan = $this->suivi()->bilan($this->prestation(150000));

        $this->assertSame($bilan->totalDu, $bilan->partRevenu());
    }

    // ---------------------------------------------------------------------
    // Par client
    // ---------------------------------------------------------------------

    public function testLeBilanClientAgregeSesDossiersTousPolesConfondus(): void
    {
        $client = $this->client();
        $commande = $this->commande(budget: 25000, frais: 2000, client: $client);
        $prestation = $this->prestation(150000, client: $client);
        $reservation = $this->reservation(90000, caution: 50000, client: $client);

        $suivi = $this->suiviAvecDossiers(
            $client,
            [$commande],
            [$prestation],
            [$reservation],
            [StatutPaiement::CONFIRME->value => 10000],
        );

        $bilan = $suivi->bilanClient($client);

        // 27 000 + 150 000 + 140 000
        $this->assertSame(317000, $bilan->totalDu());
        // 10 000 confirmés sur chacun des trois dossiers
        $this->assertSame(30000, $bilan->totalPaye());
        $this->assertSame(287000, $bilan->soldeRestant());
        $this->assertSame(3, $bilan->nombreDeDossiers());
        $this->assertFalse($bilan->estSolde());
        $this->assertSame(75000, $bilan->ensemble->partConsignee, '25 000 de budget + 50 000 de caution.');
    }

    public function testLeBilanClientDistingueImpayesEtDossiersEntames(): void
    {
        $client = $this->client();
        $soldee = $this->prestation(50000, client: $client);
        $impayee = $this->prestation(80000, client: $client);

        $paiements = $this->createMock(PaiementRepository::class);
        $paiements->method('totalPour')->willReturnCallback(
            static fn (Reglable $r, StatutPaiement $s): int => $r === $soldee && StatutPaiement::CONFIRME === $s
                ? 50000
                : 0
        );
        $paiements->method('findPourReglable')->willReturn([]);

        $bilan = $this->suiviAvec($paiements, $client, [], [$soldee, $impayee], [])->bilanClient($client);

        $this->assertSame(130000, $bilan->totalDu());
        $this->assertSame(50000, $bilan->totalPaye());
        $this->assertCount(1, $bilan->dossiersNonSoldes());
        $this->assertCount(1, $bilan->dossiersImpayes());
        $this->assertSame($impayee, $bilan->dossiersImpayes()[0]['dossier']);
    }

    public function testUnClientSansDossierPresenteUnBilanVideEtSolde(): void
    {
        $client = $this->client();
        $bilan = $this->suiviAvecDossiers($client, [], [], [])->bilanClient($client);

        $this->assertSame(0, $bilan->totalDu());
        $this->assertSame(0, $bilan->totalPaye());
        $this->assertSame(0, $bilan->nombreDeDossiers());
        $this->assertTrue($bilan->estSolde());
        $this->assertSame(100, $bilan->ensemble->tauxDeReglement(), 'Rien à devoir vaut soldé.');
    }

    // ---------------------------------------------------------------------
    // Garde-fous
    // ---------------------------------------------------------------------

    public function testUnDossierInconnuNAucunMontantDu(): void
    {
        $inconnu = new class implements Reglable {
            public function getId(): ?int
            {
                return 1;
            }

            public function getClient(): ?Client
            {
                return null;
            }

            public function __toString(): string
            {
                return 'dossier inconnu';
            }
        };

        $this->expectException(\InvalidArgumentException::class);
        $this->suivi()->montantDu($inconnu);
    }

    /**
     * L'addition budget + frais n'existe qu'à un seul endroit : le suivi la
     * demande à MarcheFinanceService plutôt que de la refaire.
     */
    public function testLeDuDUneCommandeEstDemandeAuServiceFinancierDuMarche(): void
    {
        $commande = $this->commande(budget: 25000, frais: 2000);

        $this->assertSame(
            (new MarcheFinanceService())->montantAEncaisser($commande),
            $this->suivi()->montantDu($commande),
        );
    }

    // ---------------------------------------------------------------------
    // Fabriques
    // ---------------------------------------------------------------------

    /**
     * @param array<string, int> $totaux statut => somme renvoyée par le dépôt
     */
    private function suivi(array $totaux = []): SuiviReglements
    {
        $paiements = $this->createMock(PaiementRepository::class);
        $paiements->method('totalPour')->willReturnCallback(
            static fn (Reglable $r, StatutPaiement $statut): int => $totaux[$statut->value] ?? 0
        );
        $paiements->method('findPourReglable')->willReturn([]);

        return $this->suiviAvec($paiements, null, [], [], []);
    }

    /**
     * @param list<CommandeMarche> $commandes
     * @param list<Prestation>     $prestations
     * @param list<Reservation>    $reservations
     * @param array<string, int>   $totaux
     */
    private function suiviAvecDossiers(
        Client $client,
        array $commandes,
        array $prestations,
        array $reservations,
        array $totaux = [],
    ): SuiviReglements {
        $paiements = $this->createMock(PaiementRepository::class);
        $paiements->method('totalPour')->willReturnCallback(
            static fn (Reglable $r, StatutPaiement $statut): int => $totaux[$statut->value] ?? 0
        );
        $paiements->method('findPourReglable')->willReturn([]);

        return $this->suiviAvec($paiements, $client, $commandes, $prestations, $reservations);
    }

    /**
     * @param list<CommandeMarche> $commandes
     * @param list<Prestation>     $prestations
     * @param list<Reservation>    $reservations
     */
    private function suiviAvec(
        PaiementRepository $paiements,
        ?Client $client,
        array $commandes,
        array $prestations,
        array $reservations,
    ): SuiviReglements {
        $depotCommandes = $this->createMock(CommandeMarcheRepository::class);
        $depotCommandes->method('findPourClient')->willReturn($commandes);

        $depotPrestations = $this->createMock(PrestationRepository::class);
        $depotPrestations->method('findPourClient')->willReturn($prestations);

        $depotReservations = $this->createMock(ReservationRepository::class);
        $depotReservations->method('findPourClient')->willReturn($reservations);

        return new SuiviReglements(
            $paiements,
            new MarcheFinanceService(),
            $depotCommandes,
            $depotPrestations,
            $depotReservations,
        );
    }

    private function client(): Client
    {
        return (new Client())->setNom('Kouassi SARL')->setLieuHabitation('Abidjan');
    }

    private function commande(int $budget, int $frais, ?Client $client = null): CommandeMarche
    {
        return (new CommandeMarche(
            $client ?? $this->client(),
            new MontantFige($frais, 'Frais de service Marché'),
        ))
            ->setListeCourses('Riz, huile, tomates')
            ->setBudgetConfie($budget)
        ;
    }

    private function prestation(int $montant, ?Client $client = null): Prestation
    {
        return new Prestation(
            $client ?? $this->client(),
            TypePrestation::AUDIOVISUEL,
            new MontantFige($montant, 'Reportage audiovisuel'),
        );
    }

    private function reservation(int $montant, int $caution = 0, ?Client $client = null): Reservation
    {
        $reservation = new Reservation(
            (new Vehicule())->setImmatriculation('AB 1234 CI')->setMarque('Toyota')->setModele('Hilux')
                ->setCategorie(CategorieVehicule::PICKUP)->setNombrePlaces(5),
            $client ?? $this->client(),
            new Periode(new \DateTimeImmutable('2026-09-01 08:00'), new \DateTimeImmutable('2026-09-04 08:00')),
            new MontantFige($montant, 'Location pick-up — 3 jours'),
        );

        return $caution > 0 ? $reservation->setMontantCaution($caution) : $reservation;
    }
}
