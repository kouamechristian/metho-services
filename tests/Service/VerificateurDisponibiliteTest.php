<?php

namespace App\Tests\Service;

use App\Entity\Agent;
use App\Entity\Client;
use App\Entity\Periode;
use App\Entity\Reservation;
use App\Entity\User;
use App\Entity\Vehicule;
use App\Enum\CategorieVehicule;
use App\Enum\Disponibilite;
use App\Enum\EtatVehicule;
use App\Enum\StatutReservation;
use App\Enum\TypeAgent;
use App\Exception\ChauffeurIndisponibleException;
use App\Exception\VehiculeIndisponibleException;
use App\Repository\AgentRepository;
use App\Repository\ReservationRepository;
use App\Repository\VehiculeRepository;
use App\Service\VerificateurDisponibilite;
use PHPUnit\Framework\TestCase;

/**
 * Le point critique couvert ici est la double réservation : un véhicule ne
 * doit jamais pouvoir être engagé deux fois sur des périodes qui se
 * recouvrent.
 *
 * Le dépôt est simulé : la traduction SQL de la règle de chevauchement est
 * vérifiée à part (voir testLaConditionSqlTranscritLaRegleDeChevauchement),
 * tandis que la règle elle-même est éprouvée sur Periode, où elle est définie.
 */
class VerificateurDisponibiliteTest extends TestCase
{
    private const CHEVAUCHEMENTS = [
        // [début A, fin A, début B, fin B, se chevauchent ?]
        'recouvrement partiel' => ['09-01 08:00', '09-04 08:00', '09-03 08:00', '09-06 08:00', true],
        'B incluse dans A' => ['09-01 08:00', '09-10 08:00', '09-03 08:00', '09-04 08:00', true],
        'A incluse dans B' => ['09-03 08:00', '09-04 08:00', '09-01 08:00', '09-10 08:00', true],
        'périodes identiques' => ['09-01 08:00', '09-04 08:00', '09-01 08:00', '09-04 08:00', true],
        'bornes jointives' => ['09-01 08:00', '09-04 10:00', '09-04 10:00', '09-06 08:00', false],
        'B avant A' => ['09-05 08:00', '09-06 08:00', '09-01 08:00', '09-02 08:00', false],
        'A avant B' => ['09-01 08:00', '09-02 08:00', '09-05 08:00', '09-06 08:00', false],
    ];

    // ---------------------------------------------------------------------
    // La règle de chevauchement, là où elle est définie
    // ---------------------------------------------------------------------

    public function testLaRegleDeChevauchementCouvreTousLesCasDeFigure(): void
    {
        foreach (self::CHEVAUCHEMENTS as $cas => [$debutA, $finA, $debutB, $finB, $attendu]) {
            $a = $this->periode($debutA, $finA);
            $b = $this->periode($debutB, $finB);

            $this->assertSame($attendu, $a->chevauche($b), sprintf('%s : A vs B', $cas));
            // La relation est symétrique : A chevauche B si et seulement si
            // B chevauche A.
            $this->assertSame($attendu, $b->chevauche($a), sprintf('%s : B vs A', $cas));
        }
    }

    public function testDeuxLocationsPeuventSEnchainerLeMemeJour(): void
    {
        $matin = $this->periode('09-01 08:00', '09-01 12:00');
        $apresMidi = $this->periode('09-01 12:00', '09-01 18:00');

        $this->assertFalse(
            $matin->chevauche($apresMidi),
            'La borne de fin est exclue : rendre à 12 h et repartir à 12 h ne se chevauche pas.',
        );
    }

    public function testUnePeriodeIncompleteNeChevaucheRien(): void
    {
        $complete = $this->periode('09-01 08:00', '09-04 08:00');

        $this->assertFalse((new Periode())->chevauche($complete));
        $this->assertFalse($complete->chevauche(new Periode(new \DateTimeImmutable('2026-09-02 08:00'))));
        // Une fin antérieure au début n'est pas une période.
        $this->assertFalse($this->periode('09-04 08:00', '09-01 08:00')->estComplete());
    }

