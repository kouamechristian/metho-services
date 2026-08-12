<?php

namespace App\Enum;

/**
 * Catégorie commerciale d'un véhicule du parc.
 *
 * Elle sert au classement de la flotte et au choix du véhicule adapté à une
 * demande ; le tarif, lui, ne se déduit pas de la catégorie mais de la grille
 * tarifaire (voir App\Entity\Formule).
 */
enum CategorieVehicule: string
{
    case BERLINE = 'berline';
    case SUV = 'suv';
    case PICKUP = 'pickup';
    case UTILITAIRE = 'utilitaire';
    case MINIBUS = 'minibus';
    case BUS = 'bus';
    case MOTO = 'moto';

    public function libelle(): string
    {
        return match ($this) {
            self::BERLINE => 'Berline',
            self::SUV => 'SUV / 4x4',
            self::PICKUP => 'Pick-up',
            self::UTILITAIRE => 'Utilitaire',
            self::MINIBUS => 'Minibus',
            self::BUS => 'Bus',
            self::MOTO => 'Moto',
        };
    }

    /**
     * Nombre de places au-delà duquel une saisie est vraisemblablement une
     * erreur pour cette catégorie. Sert de garde-fou à la validation, pas de
     * caractéristique du véhicule : c'est bien la valeur saisie qui est
     * enregistrée.
     */
    public function placesMax(): int
    {
        return match ($this) {
            self::MOTO => 2,
            self::BERLINE, self::PICKUP => 7,
            self::SUV, self::UTILITAIRE => 9,
            self::MINIBUS => 30,
            self::BUS => 70,
        };
    }
}
