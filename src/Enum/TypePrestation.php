<?php

namespace App\Enum;

/**
 * Nature d'une prestation du pôle Prestations.
 */
enum TypePrestation: string
{
    case COMMUNICATION = 'communication';
    case INFOGRAPHIE = 'infographie';
    case AUDIOVISUEL = 'audiovisuel';
    case COUVERTURE_MEDIATIQUE = 'couverture_mediatique';
    case REPORTAGE_PHOTO = 'reportage_photo';
    case EVENEMENTIEL = 'evenementiel';

    public function libelle(): string
    {
        return match ($this) {
            self::COMMUNICATION => 'Communication',
            self::INFOGRAPHIE => 'Infographie',
            self::AUDIOVISUEL => 'Audiovisuel',
            self::COUVERTURE_MEDIATIQUE => 'Couverture médiatique',
            self::REPORTAGE_PHOTO => 'Reportage photo',
            self::EVENEMENTIEL => 'Événementiel',
        };
    }

    /**
     * Prestations qui se déroulent chez le client ou sur un site : le lieu
     * devient alors une information indispensable.
     */
    public function seDerouleSurPlace(): bool
    {
        return match ($this) {
            self::AUDIOVISUEL, self::COUVERTURE_MEDIATIQUE,
            self::REPORTAGE_PHOTO, self::EVENEMENTIEL => true,
            self::COMMUNICATION, self::INFOGRAPHIE => false,
        };
    }

    /**
     * Prestations dont le tarif dépend usuellement d'une durée — ce sont
     * elles qui exploitent les paliers d'une formule PAR_DUREE.
     */
    public function estFactureeALaDuree(): bool
    {
        return match ($this) {
            self::AUDIOVISUEL, self::COUVERTURE_MEDIATIQUE => true,
            default => false,
        };
    }
}
