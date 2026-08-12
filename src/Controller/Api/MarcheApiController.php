<?php

namespace App\Controller\Api;

use App\Api\AccesApi;
use App\Api\Vue;
use App\Entity\CommandeMarche;
use App\Repository\CommandeMarcheRepository;
use App\Exception\DemandeInvalideException;
use App\Repository\FormuleRepository;
use App\Security\Permission;
use App\Service\DepotDemandes;
use App\Service\MarcheFinanceService;
use Nelmio\ApiDocBundle\Attribute\Security as DocSecurity;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Commandes du pôle Marché : dépôt, suivi et pilotage.
 *
 * Un client dépose sa commande et la suit ; le personnel la pilote. Les deux
 * passent par les mêmes endpoints, mais ne voient pas la même chose : le
 * périmètre est borné par AccesApi, qui refuse à un client tout dossier qui
 * n'est pas le sien.
 *
 * Aucun statut n'est écrit directement : les transitions passent par la
 * machine à états, exactement comme dans le back office. Une API qui
 * court-circuiterait le workflow ouvrirait une seconde porte sur les mêmes
 * règles, avec la certitude qu'elles divergeraient.
 */
#[Route('/api/marche')]
#[OA\Tag(name: 'Pôle Marché')]
#[DocSecurity(name: 'Bearer')]
class MarcheApiController extends ApiController
{
    public function __construct(
        private readonly AccesApi $acces,
        private readonly CommandeMarcheRepository $commandes,
        private readonly MarcheFinanceService $finance,
        private readonly WorkflowInterface $commandeMarcheStateMachine,
    ) {
    }

