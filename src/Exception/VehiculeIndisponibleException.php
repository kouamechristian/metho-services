<?php

namespace App\Exception;

use App\Entity\Reservation;

/**
 * Levée lorsqu'un véhicule est engagé sur une période déjà occupée.
 *
 * L'exception porte les réservations en conflit : l'appelant peut ainsi
 * expliquer le refus — « déjà réservé du 3 au 5 par tel client » — au lieu de
 * se contenter d'un message générique.
 */
class VehiculeIndisponibleException extends \DomainException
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