    public function testLaDureeSeCompteEnJoursEntamesAvecUnPlancherAUnJour(): void
    {
        $this->assertSame(1, $this->periode('09-01 08:00', '09-01 11:00')->nombreDeJours());
        $this->assertSame(1, $this->periode('09-01 08:00', '09-02 08:00')->nombreDeJours());
        $this->assertSame(3, $this->periode('09-01 08:00', '09-04 08:00')->nombreDeJours());
        $this->assertSame(4, $this->periode('09-01 08:00', '09-04 09:00')->nombreDeJours());
        $this->assertSame(0, (new Periode())->nombreDeJours());
    }

    public function testLesJoursCouvertsSArretentALaBorneExclue(): void
    {
        // Du 1er 8 h au 3 au matin : trois journées touchées.
        $jours = $this->periode('09-01 08:00', '09-03 09:00')->joursCouverts();
        $this->assertSame(['2026-09-01', '2026-09-02', '2026-09-03'], array_map(
            static fn (\DateTimeImmutable $j): string => $j->format('Y-m-d'),
            $jours,
        ));

        // Rendu à minuit pile : le dernier jour n'est pas touché.
        $jours = $this->periode('09-01 08:00', '09-03 00:00')->joursCouverts();
        $this->assertSame(['2026-09-01', '2026-09-02'], array_map(
            static fn (\DateTimeImmutable $j): string => $j->format('Y-m-d'),
            $jours,
        ));
    }

    // ---------------------------------------------------------------------
    // Le service : refus de la double réservation
    // ---------------------------------------------------------------------

    public function testUnCreneauLibreEstDisponible(): void
    {
        $verificateur = $this->verificateur(conflits: []);

        $this->assertTrue($verificateur->estDisponible($this->vehicule(), $this->periode('09-01 08:00', '09-04 08:00')));
    }

    public function testUnCreneauDejaPrisNEstPasDisponible(): void
    {
        $verificateur = $this->verificateur(conflits: [$this->reservationFerme()]);

        $this->assertFalse($verificateur->estDisponible($this->vehicule(), $this->periode('09-01 08:00', '09-04 08:00')));
    }

    public function testLaVerificationRefuseUnCreneauDejaPrisEtDitPourquoi(): void
    {
        $conflit = $this->reservationFerme();
        $verificateur = $this->verificateur(conflits: [$conflit]);

        try {
            $verificateur->verifier($this->vehicule(), $this->periode('09-02 08:00', '09-05 08:00'));
            $this->fail('Une double réservation aurait dû être refusée.');
        } catch (VehiculeIndisponibleException $refus) {
            $this->assertStringContainsString('AB 1234 CI', $refus->getMessage());
            $this->assertStringContainsString('déjà réservé', $refus->getMessage());
            $this->assertStringContainsString('Client de test', $refus->getMessage());
            $this->assertSame([$conflit], $refus->getConflits());
        }
    }

    public function testLaVerificationLaissePasserUnCreneauLibre(): void
    {
        $verificateur = $this->verificateur(conflits: []);

        $verificateur->verifier($this->vehicule(), $this->periode('09-01 08:00', '09-04 08:00'));
        $this->addToAssertionCount(1);
    }

    public function testUnVehiculeEnMaintenanceNEstJamaisEngageable(): void
    {
        $verificateur = $this->verificateur(conflits: []);
        $enMaintenance = $this->vehicule()->setEtat(EtatVehicule::MAINTENANCE);
        $periode = $this->periode('09-01 08:00', '09-04 08:00');

        $this->assertFalse($verificateur->estDisponible($enMaintenance, $periode));

        $this->expectException(VehiculeIndisponibleException::class);
        $this->expectExceptionMessageMatches('/maintenance/');
        $verificateur->verifier($enMaintenance, $periode);
    }

    /**
     * L'état « loué » décrit le présent, pas l'avenir : il n'interdit pas de
     * réserver le véhicule pour plus tard.
     */
    public function testUnVehiculeLoueResteReservablePourUneAutrePeriode(): void
    {
        $verificateur = $this->verificateur(conflits: []);

        $this->assertTrue($verificateur->estDisponible(
            $this->vehicule()->setEtat(EtatVehicule::LOUE),
            $this->periode('09-20 08:00', '09-22 08:00'),
        ));
    }

    public function testUnePeriodeIncompleteEstRefusee(): void
    {
        $this->expectException(VehiculeIndisponibleException::class);
        $this->expectExceptionMessageMatches('/incomplète/');

        $this->verificateur(conflits: [])->verifier($this->vehicule(), new Periode());
    }

