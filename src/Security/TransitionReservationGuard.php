<?php

namespace App\Security;

use App\Entity\Reservation;
use App\Exception\VehiculeIndisponibleException;
use App\Service\VerificateurDisponibilite;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Workflow\Event\GuardEvent;

/**
 * Adosse chaque transition de la machine à états `reservation` à une
 * habilitation, et porte la règle qui interdit la double réservation.
 *
 * Le contrôle de disponibilité est posé **ici** plutôt que dans le seul
 * contrôleur : la confirmation devient alors réellement impossible d'où
 * qu'elle soit déclenchée, et le bouton correspondant disparaît de la vue de
 * suivi dès qu'un autre client occupe le créneau.
 */
#[AsEventListener(event: 'workflow.reservation.guard')]
final class TransitionReservationGuard
{
    /**
     * Habilitations acceptées par transition : l'une d'elles suffit.
     *
     * Le départ et le retour du véhicule relèvent du chauffeur
     * (COURSE_UPDATE_STATUS) ; l'encadrement, qui valide les réservations,
     * peut les saisir à sa place — indispensable pour une location sans
     * chauffeur, où personne d'autre ne pourrait le faire.
     *
     * @var array<string, list<string>>
     */
    private const HABILITATIONS = [
        'confirmer' => [Permission::RESERVATION_VALIDATE],
        'demarrer' => [Permission::COURSE_UPDATE_STATUS, Permission::RESERVATION_VALIDATE],
        'terminer' => [Permission::COURSE_UPDATE_STATUS, Permission::RESERVATION_VALIDATE],
        'annuler' => [Permission::RESERVATION_VALIDATE],
    ];

    public function __construct(
        private readonly Security $security,
        private readonly VerificateurDisponibilite $disponibilite,
    ) {
    }

    public function __invoke(GuardEvent $event): void
    {
        $reservation = $event->getSubject();

        if (!$reservation instanceof Reservation) {
            return;
        }

        $transition = $event->getTransition()->getName();

        $this->verifierHabilitation($event, $reservation, $transition);
        $this->verifierDisponibilite($event, $reservation, $transition);
        $this->verifierChauffeur($event, $reservation, $transition);
    }

    private function verifierHabilitation(GuardEvent $event, Reservation $reservation, string $transition): void
    {
        $acceptees = self::HABILITATIONS[$transition] ?? [];

        foreach ($acceptees as $habilitation) {
            if ($this->security->isGranted($habilitation, $reservation)) {
                return;
            }
        }

        if ([] !== $acceptees) {
            $event->setBlocked(true, sprintf(
                'Habilitation %s requise pour cette opération.',
                implode(' ou ', $acceptees),
            ));
        }
    }

    /**
     * C'est la confirmation qui engage le véhicule : tant qu'une réservation
     * reste à l'état de demande, plusieurs clients peuvent viser le même
     * créneau. Le départ est revérifié pour la même raison — les dates ont pu
     * être déplacées entre-temps.
     */
    private function verifierDisponibilite(GuardEvent $event, Reservation $reservation, string $transition): void
    {
        if (!in_array($transition, ['confirmer', 'demarrer'], true)) {
            return;
        }

        try {
            $this->disponibilite->verifierReservation($reservation);
        } catch (VehiculeIndisponibleException $indisponible) {
            $event->setBlocked(true, $indisponible->getMessage());
        }
    }

    /**
     * Un véhicule loué avec chauffeur ne part pas sans conducteur désigné.
     */
    private function verifierChauffeur(GuardEvent $event, Reservation $reservation, string $transition): void
    {
        if ('demarrer' !== $transition) {
            return;
        }

        if ($reservation->isAvecChauffeur() && null === $reservation->getChauffeur()) {
            $event->setBlocked(true, 'Aucun chauffeur n\'est affecté : le véhicule ne peut pas partir.');
        }
    }
}
