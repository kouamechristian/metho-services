<?php

namespace App\Controller\Api;

use App\Api\AccesApi;
use App\Attribute\ExigeScope;
use App\Api\Vue;
use App\Entity\CommandeMarche;
use App\Entity\DepenseMarche;
use App\Entity\Prestation;
use App\Entity\Reservation;
use App\Repository\CommandeMarcheRepository;
use App\Repository\DepenseMarcheRepository;
use App\Repository\PrestationRepository;
use App\Repository\ReservationRepository;
use App\Security\Permission;
use App\Service\StockageJustificatifs;
use App\Security\ScopeApi;
use Nelmio\ApiDocBundle\Attribute\Security as DocSecurity;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Espace agent : missions affectées, saisie de terrain et avancement.
 *
 * C'est l'API de l'application mobile des collecteurs et des chauffeurs.
 * Chaque endpoint est borné à **ses propres missions** : la fiche agent est
 * résolue depuis le jeton, et l'affectation revérifiée sur chaque dossier.
 * Un agent ne peut donc ni consulter ni faire avancer la course d'un collègue,
 * même en devinant un identifiant.
 *
 * Les transitions passent par les machines à états, dont les guards appliquent
 * déjà cette règle côté back office : l'API ne fait que la répéter au plus tôt,
 * pour rendre une erreur claire plutôt qu'un refus obscur.
 */
#[Route('/api/agent')]
#[OA\Tag(name: 'Espace agent')]
#[DocSecurity(name: 'Bearer')]
#[ExigeScope(ScopeApi::AGENT)]
class AgentApiController extends ApiController
{
    public function __construct(
        private readonly AccesApi $acces,
        private readonly WorkflowInterface $commandeMarcheStateMachine,
        private readonly WorkflowInterface $reservationStateMachine,
    ) {
    }

    /**
     * Missions du jour et à venir, tous pôles confondus.
     *
     * Un collecteur y trouve ses commandes, un chauffeur ses courses, un agent
     * de prestation ses interventions. La réponse est la même pour tous : ce
     * qui varie, c'est ce qu'elle contient.
     */
    #[Route('/missions', name: 'api_agent_missions', methods: ['GET'])]
    #[OA\Get(summary: 'Missions affectées au compte connecté')]
    #[OA\Response(response: 200, description: 'Missions')]
    #[OA\Response(response: 403, description: 'Compte sans fiche agent')]
    public function missions(
        CommandeMarcheRepository $commandes,
        PrestationRepository $prestations,
        ReservationRepository $reservations,
    ): JsonResponse {
        $agent = $this->acces->agent();

        return $this->json([
            'agent' => Vue::agent($agent),
            'commandes' => Vue::liste(
                $commandes->findEnCoursPourAgent($agent),
                static fn (CommandeMarche $c): array => Vue::commandeMarche($c),
            ),
            'prestations' => Vue::liste(
                $prestations->findEnCoursPourAgent($agent),
                static fn (Prestation $p): array => Vue::prestation($p),
            ),
            'courses' => Vue::liste(
                $reservations->findEnCoursPourChauffeur($agent),
                static fn (Reservation $r): array => Vue::reservation($r),
            ),
        ]);
    }

    /**
     * Détail d'une commande affectée, dépenses comprises.
     */
    #[Route('/commandes/{id}', name: 'api_agent_commande', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[OA\Get(summary: 'Détail d\'une commande affectée')]
    #[OA\Response(response: 200, description: 'Commande')]
    #[OA\Response(response: 403, description: 'Mission non affectée')]
    public function commande(CommandeMarche $commande, \App\Service\MarcheFinanceService $finance): JsonResponse
    {
        $this->acces->exigerLAffectation($commande->getAgentCollecteur());

        return $this->json([
            'commande' => Vue::commandeMarche($commande, $finance->bilan($commande)),
            'transitions' => array_map(
                static fn ($t): string => $t->getName(),
                $this->commandeMarcheStateMachine->getEnabledTransitions($commande),
            ),
        ]);
    }

