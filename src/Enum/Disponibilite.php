<?php

namespace App\Enum;

/**
 * État de disponibilité d'un agent, utilisé pour l'affectation des tournées
 * et des courses.
 */
enum Disponibilite: string
{
    case DISPONIBLE = 'disponible';
    case EN_MISSION = 'en_mission';
    case CONGE = 'conge';
    case INDISPONIBLE = 'indisponible';

    public function libelle(): string
    {
        return match ($this) {
            self::DISPONIBLE => 'Disponible',
            self::EN_MISSION => 'En mission',
            self::CONGE => 'En congé',
            self::INDISPONIBLE => 'Indisponible',
        };
    }

    /**
     * Seul l'état DISPONIBLE autorise une nouvelle affectation.
     */
    public function estAffectable(): bool
    {
        return self::DISPONIBLE === $this;
    }
}
