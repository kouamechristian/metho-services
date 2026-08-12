<?php

namespace App\Service;

use App\Entity\Periode;
use App\Entity\Reservation;
use App\Entity\Vehicule;
use App\Enum\EtatVehicule;

/**
 * Construit la grille de disponibilité du parc : une ligne par véhicule, une
 * colonne par journée.
 *
 * Le service est volontairement sans dépendance — il ne lit que les véhicules
 * et les réservations qu'on lui passe, et ne décide de rien d'autre que de
 * l'affichage. La règle de chevauchement reste celle de App\Entity\Periode :
 * une journée est occupée si la réservation recouvre l'intervalle
 * `[jour 0 h, lendemain 0 h[`.
 */
final class CalendrierParc
{
    /** Journée sans réservation ni immobilisation. */
    public const LIBRE = 'libre';

    /** Journée couverte par une demande non encore tranchée. */
    public const DEMANDE = 'demande';

    /** Journée couverte par une réservation confirmée. */
    public const RESERVE = 'reserve';

    /** Journée couverte par une location en cours. */
    public const EN_COURS = 'en_cours';

    /** Journée terminée, conservée pour la lecture du passé récent. */
    public const TERMINE = 'termine';

    /** Véhicule immobilisé à l'atelier : indisponible sur toute la fenêtre. */
    public const MAINTENANCE = 'maintenance';

    /**
     * @param list<Vehicule>    $vehicules
     * @param list<Reservation> $reservations réservations touchant la fenêtre, annulations exclues
     *
     * @return list<array{
     *     vehicule: Vehicule,
     *     jours: list<array{date: \DateTimeImmutable, etat: string, reservation: ?Reservation}>,
     *     occupation: int
     * }>
     */
    public function construire(array $vehicules, array $reservations, Periode $fenetre): array
    {
        $jours = $fenetre->joursCouverts();
        $lignes = [];

        foreach ($vehicules as $vehicule) {
            $cellules = [];
            $occupees = 0;

            foreach ($jours as $jour) {
                $cellule = $this->cellule($vehicule, $reservations, $jour);
                $cellules[] = $cellule;

                if (self::LIBRE !== $cellule['etat']) {
                    ++$occupees;
                }
            }

            $lignes[] = [
                'vehicule' => $vehicule,
                'jours' => $cellules,
                'occupation' => [] === $jours ? 0 : (int) round(100 * $occupees / count($jours)),
            ];
        }

        return $lignes;
    }

    /**
     * Journées de la fenêtre, pour l'en-tête du tableau.
     *
     * @return list<\DateTimeImmutable>
     */
    public function jours(Periode $fenetre): array
    {
        return $fenetre->joursCouverts();
    }

    /**
     * État d'une journée pour un véhicule.
     *
     * La réservation la plus engageante l'emporte : une location en cours
     * prime sur une simple demande, pour qu'une case ne présente jamais un
     * véhicule comme libre alors qu'il est sorti.
     *
     * @param list<Reservation> $reservations
     *
     * @return array{date: \DateTimeImmutable, etat: string, reservation: ?Reservation}
     */
    private function cellule(Vehicule $vehicule, array $reservations, \DateTimeImmutable $jour): array
    {
        if (EtatVehicule::MAINTENANCE === $vehicule->getEtat()) {
            return ['date' => $jour, 'etat' => self::MAINTENANCE, 'reservation' => null];
        }

        $journee = Periode::journees($jour, $jour);
        $retenue = null;
        $rangRetenu = -1;

        foreach ($reservations as $reservation) {
            if ($reservation->getVehicule() !== $vehicule || !$reservation->getPeriode()->chevauche($journee)) {
                continue;
            }

            $etat = $this->etatDe($reservation);
            $rang = $this->priorite($etat);

            if ($rang > $rangRetenu) {
                $retenue = $reservation;
                $rangRetenu = $rang;
            }
        }

        return [
            'date' => $jour,
            'etat' => null === $retenue ? self::LIBRE : $this->etatDe($retenue),
            'reservation' => $retenue,
        ];
    }

    private function etatDe(Reservation $reservation): string
    {
        return match ($reservation->getStatut()->value) {
            'demande' => self::DEMANDE,
            'confirmee' => self::RESERVE,
            'en_cours' => self::EN_COURS,
            default => self::TERMINE,
        };
    }

    private function priorite(string $etat): int
    {
        return match ($etat) {
            self::EN_COURS => 4,
            self::RESERVE => 3,
            self::DEMANDE => 2,
            self::TERMINE => 1,
            default => 0,
        };
    }
}
