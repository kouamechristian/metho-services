<?php

namespace App\Tests\Service;

use App\Entity\Client;
use App\Entity\Periode;
use App\Entity\Reservation;
use App\Entity\Vehicule;
use App\Enum\CategorieVehicule;
use App\Enum\EtatVehicule;
use App\Enum\StatutReservation;
use App\Service\CalendrierParc;
use PHPUnit\Framework\TestCase;

/**
 * La grille du calendrier ne décide de rien d'autre que de l'affichage, mais
 * elle ne doit jamais présenter comme libre un véhicule qui est sorti : c'est
 * ce que ce test vérifie, cas de recouvrement compris.
 */
class CalendrierParcTest extends TestCase
{
    private CalendrierParc $calendrier;

    protected function setUp(): void
    {
        $this->calendrier = new CalendrierParc();
    }

    public function testUnParcSansReservationEstEntierementLibre(): void
    {
        $ligne = $this->ligne([], $this->vehicule());

        $this->assertCount(5, $ligne['jours']);
        $this->assertSame(0, $ligne['occupation']);

        foreach ($ligne['jours'] as $jour) {
            $this->assertSame(CalendrierParc::LIBRE, $jour['etat']);
            $this->assertNull($jour['reservation']);
        }
    }

    public function testUneReservationConfirmeeOccupeSesSeulesJournees(): void
    {
        $vehicule = $this->vehicule();
        $reservation = $this->reservation($vehicule, '09-02 08:00', '09-04 08:00', StatutReservation::CONFIRMEE);

        $ligne = $this->ligne([$reservation], $vehicule);

        $this->assertSame([
            CalendrierParc::LIBRE,     // 1er
            CalendrierParc::RESERVE,   // 2
            CalendrierParc::RESERVE,   // 3
            CalendrierParc::RESERVE,   // 4 : rendue à 8 h, la journée est entamée
            CalendrierParc::LIBRE,     // 5
        ], $this->etats($ligne));

        $this->assertSame(60, $ligne['occupation']);
        $this->assertSame($reservation, $ligne['jours'][1]['reservation']);
    }

    public function testUneReservationRendueAMinuitNeDebordePasSurLeLendemain(): void
    {
        $vehicule = $this->vehicule();
        $reservation = $this->reservation($vehicule, '09-02 08:00', '09-04 00:00', StatutReservation::CONFIRMEE);

        $this->assertSame([
            CalendrierParc::LIBRE,
            CalendrierParc::RESERVE,
            CalendrierParc::RESERVE,
            CalendrierParc::LIBRE,
            CalendrierParc::LIBRE,
        ], $this->etats($this->ligne([$reservation], $vehicule)));
    }

    /**
     * Deux demandes concurrentes sont la situation normale : la case reste
     * lisible et signale qu'une décision est attendue.
     */
    public function testUneDemandeEstDistingueeDUneConfirmation(): void
    {
        $vehicule = $this->vehicule();
        $demande = $this->reservation($vehicule, '09-02 08:00', '09-03 08:00', StatutReservation::DEMANDE);

        $ligne = $this->ligne([$demande], $vehicule);

        $this->assertSame(CalendrierParc::DEMANDE, $ligne['jours'][1]['etat']);
    }

    /**
     * Lorsque plusieurs réservations couvrent la même journée, la plus
     * engageante l'emporte : jamais une demande par-dessus une sortie.
     */
    public function testLaReservationLaPlusEngageanteLEmporteSurLaJournee(): void
    {
        $vehicule = $this->vehicule();
        $demande = $this->reservation($vehicule, '09-02 08:00', '09-03 08:00', StatutReservation::DEMANDE);
        $sortie = $this->reservation($vehicule, '09-02 06:00', '09-03 08:00', StatutReservation::EN_COURS);

        // L'ordre d'arrivée ne doit rien changer.
        foreach ([[$demande, $sortie], [$sortie, $demande]] as $ordre) {
            $ligne = $this->ligne($ordre, $vehicule);

            $this->assertSame(CalendrierParc::EN_COURS, $ligne['jours'][1]['etat']);
            $this->assertSame($sortie, $ligne['jours'][1]['reservation']);
        }
    }

