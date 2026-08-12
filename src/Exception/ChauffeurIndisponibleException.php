<?php

namespace App\Exception;

use App\Entity\Reservation;

/**
 * Levée lorsqu'un chauffeur est affecté à une location alors qu'il conduit
 * déjà sur la même période.
 *
 * Comme pour le véhicule, l'exception porte les réservations en conflit :
 * l'appelant peut ainsi expliquer le refus — « déjà en course du 3 au 5 » — au
 * lieu de se contenter d'un message générique.
 */
class ChauffeurIndisponibleException extends \DomainException
{
    /**
     * @param list<Reservation> $conflits
     */
    public function __construct(
        string $message,
        private readonly array $conflits = [],
    ) {
        parent::__construct($message);
    }

    /**
     * @return list<Reservation>
     */
    public function getConflits(): array
    {
        return $this->conflits;
    }
}
