<?php

namespace App\Enum;

/**
 * Mode de calcul d'une formule tarifaire.
 */
enum TypeTarif: string
{
    /** Montant unique, quelle que soit la quantité ou la durée. */
    case FORFAIT = 'forfait';

    /** Montant dépendant d'une durée (ex. audiovisuel : 1 min, 1 min 30, 3 min). */
    case PAR_DUREE = 'par_duree';

    /** Montant multiplié par le nombre de jours (ex. location de véhicule). */
    case PAR_JOUR = 'par_jour';

    /** Montant dépendant de l'option retenue dans un catalogue. */
    case PAR_OPTION = 'par_option';

    public function libelle(): string
    {
        return match ($this) {
            self::FORFAIT => 'Forfait',
            self::PAR_DUREE => 'Par durée',
            self::PAR_JOUR => 'Par jour',
            self::PAR_OPTION => 'Par option',
        };
    }

    /**
     * Types pour lesquels des paliers tarifaires ont un sens. Les autres se
     * contentent du montant de base de la formule.
     */
    public function acceptePaliers(): bool
    {
        return match ($this) {
            self::PAR_DUREE, self::PAR_OPTION => true,
            self::FORFAIT, self::PAR_JOUR => false,
        };
    }

    /**
     * Unité dans laquelle sont exprimées les bornes des paliers, pour guider
     * la saisie dans le back office.
     */
    public function uniteBornes(): ?string
    {
        return match ($this) {
            self::PAR_DUREE => 'secondes',
            self::PAR_OPTION => 'rang de l\'option',
            self::PAR_JOUR, self::FORFAIT => null,
        };
    }
}
