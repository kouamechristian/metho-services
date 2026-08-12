<?php

namespace App\Tests\Workflow;

use App\Entity\Client;
use App\Entity\MontantFige;
use App\Entity\Periode;
use App\Entity\Reservation;
use App\Entity\Vehicule;
use App\Enum\CategorieVehicule;
use App\Enum\StatutReservation;
use App\Security\TransitionReservationGuard;
use App\Workflow\EnumMarkingStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Workflow\Definition;
use Symfony\Component\Workflow\StateMachine;
use Symfony\Component\Workflow\Transition;
use Symfony\Component\Yaml\Yaml;

/**
 * La machine à états est montée à partir du vrai workflow.yaml : le test
 * porte sur la configuration réellement déployée, et non sur une copie.
 *
 * Ni les habilitations ni le contrôle de disponibilité ne sont évalués ici —
 * le guard qui les applique est branché sur le dispatcher de l'application.
 * La règle de non-chevauchement est vérifiée par
 * tests/Service/VerificateurDisponibiliteTest.php.
 */
class ReservationWorkflowTest extends TestCase
{
    private const CONFIG = __DIR__.'/../../config/packages/workflow.yaml';

    private StateMachine $machine;

    /** @var array<string, mixed> */
    private array $config;

    protected function setUp(): void
    {
        $this->config = Yaml::parseFile(self::CONFIG)['framework']['workflows']['reservation'];

        $transitions = [];
        foreach ($this->config['transitions'] as $nom => $definition) {
            // FrameworkBundle éclate `from: [a, b]` en autant de transitions
            // homonymes pour une machine à états : on reproduit ce montage.
            foreach ((array) $definition['from'] as $depuis) {
                $transitions[] = new Transition($nom, $depuis, $definition['to']);
            }
        }

        $this->machine = new StateMachine(
            new Definition($this->config['places'], $transitions),
            new EnumMarkingStore(StatutReservation::class),
            null,
            'reservation',
        );
    }

    public function testLesPlacesCorrespondentExactementAuxStatuts(): void
    {
        $places = $this->config['places'];
        sort($places);

        $statuts = array_map(static fn (StatutReservation $s): string => $s->value, StatutReservation::cases());
        sort($statuts);

        $this->assertSame(
            $statuts,
            $places,
            'workflow.yaml et StatutReservation ne décrivent pas les mêmes statuts.',
        );
    }

    public function testLeStatutInitialEstUneDemande(): void
    {
        $this->assertSame(StatutReservation::DEMANDE->value, $this->config['initial_marking']);
        $this->assertSame(StatutReservation::DEMANDE, $this->reservation()->getStatut());
    }

    public function testLeParcoursNominalVaDeLaDemandeAuRetour(): void
    {
        $reservation = $this->reservation();

        $parcours = [
            'confirmer' => StatutReservation::CONFIRMEE,
            'demarrer' => StatutReservation::EN_COURS,
            'terminer' => StatutReservation::TERMINEE,
        ];

        foreach ($parcours as $transition => $attendu) {
            $this->assertTrue(
                $this->machine->can($reservation, $transition),
                sprintf('« %s » devrait être possible.', $transition),
            );
            $this->machine->apply($reservation, $transition);
            $this->assertSame($attendu, $reservation->getStatut());
        }
    }

    public function testLeMarkingStoreConserveUnStatutType(): void
    {
        $reservation = $this->reservation();
        $this->machine->apply($reservation, 'confirmer');

        $this->assertInstanceOf(StatutReservation::class, $reservation->getStatut());
        $this->assertSame(StatutReservation::CONFIRMEE, $reservation->getStatut());
    }

    public function testLesSautsDEtapeSontRefuses(): void
    {
        $reservation = $this->reservation();

        foreach (['demarrer', 'terminer'] as $transition) {
            $this->assertFalse(
                $this->machine->can($reservation, $transition),
                sprintf('« %s » ne doit pas être possible depuis DEMANDE.', $transition),
            );
        }
    }

