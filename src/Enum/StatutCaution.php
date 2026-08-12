<?php

namespace App\Enum;

/**
 * Sort d'une caution consignée à la prise du véhicule.
 *
 * Tant que la location n'est pas close, la caution est simplement CONSIGNEE :
 * l'agence détient une somme qui ne lui appartient pas. Au retour du véhicule,
 * elle est RESTITUEE — le cas nominal — ou RETENUE, en tout ou partie, pour
 * couvrir un dommage, un carburant manquant ou un retard.
 *
 * Une caution retenue n'est pas un chiffre d'affaires de location : c'est une
 * indemnité. Les deux ne sont additionnés nulle part.
 */
enum StatutCaution: string
{
    case CONSIGNEE = 'consignee';
    case RESTITUEE = 'restituee';
    case RETENUE = 'retenue';

    public function libelle(): string
    {
        return match ($this) {
            self::CONSIGNEE => 'Consignée',
            self::RESTITUEE => 'Restituée',
            self::RETENUE => 'Retenue',
        };
    }

    /**
     * La caution a-t-elle été réglée ? Une caution consignée reste due au
     * client tant que la location n'est pas soldée.
     */
    public function estReglee(): bool
    {
        return self::CONSIGNEE !== $this;
    }

    /**
     * Suffixe de classe CSS pour les badges du back office.
     */
    public function couleur(): string
    {
        return match ($this) {
            self::RESTITUEE => 'creation',
            self::RETENUE => 'suppression',
            self::CONSIGNEE => 'modification',
        };
    }
}