    #[Route('/commandes', name: 'api_marche_liste', methods: ['GET'])]
    #[OA\Get(
        summary: 'Commandes du compte connecté',
        description: "Un client voit ses commandes. Un collaborateur habilité voit celles qu'il suit.",
    )]
    #[OA\Response(response: 200, description: 'Commandes')]
    #[OA\Response(response: 403, description: 'Compte sans espace client ni habilitation')]
    public function liste(): JsonResponse
    {
        if ($this->acces->estPersonnel()) {
            $this->denyAccessUnlessGranted(Permission::MARCHE_VIEW);
            $commandes = $this->commandes->findPourSuivi();
        } else {
            $commandes = $this->commandes->findPourClient($this->acces->client());
        }

        return $this->json([
            'commandes' => Vue::liste($commandes, static fn (CommandeMarche $c): array => Vue::commandeMarche($c)),
        ]);
    }

    #[Route('/commandes/{id}', name: 'api_marche_detail', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[OA\Get(
        summary: 'Détail d\'une commande',
        description: 'Comprend le bilan financier : budget confié, dépenses, monnaie à rendre et frais de service, jamais additionnés.',
    )]
    #[OA\Response(response: 200, description: 'Commande')]
    #[OA\Response(response: 403, description: 'Dossier introuvable ou hors périmètre')]
    public function detail(CommandeMarche $commande): JsonResponse
    {
        $this->acces->exigerLAccesAu($commande);

        return $this->json([
            'commande' => Vue::commandeMarche($commande, $this->finance->bilan($commande)),
            'transitions' => $this->transitions($commande),
        ]);
    }

    /**
     * Dépôt d'une commande.
     *
     * L'enregistrement passe par App\Service\DepotDemandes, le même service
     * que les formulaires du site public : le tarif y est figé à partir de la
     * formule choisie, et un montant transmis dans la requête serait ignoré —
     * il n'est même pas lu. Le client ne décide pas de ce qu'il paie.
     */
    #[Route('/commandes', name: 'api_marche_creer', methods: ['POST'])]
    #[OA\Post(summary: 'Déposer une commande')]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['listeCourses', 'budgetConfie', 'lieuLivraison', 'telephone', 'formuleId'],
            properties: [
                new OA\Property(property: 'listeCourses', type: 'string', example: 'Riz 25 kg, huile 5 L'),
                new OA\Property(property: 'budgetConfie', type: 'integer', example: 25000),
                new OA\Property(property: 'lieuLivraison', type: 'string', example: 'Cocody Angré'),
                new OA\Property(property: 'telephone', type: 'string', example: '+225 07 00 00 00 00'),
                new OA\Property(property: 'formuleId', type: 'integer', description: 'Formule du catalogue, pôle Marché'),
            ],
        ),
    )]
    #[OA\Response(response: 201, description: 'Commande enregistrée')]
    #[OA\Response(response: 400, description: 'Requête incomplète ou invalide')]
    #[OA\Response(response: 422, description: 'Données refusées par les règles métier')]
    public function creer(Request $requete, FormuleRepository $formules, DepotDemandes $depot): JsonResponse
    {
        $donnees = $this->charge($requete);

        if ($this->acces->estPersonnel()) {
            $this->denyAccessUnlessGranted(Permission::MARCHE_CREATE);
        }

        $formule = $formules->find((int) ($donnees['formuleId'] ?? 0));

        if (null === $formule || !$formule->isActif()) {
            return $this->erreur('Formule inconnue ou désactivée.', JsonResponse::HTTP_BAD_REQUEST);
        }

        try {
            $commande = $depot->deposerUneCommande(
                $this->acces->client(),
                (string) ($donnees['listeCourses'] ?? ''),
                (int) ($donnees['budgetConfie'] ?? 0),
                (string) ($donnees['lieuLivraison'] ?? ''),
                (string) ($donnees['telephone'] ?? ''),
                $formule,
            );
        } catch (DemandeInvalideException $refusee) {
            return $this->refuserLaDemande($refusee);
        }

        return $this->json(
            ['commande' => Vue::commandeMarche($commande, $this->finance->bilan($commande))],
            JsonResponse::HTTP_CREATED,
        );
    }

    /**
     * Avancement du dossier : les transitions ouvertes, et l'historique de
     * statut tel qu'il se lit aujourd'hui.
     */
    #[Route('/commandes/{id}/statut', name: 'api_marche_statut', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[OA\Get(summary: 'Statut et actions ouvertes')]
    #[OA\Response(response: 200, description: 'Statut')]
    public function statut(CommandeMarche $commande): JsonResponse
    {
        $this->acces->exigerLAccesAu($commande);

        return $this->json([
            'id' => $commande->getId(),
            'statut' => $commande->getStatut()->value,
            'statutLibelle' => $commande->getStatut()->libelle(),
            'estFinal' => $commande->getStatut()->estFinal(),
            'transitions' => $this->transitions($commande),
        ]);
    }

    /**
     * Applique une transition. Réservé au personnel : c'est l'agence qui
     * pilote une commande, un client ne fait pas avancer son propre dossier.
     */
    #[Route(
        '/commandes/{id}/transitions/{transition}',
        name: 'api_marche_transition',
        requirements: ['id' => '\d+', 'transition' => '[a-z_]+'],
        methods: ['POST'],
    )]
    #[OA\Post(summary: 'Faire avancer une commande')]
    #[OA\Response(response: 200, description: 'Transition appliquée')]
    #[OA\Response(response: 409, description: 'Transition impossible depuis ce statut, ou refusée par une règle métier')]
    public function transition(CommandeMarche $commande, string $transition): JsonResponse
    {
        $this->denyAccessUnlessGranted(Permission::MARCHE_VIEW);

        if (!$this->commandeMarcheStateMachine->can($commande, $transition)) {
            return $this->erreur(
                $this->motifDeBlocage($commande, $transition),
                JsonResponse::HTTP_CONFLICT,
            );
        }

        $this->commandeMarcheStateMachine->apply($commande, $transition);
        $this->commandes->save($commande);

        return $this->json([
            'commande' => Vue::commandeMarche($commande, $this->finance->bilan($commande)),
            'transitions' => $this->transitions($commande),
        ]);
    }

    /**
     * @return list<string>
     */
    private function transitions(CommandeMarche $commande): array
    {
        return array_map(
            static fn ($transition): string => $transition->getName(),
            $this->commandeMarcheStateMachine->getEnabledTransitions($commande),
        );
    }

    private function motifDeBlocage(CommandeMarche $commande, string $transition): string
    {
        foreach ($this->commandeMarcheStateMachine->buildTransitionBlockerList($commande, $transition) as $blocage) {
            return $blocage->getMessage();
        }

        return sprintf('Opération impossible depuis le statut « %s ».', $commande->getStatut()->libelle());
    }

}