    public function testUneReservationSansVehiculeEstRefusee(): void
    {
        $this->expectException(VehiculeIndisponibleException::class);

        $this->verificateur(conflits: [])->verifierReservation(new Reservation());
    }

    /**
     * Seules les réservations fermes sont interrogées : deux clients peuvent
     * demander le même véhicule, l'agence tranche à la confirmation.
     */
    public function testSeulsLesStatutsFermesSontOpposesANouvelEngagement(): void
    {
        $reservations = $this->createMock(ReservationRepository::class);
        $reservations
            ->expects($this->once())
            ->method('findChevauchant')
            ->with(
                $this->anything(),
                $this->anything(),
                [StatutReservation::CONFIRMEE, StatutReservation::EN_COURS],
                $this->anything(),
            )
            ->willReturn([])
        ;

        $verificateur = new VerificateurDisponibilite(
            $reservations,
            $this->createMock(VehiculeRepository::class),
            $this->createMock(AgentRepository::class),
        );
        $verificateur->conflits($this->vehicule(), $this->periode('09-01 08:00', '09-04 08:00'));
    }

    public function testLesDemandesConcurrentesSontRemonteesSansBloquer(): void
    {
        $demande = $this->reservation(StatutReservation::DEMANDE);

        $reservations = $this->createMock(ReservationRepository::class);
        $reservations
            ->method('findChevauchant')
            ->willReturnCallback(static fn (
                Vehicule $v,
                Periode $p,
                array $statuts,
            ): array => [StatutReservation::DEMANDE] === $statuts ? [$demande] : [])
        ;

        $verificateur = new VerificateurDisponibilite($reservations, $this->createMock(VehiculeRepository::class), $this->createMock(AgentRepository::class));
        $vehicule = $this->vehicule();
        $periode = $this->periode('09-01 08:00', '09-04 08:00');

        $this->assertSame([$demande], $verificateur->demandesConcurrentes($vehicule, $periode));
        $this->assertTrue(
            $verificateur->estDisponible($vehicule, $periode),
            'Une demande concurrente ne doit pas rendre le véhicule indisponible.',
        );
    }

    /**
     * Une réservation qu'on déplace ne doit pas entrer en conflit avec
     * elle-même : elle est transmise au dépôt comme exclusion.
     */
    public function testUneReservationSExclutElleMemeDuControle(): void
    {
        $reservation = $this->reservation(StatutReservation::CONFIRMEE);

        $reservations = $this->createMock(ReservationRepository::class);
        $reservations
            ->expects($this->once())
            ->method('findChevauchant')
            ->with($this->anything(), $this->anything(), $this->anything(), $this->identicalTo($reservation))
            ->willReturn([])
        ;

        $verificateur = new VerificateurDisponibilite($reservations, $this->createMock(VehiculeRepository::class), $this->createMock(AgentRepository::class));
        $verificateur->verifierReservation($reservation);
    }

    public function testLeParcDisponibleEcarteLesVehiculesOccupes(): void
    {
        $libre = $this->vehicule('AA 1111 CI');
        $pris = $this->vehicule('BB 2222 CI');
        $atelier = $this->vehicule('CC 3333 CI')->setEtat(EtatVehicule::MAINTENANCE);

        $vehicules = $this->createMock(VehiculeRepository::class);
        $vehicules->method('findPourAdministration')->willReturn([$libre, $pris, $atelier]);

        $reservations = $this->createMock(ReservationRepository::class);
        $reservations
            ->method('findChevauchant')
            ->willReturnCallback(fn (Vehicule $v): array => $v === $pris ? [$this->reservationFerme()] : [])
        ;

        $disponibles = (new VerificateurDisponibilite($reservations, $vehicules, $this->createMock(AgentRepository::class)))
            ->vehiculesDisponibles($this->periode('09-01 08:00', '09-04 08:00'));

        $this->assertSame([$libre], $disponibles);
    }

    // ---------------------------------------------------------------------
    // Le service : disponibilité du chauffeur
    // ---------------------------------------------------------------------

    public function testUnChauffeurLibreEstAffectable(): void
    {
        $verificateur = $this->verificateurChauffeur(conflits: []);

        $this->assertTrue($verificateur->chauffeurEstDisponible(
            $this->chauffeur(),
            $this->periode('09-01 08:00', '09-04 08:00'),
        ));
    }