    /**
     * Saisie d'une dépense sur le terrain.
     *
     * Le justificatif n'est pas exigé ici : le collecteur note ses achats au
     * fil de la course et photographie les reçus quand il peut. Le contrôle du
     * dossier complet intervient au retour, dans le back office.
     */
    #[Route('/commandes/{id}/depenses', name: 'api_agent_depense', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[OA\Post(summary: 'Saisir une dépense')]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['libelle', 'montant'],
            properties: [
                new OA\Property(property: 'libelle', type: 'string', example: 'Riz 25 kg'),
                new OA\Property(property: 'montant', type: 'integer', description: 'En FCFA'),
            ],
        ),
    )]
    #[OA\Response(response: 201, description: 'Dépense enregistrée')]
    #[OA\Response(response: 403, description: 'Mission non affectée')]
    #[OA\Response(response: 422, description: 'Données refusées')]
    public function saisirDepense(
        Request $requete,
        CommandeMarche $commande,
        DepenseMarcheRepository $depenses,
        ValidatorInterface $validateur,
        \App\Service\MarcheFinanceService $finance,
    ): JsonResponse {
        $this->acces->exigerLAffectation($commande->getAgentCollecteur());
        $this->denyAccessUnlessGranted(Permission::MARCHE_COMMANDE_EXECUTER, $commande);

        $donnees = $this->charge($requete);

        $depense = (new DepenseMarche())
            ->setLibelle((string) ($donnees['libelle'] ?? ''))
            ->setMontant((int) ($donnees['montant'] ?? 0))
        ;

        if (null !== $reponse = $this->refuserSiInvalide($depense, $validateur)) {
            return $reponse;
        }

        $commande->addDepense($depense);
        $depenses->save($depense);

        return $this->json(
            [
                'depense' => [
                    'id' => $depense->getId(),
                    'libelle' => $depense->getLibelle(),
                    'montant' => $depense->getMontant(),
                    'justificatif' => false,
                ],
                'finances' => Vue::commandeMarche($commande, $finance->bilan($commande))['finances'],
            ],
            JsonResponse::HTTP_CREATED,
        );
    }

    /**
     * Dépôt de la photo du reçu.
     *
     * Le fichier passe par StockageJustificatifs : nom aléatoire, extension
     * déduite du type **détecté**, écriture hors de public/. Une image envoyée
     * depuis un téléphone ne traverse donc pas plus de confiance qu'une autre.
     */
    #[Route(
        '/depenses/{id}/justificatif',
        name: 'api_agent_justificatif',
        requirements: ['id' => '\d+'],
        methods: ['POST'],
    )]
    #[OA\Post(summary: 'Téléverser le justificatif d\'une dépense')]
    #[OA\RequestBody(
        required: true,
        content: new OA\MediaType(
            mediaType: 'multipart/form-data',
            schema: new OA\Schema(
                required: ['fichier'],
                properties: [
                    new OA\Property(property: 'fichier', type: 'string', format: 'binary', description: 'JPEG, PNG ou WebP, 8 Mo maximum'),
                ],
            ),
        ),
    )]
    #[OA\Response(response: 200, description: 'Justificatif enregistré')]
    #[OA\Response(response: 403, description: 'Mission non affectée')]
    #[OA\Response(response: 422, description: 'Fichier absent, trop lourd ou d\'un format refusé')]
    public function televerserJustificatif(
        Request $requete,
        \App\Entity\DepenseMarche $depense,
        DepenseMarcheRepository $depenses,
        StockageJustificatifs $stockage,
        ValidatorInterface $validateur,
    ): JsonResponse {
        $commande = $depense->getCommande();
        $this->acces->exigerLAffectation($commande?->getAgentCollecteur());

        $fichier = $requete->files->get('fichier');

        if (!$fichier instanceof UploadedFile) {
            return $this->erreur('Aucun fichier reçu sous la clé « fichier ».', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Les mêmes contraintes que le formulaire du back office : format,
        // taille, et type réellement détecté.
        $violations = $validateur->validate($fichier, [StockageJustificatifs::contrainte()]);

        if (count($violations) > 0) {
            return $this->json(
                [
                    'erreur' => 'Le fichier a été refusé.',
                    'details' => array_map(
                        static fn ($v): array => ['champ' => 'fichier', 'message' => $v->getMessage()],
                        iterator_to_array($violations),
                    ),
                ],
                JsonResponse::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $ancien = $depense->getJustificatif();

        try {
            $depense->setJustificatif($stockage->enregistrer($fichier));
        } catch (FileException $refus) {
            return $this->erreur($refus->getMessage(), JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $depenses->save($depense);

        // Après l'enregistrement seulement : si l'écriture avait échoué, la
        // dépense aurait conservé son justificatif d'origine.
        $stockage->supprimer($ancien);

        return $this->json([
            'depense' => [
                'id' => $depense->getId(),
                'libelle' => $depense->getLibelle(),
                'montant' => $depense->getMontant(),
                'justificatif' => true,
            ],
        ]);
    }

    /**
     * Avancement d'une commande depuis le terrain : départ en course, achats
     * terminés, départ en livraison, livraison.
     */
    #[Route(
        '/commandes/{id}/transitions/{transition}',
        name: 'api_agent_commande_transition',
        requirements: ['id' => '\d+', 'transition' => '[a-z_]+'],
        methods: ['POST'],
    )]
    #[OA\Post(summary: 'Faire avancer une commande affectée')]
    #[OA\Response(response: 200, description: 'Transition appliquée')]
    #[OA\Response(response: 403, description: 'Mission non affectée')]
    #[OA\Response(response: 409, description: 'Transition impossible ou refusée')]
    public function avancerCommande(
        CommandeMarche $commande,
        string $transition,
        CommandeMarcheRepository $commandes,
        \App\Service\MarcheFinanceService $finance,
    ): JsonResponse {
        $this->acces->exigerLAffectation($commande->getAgentCollecteur());

        if (!$this->commandeMarcheStateMachine->can($commande, $transition)) {
            return $this->erreur(
                $this->motif($this->commandeMarcheStateMachine, $commande, $transition, $commande->getStatut()->libelle()),
                JsonResponse::HTTP_CONFLICT,
            );
        }

        $this->commandeMarcheStateMachine->apply($commande, $transition);
        $commandes->save($commande);

        return $this->json([
            'commande' => Vue::commandeMarche($commande, $finance->bilan($commande)),
        ]);
    }

    /**
     * Avancement d'une course : départ et retour du véhicule.
     */
    #[Route(
        '/courses/{id}/transitions/{transition}',
        name: 'api_agent_course_transition',
        requirements: ['id' => '\d+', 'transition' => '[a-z_]+'],
        methods: ['POST'],
    )]
    #[OA\Post(summary: 'Faire avancer une course affectée')]
    #[OA\Response(response: 200, description: 'Transition appliquée')]
    #[OA\Response(response: 403, description: 'Course non affectée')]
    #[OA\Response(response: 409, description: 'Transition impossible ou refusée')]
    public function avancerCourse(
        Reservation $reservation,
        string $transition,
        ReservationRepository $reservations,
    ): JsonResponse {
        $this->acces->exigerLAffectation($reservation->getChauffeur());

        if (!$this->reservationStateMachine->can($reservation, $transition)) {
            return $this->erreur(
                $this->motif($this->reservationStateMachine, $reservation, $transition, $reservation->getStatut()->libelle()),
                JsonResponse::HTTP_CONFLICT,
            );
        }

        $this->reservationStateMachine->apply($reservation, $transition);
        $reservations->save($reservation);

        return $this->json(['reservation' => Vue::reservation($reservation)]);
    }

    private function motif(WorkflowInterface $machine, object $sujet, string $transition, string $statut): string
    {
        foreach ($machine->buildTransitionBlockerList($sujet, $transition) as $blocage) {
            return $blocage->getMessage();
        }

        return sprintf('Opération impossible depuis le statut « %s ».', $statut);
    }
}
