<?php

namespace App\Service;

/**
 * Taux d'occupation du parc de véhicules sur une période.
 *
 * L'unité de mesure est le **véhicule-jour** : un parc de 4 véhicules observé
 * sur 30 jours offre 120 véhicules-jours. Compter en réservations donnerait un
 * taux insensible à la durée — dix locations d'une journée pèseraient autant
 * que dix locations d'une semaine.
 *
 * Trois natures d'occupation sont distinguées, parce qu'elles n'appellent pas
 * la même décision : une journée **louée** est du chiffre d'affaires, une
 * journée en **maintenance** est une immobilisation à raccourcir, une journée
 * **libre** est une occasion manquée.
 *
 * Objet immuable, produit exclusivement par TableauDeBord.
 */
final class OccupationParc
{
    public function __construct(
        public readonly int $vehicules,
        public readonly int $jours,
        /** Véhicules-jours couverts par une réservation ferme ou en cours. */
        public readonly int $joursLoues = 0,
        /** Véhicules-jours immobilisés à l'atelier. */
        public readonly int $joursMaintenance = 0,
        /** Véhicules-jours couverts par une demande non encore tranchée. */
        public readonly int $joursDemandes = 0,
    ) {
    }

    /**
     * Capacité totale de la période, en véhicules-jours.
     */
    public function capacite(): int
    {
        return $this->vehicules * $this->jours;
    }

    /**
     * Taux d'occupation : part de la capacité réellement louée, en
     * pourcentage entier.
     *
     * Les journées de maintenance restent au dénominateur : un véhicule
     * immobilisé n'a pas cessé d'appartenir au parc, et l'écarter donnerait un
     * taux flatteur qui masquerait précisément le problème.
     */
    public function taux(): int
    {
        $capacite = $this->capacite();

        return $capacite > 0 ? (int) round(100 * $this->joursLoues / $capacite) : 0;
    }

    /**
     * Part de la capacité immobilisée à l'atelier.
     */
    public function tauxImmobilisation(): int
    {
        $capacite = $this->capacite();

        return $capacite > 0 ? (int) round(100 * $this->joursMaintenance / $capacite) : 0;
    }

    /**
     * Véhicules-jours ni loués ni immobilisés.
     */
    public function joursLibres(): int
    {
        return max(0, $this->capacite() - $this->joursLoues - $this->joursMaintenance);
    }

    public function tauxDisponibilite(): int
    {
        $capacite = $this->capacite();

        return $capacite > 0 ? (int) round(100 * $this->joursLibres() / $capacite) : 0;
    }

    public function parcVide(): bool
    {
        return 0 === $this->vehicules;
    }
}