    public function testUnChauffeurDejaEnCourseNEstPasAffectable(): void
    {
        $course = $this->reservationFerme();
        $verificateur = $this->verificateurChauffeur(conflits: [$course]);
        $chauffeur = $this->chauffeur();
        $periode = $this->periode('09-02 08:00', '09-05 08:00');

        $this->assertFalse($verificateur->chauffeurEstDisponible($chauffeur, $periode));

        try {
            $verificateur->verifierChauffeur($chauffeur, $periode);
            $this->fail('Un chauffeur déjà en course aurait dû être refusé.');
        } catch (ChauffeurIndisponibleException $refus) {
            $this->assertStringContainsString('Jean Yao', $refus->getMessage());
            $this->assertStringContainsString('conduit déjà', $refus->getMessage());
            $this->assertStringContainsString('AB 1234 CI', $refus->getMessage());
            $this->assertSame([$course], $refus->getConflits());
        }
    }

    /**
     * Deux courses qui se succèdent à la même heure ne sont pas un conflit :
     * c'est la même convention de bornes que pour le véhicule.
     */
    public function testDeuxCoursesJointivesNeSontPasUnConflit(): void
    {
        $matin = $this->periode('09-01 08:00', '09-01 12:00');
        $apresMidi = $this->periode('09-01 12:00', '09-01 18:00');

        $this->assertFalse($matin->chevauche($apresMidi));
    }

    public function testUnAgentQuiNEstPasChauffeurEstRefuse(): void
    {
        $collecteur = $this->agent(TypeAgent::COLLECTEUR, User::ROLE_AGENT_COLLECTEUR);

        $this->expectException(ChauffeurIndisponibleException::class);
        $this->expectExceptionMessageMatches('/n\'est pas un chauffeur/');

        $this->verificateurChauffeur(conflits: [])
            ->verifierChauffeur($collecteur, $this->periode('09-01 08:00', '09-04 08:00'));
    }

    public function testUnChauffeurEnCongeEstRefuse(): void
    {
        $enConge = $this->chauffeur()->setDisponibilite(Disponibilite::CONGE);

        $this->expectException(ChauffeurIndisponibleException::class);
        $this->expectExceptionMessageMatches('/pas affectable/');

        $this->verificateurChauffeur(conflits: [])
            ->verifierChauffeur($enConge, $this->periode('09-01 08:00', '09-04 08:00'));
    }

    public function testUnChauffeurDontLeCompteEstDesactiveEstRefuse(): void
    {
        $chauffeur = $this->chauffeur();
        $chauffeur->getUser()?->setActif(false);

        $this->expectException(ChauffeurIndisponibleException::class);

        $this->verificateurChauffeur(conflits: [])
            ->verifierChauffeur($chauffeur, $this->periode('09-01 08:00', '09-04 08:00'));
    }

    /**
     * Seules les courses fermes comptent : plusieurs demandes peuvent viser le
     * même chauffeur, l'agence tranche à la confirmation.
     */
    public function testSeulesLesCoursesFermesEmpechentUneAffectation(): void
    {
        $reservations = $this->createMock(ReservationRepository::class);
        $reservations
            ->expects($this->once())
            ->method('findChevauchantPourChauffeur')
            ->with(
                $this->anything(),
                $this->anything(),
                [StatutReservation::CONFIRMEE, StatutReservation::EN_COURS],
                $this->anything(),
            )
            ->willReturn([])
        ;

        $this->verificateurAvec($reservations)
            ->conflitsChauffeur($this->chauffeur(), $this->periode('09-01 08:00', '09-04 08:00'));
    }

    public function testUneLocationSansChauffeurNAppelleAucuneVerification(): void
    {
        $reservations = $this->createMock(ReservationRepository::class);
        $reservations->expects($this->never())->method('findChevauchantPourChauffeur');

        $sansChauffeur = $this->reservation(StatutReservation::CONFIRMEE)->setAvecChauffeur(false);

        $this->verificateurAvec($reservations)->verifierChauffeurDeLaReservation($sansChauffeur);
        $this->addToAssertionCount(1);
    }

