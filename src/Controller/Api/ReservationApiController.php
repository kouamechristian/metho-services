<?php

namespace App\Controller\Api;

use App\Api\AccesApi;
use App\Api\Vue;
use App\Entity\Periode;
use App\Entity\Reservation;
use App\Enum\Pole;
use App\Exception\ChauffeurIndisponibleException;
use App\Exception\DemandeInvalideException;
use App\Exception\VehiculeIndisponibleException;
use App\Repository\FormuleRepository;
use App\Repository\ReservationRepository;
use App\Repository\VehiculeRepository;
use App\Security\Permission;
use App\Service\DepotDemandes;
use App\Service\VerificateurDisponibilite;
use Nelmio\ApiDocBundle\Attribute\Security as DocSecurity;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Réservations de véhicules : recherche de disponibilité, demande et suivi.
 *
 * La disponibilité est vérifiée **avant toute écriture**, par le même service
 * que le back office : une demande vouée à l'échec est refusée tout de suite,
 * avec le motif exact. Confirmer reste un geste de l'agence — une demande
 * déposée par l'API n'immobilise aucun véhicule tant qu'elle n'est pas
 * validée (voir docs/reservation-vehicule.md).
 */
#[Route('/api/location')]
#[OA\Tag(name: 'Pôle Location')]
#[DocSecurity(name: 'Bearer')]
class ReservationApiController extends ApiController
{
    public function __construct(
        private readonly AccesApi $acces,
        private readonly ReservationRepository $reservations,
        private readonly VerificateurDisponibilite $disponibilite,
        private readonly WorkflowInterface $reservationStateMachine,
    ) {
    }