    public function testUneTransitionInterditeLeveUneException(): void
    {
        $this->expectException(\Symfony\Component\Workflow\Exception\NotEnabledTransitionException::class);

        $this->machine->apply($this->reservation(), 'terminer');
    }

    public function testLAnnulationResteOuverteJusquAuRetourDuVehicule(): void
    {
        foreach ([null, 'confirmer', 'demarrer'] as $etape) {
            $reservation = $this->reservation();

            if (null !== $etape) {
                $this->avancerJusqua($reservation, $etape);
            }

            $this->assertTrue(
                $this->machine->can($reservation, 'annuler'),
                sprintf('L\'annulation doit rester possible au statut « %s ».', $reservation->getStatut()->value),
            );
        }
    }

    public function testUneLocationTermineeNAdmetPlusAucuneTransition(): void
    {
        $reservation = $this->reservation();
        $this->avancerJusqua($reservation, 'terminer');

        $this->assertSame(StatutReservation::TERMINEE, $reservation->getStatut());
        $this->assertSame([], $this->machine->getEnabledTransitions($reservation));
        $this->assertTrue($reservation->getStatut()->estFinal());
    }

    public function testUneReservationAnnuleeNAdmetPlusAucuneTransition(): void
    {
        $reservation = $this->reservation();
        $this->machine->apply($reservation, 'annuler');

        $this->assertSame(StatutReservation::ANNULEE, $reservation->getStatut());
        $this->assertSame([], $this->machine->getEnabledTransitions($reservation));
    }

    public function testChaqueTransitionEstAdosseeAUneHabilitation(): void
    {
        $reflexion = new \ReflectionClass(TransitionReservationGuard::class);
        /** @var array<string, list<string>> $habilitations */
        $habilitations = $reflexion->getConstant('HABILITATIONS');

        $declarees = array_keys($this->config['transitions']);
        sort($declarees);

        $gardees = array_keys($habilitations);
        sort($gardees);

        $this->assertSame(
            $declarees,
            $gardees,
            'Toute transition doit être adossée à une habilitation dans TransitionReservationGuard.',
        );

        foreach ($habilitations as $transition => $acceptees) {
            $this->assertNotEmpty(
                $acceptees,
                sprintf('La transition « %s » doit exiger au moins une habilitation.', $transition),
            );
        }
    }

    /**
     * Seuls les statuts fermes immobilisent le véhicule : c'est ce prédicat
     * qui décide de la double réservation.
     */
    public function testSeulesLesReservationsFermesImmobilisentLeVehicule(): void
    {
        $this->assertFalse(StatutReservation::DEMANDE->immobiliseLeVehicule());
        $this->assertTrue(StatutReservation::CONFIRMEE->immobiliseLeVehicule());
        $this->assertTrue(StatutReservation::EN_COURS->immobiliseLeVehicule());
        $this->assertFalse(StatutReservation::TERMINEE->immobiliseLeVehicule());
        $this->assertFalse(StatutReservation::ANNULEE->immobiliseLeVehicule());

        $this->assertSame(
            [StatutReservation::CONFIRMEE, StatutReservation::EN_COURS],
            StatutReservation::immobilisants(),
        );
    }

    private function avancerJusqua(Reservation $reservation, string $derniereTransition): void
    {
        foreach (['confirmer', 'demarrer', 'terminer'] as $transition) {
            $this->machine->apply($reservation, $transition);

            if ($transition === $derniereTransition) {
                return;
            }
        }
    }

    private function reservation(): Reservation
    {
        return new Reservation(
            (new Vehicule())
                ->setImmatriculation('AB 1234 CI')
                ->setMarque('Toyota')
                ->setModele('Hilux')
                ->setCategorie(CategorieVehicule::PICKUP)
                ->setNombrePlaces(5),
            (new Client())->setNom('Client de test')->setLieuHabitation('Abidjan'),
            new Periode(
                new \DateTimeImmutable('2026-09-01 08:00'),
                new \DateTimeImmutable('2026-09-04 08:00'),
            ),
            new MontantFige(90000, 'Location pick-up — 3 jours'),
        );
    }
}
