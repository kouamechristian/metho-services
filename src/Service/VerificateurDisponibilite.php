<?php

namespace App\Service;

use App\Entity\Agent;
use App\Entity\Periode;
use App\Entity\Reservation;
use App\Entity\Vehicule;
use App\Enum\EtatVehicule;
use App\Enum\StatutReservation;
use App\Enum\TypeAgent;
use App\Exception\ChauffeurIndisponibleException;
use App\Exception\VehiculeIndisponibleException;
use App\Repository\AgentRepository;
use App\Repository\ReservationRepository;
use App\Repository\VehiculeRepository;

/**
 * Autorité unique en matière de disponibilité, pour le véhicule **comme pour
 * le chauffeur**.
 *
 * Toute écriture qui engage l'un ou l'autre — création d'une réservation,
 * confirmation, déplacement de dates, affectation d'un conducteur — passe par
 * ce service. C'est lui qui interdit la double réservation ; aucun contrôleur
 * ne décide seul qu'un véhicule ou un chauffeur est libre.
 *
 * Deux niveaux d'occupation sont distingués, parce qu'ils n'appellent pas la
 * même réponse :
 *
 *  • les réservations **fermes** (confirmée, en cours) immobilisent le
 *    véhicule : elles font échouer tout nouvel engagement sur la période ;
 *  • les **demandes** ne bloquent rien — plusieurs clients peuvent solliciter
 *    le même véhicule aux mêmes dates — mais sont signalées, pour que
 *    l'agence sache qu'en confirmer une éliminera les autres.
 *
 * La notion de chevauchement elle-même n'est pas définie ici : elle appartient
 * à App\Entity\Periode, dont ReservationRepository transcrit la règle en SQL.
 */
final class VerificateurDisponibilite
{
    public function __construct(
        private readonly ReservationRepository $reservations,
        private readonly VehiculeRepository $vehicules,
        private readonly AgentRepository $agents,
    ) {
    }

    /**
     * Réservations fermes qui interdisent d'engager le véhicule sur la
     * période. Un tableau vide signifie que le créneau est libre.
     *
     * @param ?Reservation $exclue réservation en cours de modification, à ignorer
     *
     * @return list<Reservation>
     */
    public function conflits(Vehicule $vehicule, Periode $periode, ?Reservation $exclue = null): array
    {
        return $this->reservations->findChevauchant(
            $vehicule,
            $periode,
            StatutReservation::immobilisants(),
            $exclue,
        );
    }

    /**
     * Demandes non encore tranchées qui visent le même créneau. Elles
     * n'empêchent rien : c'est une information pour l'agence.
     *
     * @return list<Reservation>
     */
    public function demandesConcurrentes(Vehicule $vehicule, Periode $periode, ?Reservation $exclue = null): array
    {
        return $this->reservations->findChevauchant(
            $vehicule,
            $periode,
            [StatutReservation::DEMANDE],
            $exclue,
        );
    }

    /**
     * Le véhicule peut-il être engagé sur cette période ?
     */
    public function estDisponible(Vehicule $vehicule, Periode $periode, ?Reservation $exclue = null): bool
    {
        return null === $this->motifDIndisponibilite($vehicule)
            && [] === $this->conflits($vehicule, $periode, $exclue);
    }

    /**
     * Contrôle bloquant, à appeler avant toute écriture qui engage le
     * véhicule.
     *
     * @throws VehiculeIndisponibleException si la période est déjà prise ou
     *                                       si le véhicule est immobilisé
     */
    public function verifier(Vehicule $vehicule, Periode $periode, ?Reservation $exclue = null): void
    {
        if (!$periode->estComplete()) {
            throw new VehiculeIndisponibleException(
                'La période de réservation est incomplète : impossible de vérifier la disponibilité.'
            );
        }

        if (null !== $motif = $this->motifDIndisponibilite($vehicule)) {
            throw new VehiculeIndisponibleException($motif);
        }

        $conflits = $this->conflits($vehicule, $periode, $exclue);

        if ([] !== $conflits) {
            throw new VehiculeIndisponibleException(
                $this->messageDeConflit($vehicule, $conflits),
                $conflits,
            );
        }
    }

    /**
     * Même contrôle, appliqué à une réservation existante — le cas courant :
     * on vérifie sa propre période sans se compter soi-même.
     *
     * @throws VehiculeIndisponibleException
     */
    public function verifierReservation(Reservation $reservation): void
    {
        $vehicule = $reservation->getVehicule();

        if (null === $vehicule) {
            throw new VehiculeIndisponibleException('La réservation ne porte sur aucun véhicule.');
        }

        $this->verifier($vehicule, $reservation->getPeriode(), $reservation);
    }

    // -----------------------------------------------------------------
    // Disponibilité d'un chauffeur
    // -----------------------------------------------------------------

    /**
     * Courses fermes qui empêchent d'affecter ce chauffeur sur la période. Un
     * chauffeur ne conduit qu'un véhicule à la fois.
     *
     * Seules les réservations fermes comptent, pour la même raison que côté
     * véhicule : plusieurs demandes peuvent viser le même chauffeur, l'agence
     * tranche à la confirmation.
     *
     * @return list<Reservation>
     */
    public function conflitsChauffeur(Agent $chauffeur, Periode $periode, ?Reservation $exclue = null): array
    {
        return $this->reservations->findChevauchantPourChauffeur(
            $chauffeur,
            $periode,
            StatutReservation::immobilisants(),
            $exclue,
        );
    }

    /**
     * Le chauffeur peut-il prendre cette course ?
     */
    public function chauffeurEstDisponible(Agent $chauffeur, Periode $periode, ?Reservation $exclue = null): bool
    {
        return null === $this->motifDIndisponibiliteChauffeur($chauffeur)
            && [] === $this->conflitsChauffeur($chauffeur, $periode, $exclue);
    }