    /**
     * Recherche de disponibilité sur un créneau.
     *
     * Ouvert aux comptes authentifiés ; la version anonyme du même service
     * vit dans le catalogue public (`/api/catalogue/vehicules`).
     */
    #[Route('/disponibilites', name: 'api_location_disponibilites', methods: ['GET'])]
    #[OA\Get(
        summary: 'Véhicules libres sur une période',
        description: 'Ne rend que les véhicules qu\'aucune réservation ferme n\'occupe sur toute la période.',
    )]
    #[OA\Parameter(name: 'du', in: 'query', required: true, schema: new OA\Schema(type: 'string', format: 'date-time'))]
    #[OA\Parameter(name: 'au', in: 'query', required: true, schema: new OA\Schema(type: 'string', format: 'date-time'))]
    #[OA\Response(response: 200, description: 'Véhicules disponibles')]
    #[OA\Response(response: 400, description: 'Période absente ou mal formée')]
    public function disponibilites(Request $requete): JsonResponse
    {
        $periode = new Periode(
            $this->instant($requete->query->get('du')),
            $this->instant($requete->query->get('au')),
        );

        if (!$periode->estComplete()) {
            return $this->erreur(
                'Les bornes « du » et « au » sont attendues au format ISO 8601, la fin après le début.',
                JsonResponse::HTTP_BAD_REQUEST,
            );
        }

        return $this->json([
            'periode' => [
                'du' => $periode->getDebut()?->format(\DateTimeInterface::ATOM),
                'au' => $periode->getFin()?->format(\DateTimeInterface::ATOM),
                'nombreDeJours' => $periode->nombreDeJours(),
            ],
            'vehicules' => Vue::liste(
                $this->disponibilite->vehiculesDisponibles($periode),
                static fn ($v): array => Vue::vehicule($v),
            ),
        ]);
    }

    #[Route('/reservations', name: 'api_location_liste', methods: ['GET'])]
    #[OA\Get(summary: 'Réservations du compte connecté')]
    #[OA\Response(response: 200, description: 'Réservations')]
    public function liste(): JsonResponse
    {
        if ($this->acces->estPersonnel()) {
            $this->denyAccessUnlessGranted(Permission::RESERVATION_VIEW);
            $reservations = $this->reservations->findPourSuivi();
        } else {
            $reservations = $this->reservations->findPourClient($this->acces->client());
        }

        return $this->json([
            'reservations' => Vue::liste($reservations, static fn (Reservation $r): array => Vue::reservation($r)),
        ]);
    }

    #[Route('/reservations/{id}', name: 'api_location_detail', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[OA\Get(summary: 'Détail d\'une réservation')]
    #[OA\Response(response: 200, description: 'Réservation')]
    #[OA\Response(response: 403, description: 'Dossier introuvable ou hors périmètre')]
    public function detail(Reservation $reservation): JsonResponse
    {
        $this->acces->exigerLAccesAu($reservation);

        return $this->json([
            'reservation' => Vue::reservation($reservation),
            'transitions' => array_map(
                static fn ($t): string => $t->getName(),
                $this->reservationStateMachine->getEnabledTransitions($reservation),
            ),
        ]);
    }

    /**
     * Demande de réservation.
     *
     * Deux refus possibles avant écriture, et ils sont distincts : le véhicule
     * est déjà pris sur la période (409), ou les données sont invalides (422).
     * L'application mobile doit pouvoir les traiter différemment — le premier
     * appelle à proposer un autre créneau, le second à corriger un champ.
     */
    #[Route('/reservations', name: 'api_location_demander', methods: ['POST'])]
    #[OA\Post(summary: 'Demander une réservation')]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['vehiculeId', 'du', 'au', 'formuleId'],
            properties: [
                new OA\Property(property: 'vehiculeId', type: 'integer'),
                new OA\Property(property: 'du', type: 'string', format: 'date-time'),
                new OA\Property(property: 'au', type: 'string', format: 'date-time'),
                new OA\Property(property: 'formuleId', type: 'integer'),
                new OA\Property(property: 'avecChauffeur', type: 'boolean', default: false),
                new OA\Property(property: 'caution', type: 'integer', nullable: true),
            ],
        ),
    )]
    #[OA\Response(response: 201, description: 'Demande enregistrée')]
    #[OA\Response(response: 400, description: 'Véhicule, formule ou période invalides')]
    #[OA\Response(response: 409, description: 'Véhicule indisponible sur la période')]
    #[OA\Response(response: 422, description: 'Données refusées par les règles métier')]
    public function demander(
        Request $requete,
        VehiculeRepository $vehicules,
        FormuleRepository $formules,
        DepotDemandes $depot,
    ): JsonResponse {
        $donnees = $this->charge($requete);

        if ($this->acces->estPersonnel()) {
            $this->denyAccessUnlessGranted(Permission::RESERVATION_CREATE);
        }

        $vehicule = $vehicules->find((int) ($donnees['vehiculeId'] ?? 0));

        if (null === $vehicule) {
            return $this->erreur('Véhicule inconnu.', JsonResponse::HTTP_BAD_REQUEST);
        }

        $formule = $formules->find((int) ($donnees['formuleId'] ?? 0));

        if (null === $formule || !$formule->isActif() || Pole::LOCATION !== $formule->getPole()) {
            return $this->erreur(
                'Formule inconnue, désactivée, ou étrangère au pôle Location.',
                JsonResponse::HTTP_BAD_REQUEST,
            );
        }

        $periode = new Periode(
            $this->instant($donnees['du'] ?? null),
            $this->instant($donnees['au'] ?? null),
        );

        if (!$periode->estComplete()) {
            return $this->erreur(
                'Période invalide : la fin doit suivre le début, au format ISO 8601.',
                JsonResponse::HTTP_BAD_REQUEST,
            );
        }

        // La disponibilité fait autorité, et DepotDemandes la vérifie avant
        // toute écriture : inutile d'enregistrer une demande que le créneau
        // condamne.
        try {
            $reservation = $depot->deposerUneReservation(
                $this->acces->client(),
                $vehicule,
                $periode,
                $formule,
                (bool) ($donnees['avecChauffeur'] ?? false),
                isset($donnees['caution']) ? (int) $donnees['caution'] : null,
            );
        } catch (VehiculeIndisponibleException|ChauffeurIndisponibleException $indisponible) {
            return $this->erreur($indisponible->getMessage(), JsonResponse::HTTP_CONFLICT);
        } catch (DemandeInvalideException $refusee) {
            return $this->refuserLaDemande($refusee);
        }

        return $this->json(['reservation' => Vue::reservation($reservation)], JsonResponse::HTTP_CREATED);
    }

    #[Route(
        '/reservations/{id}/transitions/{transition}',
        name: 'api_location_transition',
        requirements: ['id' => '\d+', 'transition' => '[a-z_]+'],
        methods: ['POST'],
    )]
    #[OA\Post(summary: 'Faire avancer une réservation')]
    #[OA\Response(response: 200, description: 'Transition appliquée')]
    #[OA\Response(response: 409, description: 'Transition impossible, ou véhicule devenu indisponible')]
    public function transition(Reservation $reservation, string $transition): JsonResponse
    {
        $this->denyAccessUnlessGranted(Permission::RESERVATION_VIEW);

        if (!$this->reservationStateMachine->can($reservation, $transition)) {
            $motif = sprintf('Opération impossible depuis le statut « %s ».', $reservation->getStatut()->libelle());

            foreach ($this->reservationStateMachine->buildTransitionBlockerList($reservation, $transition) as $blocage) {
                $motif = $blocage->getMessage();

                break;
            }

            return $this->erreur($motif, JsonResponse::HTTP_CONFLICT);
        }

        $this->reservationStateMachine->apply($reservation, $transition);
        $this->reservations->save($reservation);

        return $this->json(['reservation' => Vue::reservation($reservation)]);
    }
}