    public function testLaListeDesChauffeursNeRetientQueLesLibres(): void
    {
        $libre = $this->chauffeur('Kone', 'Awa');
        $occupe = $this->chauffeur('Yao', 'Jean');

        $agents = $this->createMock(AgentRepository::class);
        $agents->method('findAffectables')->willReturn([$libre, $occupe]);

        $reservations = $this->createMock(ReservationRepository::class);
        $reservations
            ->method('findChevauchantPourChauffeur')
            ->willReturnCallback(fn (Agent $a): array => $a === $occupe ? [$this->reservationFerme()] : [])
        ;

        $disponibles = (new VerificateurDisponibilite(
            $reservations,
            $this->createMock(VehiculeRepository::class),
            $agents,
        ))->chauffeursDisponibles($this->periode('09-01 08:00', '09-04 08:00'));

        $this->assertSame([$libre], $disponibles);
    }

    /**
     * Une location avec chauffeur désigné est bien contrôlée, elle : c'est le
     * pendant du test précédent, sans lequel « on ne vérifie pas » pourrait
     * passer pour « on ne vérifie jamais ».
     */
    public function testUneLocationAvecChauffeurEstBienControlee(): void
    {
        $reservation = $this->reservation(StatutReservation::CONFIRMEE)
            ->setAvecChauffeur(true)
            ->setChauffeur($this->chauffeur())
        ;

        $reservations = $this->createMock(ReservationRepository::class);
        $reservations
            ->expects($this->once())
            ->method('findChevauchantPourChauffeur')
            ->willReturn([$this->reservationFerme()])
        ;

        $this->expectException(ChauffeurIndisponibleException::class);

        $this->verificateurAvec($reservations)->verifierChauffeurDeLaReservation($reservation);
    }

    /**
     * Une réservation déclarée avec chauffeur mais dont aucun n'est encore
     * désigné n'a rien à vérifier — il n'y a personne à confronter au
     * planning. Le refus, lui, appartient au guard de la machine à états.
     */
    public function testUneReservationSansChauffeurDesigneNAppelleAucuneVerification(): void
    {
        $reservations = $this->createMock(ReservationRepository::class);
        $reservations->expects($this->never())->method('findChevauchantPourChauffeur');

        $reservation = $this->reservation(StatutReservation::CONFIRMEE)
            ->setAvecChauffeur(true)
            ->setChauffeur(null)
        ;

        $this->verificateurAvec($reservations)->verifierChauffeurDeLaReservation($reservation);
        $this->addToAssertionCount(1);
    }

    /**
     * Une période incomplète est refusée côté chauffeur comme côté véhicule :
     * on ne devine pas des bornes manquantes.
     */
    public function testUnePeriodeIncompleteEstRefuseePourLAffectationDUnChauffeur(): void
    {
        $this->expectException(ChauffeurIndisponibleException::class);
        $this->expectExceptionMessage('incomplète');

        $this->verificateurChauffeur(conflits: [])
            ->verifierChauffeur($this->chauffeur(), new Periode());
    }

    // ---------------------------------------------------------------------
    // Ce que le refus dit à l'appelant
    // ---------------------------------------------------------------------

    /**
     * L'exception transporte les réservations en cause. Sans elles, l'agence
     * ne pourrait qu'annoncer « indisponible », là où elle doit pouvoir dire
     * qui occupe le véhicule et jusqu'à quand.
     */
    public function testLExceptionTransporteLesReservationsEnConflit(): void
    {
        $conflit = $this->reservationFerme();

        try {
            $this->verificateur(conflits: [$conflit])
                ->verifier($this->vehicule(), $this->periode('09-01 08:00', '09-04 08:00'));

            $this->fail('Un créneau occupé devait être refusé.');
        } catch (VehiculeIndisponibleException $refus) {
            $this->assertSame([$conflit], $refus->getConflits());
        }
    }

    /**
     * Quand plusieurs réservations s'opposent, le message en détaille une et
     * dénombre les autres : les énumérer toutes rendrait le refus illisible
     * au guichet.
     */
    public function testLeMessageDeRefusDenombreLesConflitsSupplementaires(): void
    {
        $verificateur = $this->verificateur(conflits: [
            $this->reservationFerme(),
            $this->reservationFerme(),
            $this->reservationFerme(),
        ]);

        try {
            $verificateur->verifier($this->vehicule(), $this->periode('09-01 08:00', '09-04 08:00'));

            $this->fail('Un créneau occupé devait être refusé.');
        } catch (VehiculeIndisponibleException $refus) {
            $this->assertStringContainsString('AB 1234 CI', $refus->getMessage());
            $this->assertStringContainsString('2 autre(s)', $refus->getMessage());
        }
    }