    /**
     * Contrôle bloquant, à appeler avant toute affectation.
     *
     * @throws ChauffeurIndisponibleException si le chauffeur conduit déjà sur
     *                                        la période, n'est pas un
     *                                        chauffeur, ou n'est pas
     *                                        affectable
     */
    public function verifierChauffeur(Agent $chauffeur, Periode $periode, ?Reservation $exclue = null): void
    {
        if (!$periode->estComplete()) {
            throw new ChauffeurIndisponibleException(
                'La période de réservation est incomplète : impossible de vérifier la disponibilité du chauffeur.'
            );
        }

        if (null !== $motif = $this->motifDIndisponibiliteChauffeur($chauffeur)) {
            throw new ChauffeurIndisponibleException($motif);
        }

        $conflits = $this->conflitsChauffeur($chauffeur, $periode, $exclue);

        if ([] !== $conflits) {
            throw new ChauffeurIndisponibleException(
                $this->messageDeConflitChauffeur($chauffeur, $conflits),
                $conflits,
            );
        }
    }

    /**
     * Même contrôle appliqué à une réservation existante. Sans objet pour une
     * location sans chauffeur ou tant qu'aucun chauffeur n'est désigné.
     *
     * @throws ChauffeurIndisponibleException
     */
    public function verifierChauffeurDeLaReservation(Reservation $reservation): void
    {
        $chauffeur = $reservation->getChauffeur();

        if (!$reservation->isAvecChauffeur() || null === $chauffeur) {
            return;
        }

        $this->verifierChauffeur($chauffeur, $reservation->getPeriode(), $reservation);
    }

    /**
     * Chauffeurs réellement affectables sur la période. Le back office ne
     * propose que ceux-là, plutôt que d'afficher une liste dont la moitié sera
     * refusée à l'enregistrement.
     *
     * @return list<Agent>
     */
    public function chauffeursDisponibles(Periode $periode, ?Reservation $exclue = null): array
    {
        $libres = [];

        foreach ($this->agents->findAffectables(TypeAgent::CHAUFFEUR) as $chauffeur) {
            if ($this->chauffeurEstDisponible($chauffeur, $periode, $exclue)) {
                $libres[] = $chauffeur;
            }
        }

        return $libres;
    }

    /**
     * Véhicules réellement engageables sur la période : ceux du parc qu'aucune
     * réservation ferme n'occupe. Sert à proposer une alternative quand le
     * véhicule demandé est pris.
     *
     * @return list<Vehicule>
     */
    public function vehiculesDisponibles(Periode $periode, ?Reservation $exclue = null): array
    {
        $libres = [];

        foreach ($this->vehicules->findPourAdministration() as $vehicule) {
            if ($this->estDisponible($vehicule, $periode, $exclue)) {
                $libres[] = $vehicule;
            }
        }

        return $libres;
    }

    /**
     * Indisponibilité tenant à l'état du véhicule lui-même, indépendamment
     * des réservations.
     *
     * Un véhicule en maintenance est immobilisé sans date de retour connue :
     * on ne l'engage pas. L'état « loué », en revanche, ne dit rien de
     * l'avenir — ce sont les réservations qui décrivent les périodes
     * occupées, et elles seules.
     */
    private function motifDIndisponibilite(Vehicule $vehicule): ?string
    {
        if (EtatVehicule::MAINTENANCE === $vehicule->getEtat()) {
            return sprintf(
                'Le véhicule %s est en maintenance : il ne peut pas être engagé tant qu\'il n\'est pas remis en service.',
                $vehicule->getImmatriculation(),
            );
        }

        return null;
    }

    /**
     * Indisponibilité tenant au chauffeur lui-même : mauvais métier, congé,
     * compte désactivé. La disponibilité déclarée sur la fiche agent est un
     * état général — congé, indisponibilité — que la vérification par période
     * ne remplace pas.
     */
    private function motifDIndisponibiliteChauffeur(Agent $chauffeur): ?string
    {
        if (TypeAgent::CHAUFFEUR !== $chauffeur->getType()) {
            return sprintf(
                '%s n\'est pas un chauffeur : l\'affectation est impossible.',
                $chauffeur->getNomComplet(),
            );
        }

        if (!$chauffeur->estAffectable()) {
            return sprintf(
                '%s n\'est pas affectable (%s).',
                $chauffeur->getNomComplet(),
                $chauffeur->getDisponibilite()->libelle(),
            );
        }

        return null;
    }

    /**
     * @param list<Reservation> $conflits
     */
    private function messageDeConflitChauffeur(Agent $chauffeur, array $conflits): string
    {
        $premier = $conflits[0];

        return sprintf(
            '%s conduit déjà %s (%s%s)%s.',
            $chauffeur->getNomComplet(),
            $premier->getPeriode(),
            null !== $premier->getVehicule() ? $premier->getVehicule()->getImmatriculation() : 'véhicule inconnu',
            null !== $premier->getClient() ? ' — '.$premier->getClient()->getNom() : '',
            count($conflits) > 1 ? sprintf(' et %d autre(s) course(s)', count($conflits) - 1) : '',
        );
    }

    /**
     * @param list<Reservation> $conflits
     */
    private function messageDeConflit(Vehicule $vehicule, array $conflits): string
    {
        $premier = $conflits[0];

        return sprintf(
            'Le véhicule %s est déjà réservé %s%s%s.',
            $vehicule->getImmatriculation(),
            $premier->getPeriode(),
            null !== $premier->getClient() ? ' par '.$premier->getClient()->getNom() : '',
            count($conflits) > 1 ? sprintf(' (et %d autre(s) réservation(s))', count($conflits) - 1) : '',
        );
    }
}
