<?php

namespace App\Enum;

/**
 * Les trois pôles d'activité de l'agence.
 */
enum Pole: string
{
    case MARCHE = 'marche';
    case PRESTATION = 'prestation';
    case LOCATION = 'location';

    public function libelle(): string
    {
        return match ($this) {
            self::MARCHE => 'Marché',
            self::PRESTATION => 'Prestations',
            self::LOCATION => 'Location de véhicules',
        };
    }
}
