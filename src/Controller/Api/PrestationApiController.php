<?php

namespace App\Controller\Api;

use App\Api\AccesApi;
use App\Api\Vue;
use App\Entity\Prestation;
use App\Enum\Pole;
use App\Enum\TypePrestation;
use App\Exception\DemandeInvalideException;
use App\Repository\DocumentCommercialRepository;
use App\Repository\FormuleRepository;
use App\Repository\PrestationRepository;
use App\Security\Permission;
use App\Service\DepotDemandes;
use Nelmio\ApiDocBundle\Attribute\Security as DocSecurity;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Demandes de prestation et suivi du devis.
 *
 * Une demande déposée par l'API naît au statut DEVIS : c'est une proposition
 * chiffrée, pas une commande. Elle n'engage l'agence qu'une fois confirmée —
 * et la confirmation reste un geste du back office, jamais du demandeur.
 */
#[Route('/api/prestations')]
#[OA\Tag(name: 'Pôle Prestations')]
#[DocSecurity(name: 'Bearer')]
class PrestationApiController extends ApiController
{
    public function __construct(
        private readonly AccesApi $acces,
        private readonly PrestationRepository $prestations,
        private readonly WorkflowInterface $prestationStateMachine,
    ) {
    }

    #[Route('', name: 'api_prestation_liste', methods: ['GET'])]
    #[OA\Get(summary: 'Prestations du compte connecté')]
    #[OA\Response(response: 200, description: 'Prestations')]
    public function liste(): JsonResponse
    {
        if ($this->acces->estPersonnel()) {
            $this->denyAccessUnlessGranted(Permission::PRESTATION_VIEW);
            $prestations = $this->prestations->findPourSuivi();
        } else {
            $prestations = $this->prestations->findPourClient($this->acces->client());
        }

        return $this->json([
            'prestations' => Vue::liste(
                $prestations,
                static fn (Prestation $p): array => Vue::prestation($p),
            ),
        ]);
    }

    #[Route('/{id}', name: 'api_prestation_detail', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[OA\Get(summary: 'Détail d\'une prestation, livrables compris')]
    #[OA\Response(response: 200, description: 'Prestation')]
    #[OA\Response(response: 403, description: 'Dossier introuvable ou hors périmètre')]
    public function detail(Prestation $prestation, DocumentCommercialRepository $documents): JsonResponse
    {
        $this->acces->exigerLAccesAu($prestation);

        return $this->json([
            'prestation' => Vue::prestation($prestation, detaille: true),
            'documents' => Vue::liste($documents->findPourReglable($prestation), Vue::document(...)),
            'transitions' => array_map(
                static fn ($t): string => $t->getName(),
                $this->prestationStateMachine->getEnabledTransitions($prestation),
            ),
        ]);
    }

    /**
     * Demande de prestation, chiffrée immédiatement.
     *
     * L'enregistrement passe par App\Service\DepotDemandes, le même service
     * que le formulaire de devis du site public. Le tarif y est figé à partir
     * de la formule du catalogue — la durée retenue déterminant le palier : le
     * demandeur voit tout de suite ce que coûterait la prestation, et ce
     * montant ne bougera plus même si la grille évolue.
     */
    #[Route('', name: 'api_prestation_demander', methods: ['POST'])]
    #[OA\Post(summary: 'Demander une prestation (devis)')]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['type', 'formuleId'],
            properties: [
                new OA\Property(property: 'type', type: 'string', example: 'audiovisuel', description: 'Code du type de prestation'),
                new OA\Property(property: 'formuleId', type: 'integer'),
                new OA\Property(property: 'dureeSecondes', type: 'integer', nullable: true, description: 'Pour les prestations facturées à la durée'),
                new OA\Property(property: 'lieu', type: 'string', nullable: true),
                new OA\Property(property: 'datePrevue', type: 'string', format: 'date-time', nullable: true),
            ],
        ),
    )]
    #[OA\Response(response: 201, description: 'Devis établi')]
    #[OA\Response(response: 400, description: 'Type ou formule inconnus')]
    #[OA\Response(response: 422, description: 'Données refusées par les règles métier')]
    public function demander(Request $requete, FormuleRepository $formules, DepotDemandes $depot): JsonResponse
    {
        $donnees = $this->charge($requete);

        if ($this->acces->estPersonnel()) {
            $this->denyAccessUnlessGranted(Permission::PRESTATION_CREATE);
        }

        $type = TypePrestation::tryFrom((string) ($donnees['type'] ?? ''));

        if (null === $type) {
            return $this->erreur('Type de prestation inconnu.', JsonResponse::HTTP_BAD_REQUEST);
        }

        $formule = $formules->find((int) ($donnees['formuleId'] ?? 0));

        if (null === $formule || !$formule->isActif() || Pole::PRESTATION !== $formule->getPole()) {
            return $this->erreur(
                'Formule inconnue, désactivée, ou étrangère au pôle Prestations.',
                JsonResponse::HTTP_BAD_REQUEST,
            );
        }

        try {
            $prestation = $depot->deposerUneDemandeDePrestation(
                $this->acces->client(),
                $type,
                $formule,
                isset($donnees['dureeSecondes']) ? (int) $donnees['dureeSecondes'] : null,
                isset($donnees['lieu']) ? (string) $donnees['lieu'] : null,
                $this->instant($donnees['datePrevue'] ?? null),
            );
        } catch (DemandeInvalideException $refusee) {
            return $this->refuserLaDemande($refusee);
        }

        return $this->json(
            ['prestation' => Vue::prestation($prestation, detaille: true)],
            JsonResponse::HTTP_CREATED,
        );
    }

    #[Route('/{id}/statut', name: 'api_prestation_statut', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[OA\Get(summary: 'Statut et actions ouvertes')]
    #[OA\Response(response: 200, description: 'Statut')]
    public function statut(Prestation $prestation): JsonResponse
    {
        $this->acces->exigerLAccesAu($prestation);

        return $this->json([
            'id' => $prestation->getId(),
            'statut' => $prestation->getStatut()->value,
            'statutLibelle' => $prestation->getStatut()->libelle(),
            'estFinal' => $prestation->getStatut()->estFinal(),
            'transitions' => array_map(
                static fn ($t): string => $t->getName(),
                $this->prestationStateMachine->getEnabledTransitions($prestation),
            ),
        ]);
    }

    #[Route(
        '/{id}/transitions/{transition}',
        name: 'api_prestation_transition',
        requirements: ['id' => '\d+', 'transition' => '[a-z_]+'],
        methods: ['POST'],
    )]
    #[OA\Post(summary: 'Faire avancer une prestation')]
    #[OA\Response(response: 200, description: 'Transition appliquée')]
    #[OA\Response(response: 409, description: 'Transition impossible ou refusée')]
    public function transition(Prestation $prestation, string $transition): JsonResponse
    {
        $this->denyAccessUnlessGranted(Permission::PRESTATION_VIEW);

        if (!$this->prestationStateMachine->can($prestation, $transition)) {
            $motif = sprintf('Opération impossible depuis le statut « %s ».', $prestation->getStatut()->libelle());

            foreach ($this->prestationStateMachine->buildTransitionBlockerList($prestation, $transition) as $blocage) {
                $motif = $blocage->getMessage();

                break;
            }

            return $this->erreur($motif, JsonResponse::HTTP_CONFLICT);
        }

        $this->prestationStateMachine->apply($prestation, $transition);
        $this->prestations->save($prestation);

        return $this->json(['prestation' => Vue::prestation($prestation, detaille: true)]);
    }
}