    public function testUnVehiculeEnMaintenanceEstIndisponibleSurTouteLaFenetre(): void
    {
        $vehicule = $this->vehicule()->setEtat(EtatVehicule::MAINTENANCE);
        $ligne = $this->ligne([], $vehicule);

        $this->assertSame(100, $ligne['occupation']);

        foreach ($ligne['jours'] as $jour) {
            $this->assertSame(CalendrierParc::MAINTENANCE, $jour['etat']);
        }
    }

    public function testLesReservationsDUnAutreVehiculeNAffectentPasLaLigne(): void
    {
        $mien = $this->vehicule('AA 1111 CI');
        $autre = $this->vehicule('BB 2222 CI');
        $reservation = $this->reservation($autre, '09-02 08:00', '09-04 08:00', StatutReservation::CONFIRMEE);

        $ligne = $this->ligne([$reservation], $mien);

        $this->assertSame(0, $ligne['occupation']);
    }

    public function testChaqueVehiculeDuParcDonneUneLigne(): void
    {
        $parc = [$this->vehicule('AA 1111 CI'), $this->vehicule('BB 2222 CI')];

        $lignes = $this->calendrier->construire($parc, [], $this->fenetre());

        $this->assertCount(2, $lignes);
        $this->assertSame($parc[0], $lignes[0]['vehicule']);
        $this->assertSame($parc[1], $lignes[1]['vehicule']);
    }

    public function testLesJoursAffichesCouvrentExactementLaFenetre(): void
    {
        $jours = $this->calendrier->jours($this->fenetre());

        $this->assertCount(5, $jours);
        $this->assertSame('2026-09-01', $jours[0]->format('Y-m-d'));
        $this->assertSame('2026-09-05', $jours[4]->format('Y-m-d'));
    }

    // ---------------------------------------------------------------------
    // Fabriques
    // ---------------------------------------------------------------------

    /**
     * @param list<Reservation> $reservations
     *
     * @return array{vehicule: Vehicule, jours: list<array{date: \DateTimeImmutable, etat: string, reservation: ?Reservation}>, occupation: int}
     */
    private function ligne(array $reservations, Vehicule $vehicule): array
    {
        return $this->calendrier->construire([$vehicule], $reservations, $this->fenetre())[0];
    }

    /**
     * @param array{jours: list<array{etat: string}>} $ligne
     *
     * @return list<string>
     */
    private function etats(array $ligne): array
    {
        return array_map(static fn (array $jour): string => $jour['etat'], $ligne['jours']);
    }

    /**
     * Fenêtre de cinq journées, du 1er au 5 septembre 2026.
     */
    private function fenetre(): Periode
    {
        return Periode::journees(
            new \DateTimeImmutable('2026-09-01'),
            new \DateTimeImmutable('2026-09-05'),
        );
    }

    private function reservation(
        Vehicule $vehicule,
        string $debut,
        string $fin,
        StatutReservation $statut,
    ): Reservation {
        return (new Reservation(
            $vehicule,
            (new Client())->setNom('Client de test')->setLieuHabitation('Abidjan'),
            new Periode(new \DateTimeImmutable('2026-'.$debut), new \DateTimeImmutable('2026-'.$fin)),
        ))->setStatut($statut);
    }

    private function vehicule(string $immatriculation = 'AB 1234 CI'): Vehicule
    {
        return (new Vehicule())
            ->setImmatriculation($immatriculation)
            ->setMarque('Toyota')
            ->setModele('Hilux')
            ->setCategorie(CategorieVehicule::PICKUP)
            ->setNombrePlaces(5)
        ;
    }
}
