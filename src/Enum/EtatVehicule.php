<?php

namespace App\Enum;

/**
 * État d'un véhicule du parc.
 *
 * Ces trois états décrivent la disponibilité matérielle du véhicule, pas le
 * cycle de vie d'une réservation : un véhicule passe en LOUE parce qu'il a
 * quitté le parc, en MAINTENANCE parce qu'il est immobilisé à l'atelier.
 */
enum EtatVehicule: string
{
    case DISPONIBLE = 'disponible';
    case LOUE = 'loue';
    case MAINTENANCE = 'maintenance';

    public function libelle(): string
    {
        return match ($this) {
            self::DISPONIBLE => 'Disponible',
            self::LOUE => 'Loué',
            self::MAINTENANCE => 'En maintenance',
        };
    }

    /**
     * Seul un véhicule disponible peut être engagé sur une nouvelle
     * réservation.
     */
    public function estLouable(): bool
    {
        return self::DISPONIBLE === $this;
    }

    /**
     * Ton du badge, dans le vocabulaire commun à toutes les énumérations de
     * statut (voir StatutCommandeMarche::couleur()).
     *
     * L'énumération nomme une **intention** — favorable, neutre, défavorable —
     * et non une classe CSS : c'est le gabarit qui la traduit, et changer de
     * feuille de style ne doit pas toucher au domaine.
     */
    public function couleur(): string
    {
        return match ($this) {
            self::DISPONIBLE => 'creation',
            self::LOUE => 'modification',
            self::MAINTENANCE => 'suppression',
        };
    }
}