    // ---------------------------------------------------------------------
    // Demandes concurrentes
    // ---------------------------------------------------------------------

    /**
     * Les demandes concurrentes sont interrogées sur le seul statut
     * « demande » : y mêler les statuts fermes ferait remonter des conflits
     * comme de simples signalements.
     */
    public function testLesDemandesConcurrentesNInterrogentQueLeStatutDemande(): void
    {
        $reservations = $this->createMock(ReservationRepository::class);
        $reservations
            ->expects($this->once())
            ->method('findChevauchant')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->identicalTo([StatutReservation::DEMANDE]),
                $this->anything(),
            )
            ->willReturn([])
        ;

        $this->verificateurAvec($reservations)
            ->demandesConcurrentes($this->vehicule(), $this->periode('09-01 08:00', '09-04 08:00'));
    }

    /**
     * La condition SQL doit transcrire exactement Periode::chevauche(). Le
     * test la relit dans le dépôt : si l'une des deux évolue sans l'autre, il
     * échoue.
     */
    public function testLaConditionSqlTranscritLaRegleDeChevauchement(): void
    {
        $source = file_get_contents(__DIR__.'/../../src/Repository/ReservationRepository.php');
        $this->assertNotFalse($source);

        $this->assertStringContainsString("r.periode.debut < :fin", $source);
        $this->assertStringContainsString("r.periode.fin > :debut", $source);
    }

    // ---------------------------------------------------------------------
    // Fabriques
    // ---------------------------------------------------------------------

    /**
     * @param list<Reservation> $conflits
     */
    private function verificateur(array $conflits): VerificateurDisponibilite
    {
        $reservations = $this->createMock(ReservationRepository::class);
        $reservations
            ->method('findChevauchant')
            ->willReturnCallback(static fn (
                Vehicule $v,
                Periode $p,
                array $statuts,
            ): array => [StatutReservation::DEMANDE] === $statuts ? [] : $conflits)
        ;

        return new VerificateurDisponibilite(
            $reservations,
            $this->createMock(VehiculeRepository::class),
            $this->createMock(AgentRepository::class),
        );
    }

    /**
     * @param list<Reservation> $conflits courses opposées au chauffeur
     */
    private function verificateurChauffeur(array $conflits): VerificateurDisponibilite
    {
        $reservations = $this->createMock(ReservationRepository::class);
        $reservations->method('findChevauchantPourChauffeur')->willReturn($conflits);

        return $this->verificateurAvec($reservations);
    }

    private function verificateurAvec(ReservationRepository $reservations): VerificateurDisponibilite
    {
        return new VerificateurDisponibilite(
            $reservations,
            $this->createMock(VehiculeRepository::class),
            $this->createMock(AgentRepository::class),
        );
    }

    private function chauffeur(string $nom = 'Yao', string $prenom = 'Jean'): Agent
    {
        return $this->agent(TypeAgent::CHAUFFEUR, User::ROLE_CHAUFFEUR, $nom, $prenom);
    }

    private function agent(TypeAgent $type, string $role, string $nom = 'Yao', string $prenom = 'Jean'): Agent
    {
        $user = (new User())
            ->setEmail(mb_strtolower($prenom.'.'.$nom).'@metho-services.fr')
            ->setNom($nom)
            ->setPrenom($prenom)
            ->setRoles([$role])
        ;

        return new Agent($user, $type);
    }

    private function reservationFerme(): Reservation
    {
        return $this->reservation(StatutReservation::CONFIRMEE);
    }

    private function reservation(StatutReservation $statut): Reservation
    {
        return (new Reservation(
            $this->vehicule(),
            (new Client())->setNom('Client de test')->setLieuHabitation('Abidjan'),
            $this->periode('09-01 08:00', '09-04 08:00'),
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

    private function periode(string $debut, string $fin): Periode
    {
        return new Periode(
            new \DateTimeImmutable('2026-'.$debut),
            new \DateTimeImmutable('2026-'.$fin),
        );
    }
}
