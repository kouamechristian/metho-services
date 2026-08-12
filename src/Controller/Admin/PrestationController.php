<?php

namespace App\Controller\Admin;

use App\Entity\Formule;
use App\Entity\Prestation;
use App\Enum\StatutPrestation;
use App\Enum\TypePrestation;
use App\Form\FichierLivrableType;
use App\Form\LivrableType;
use App\Form\PlanificationPrestationType;
use App\Form\PrestationType;
use App\Repository\DocumentCommercialRepository;
use App\Repository\PrestationRepository;
use App\Security\Permission;
use App\Service\Tarificateur;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Workflow\TransitionBlocker;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Traitement des prestations : devis, planification, réalisation, facturation.
 *
 * Aucun changement de statut n'est écrit directement : tout passe par la
 * machine à états `prestation`, qui refuse les enchaînements interdits et
 * applique les habilitations via TransitionPrestationGuard.
 *
 * La journalisation n'est pas appelée ici : AuditSubscriber intercepte les
 * écritures Doctrine, si bien qu'aucune action ne peut lui échapper.
 */
#[Route('/admin/prestations')]
#[IsGranted(Permission::PRESTATION_VIEW)]
class PrestationController extends AbstractController
{
    public function __construct(
        private readonly WorkflowInterface $prestationStateMachine,
        private readonly Tarificateur $tarificateur,
        private readonly DocumentCommercialRepository $documents,
    ) {
    }

    #[Route('', name: 'app_admin_prestation_index', methods: ['GET'])]
    public function index(Request $request, PrestationRepository $repository): Response
    {
        $statut = StatutPrestation::tryFrom((string) $request->query->get('statut', ''));
        $type = TypePrestation::tryFrom((string) $request->query->get('type', ''));

        return $this->render('admin/prestation/index.html.twig', [
            'prestations' => $repository->findPourSuivi($statut, $type),
            'statuts' => StatutPrestation::cases(),
            'types' => TypePrestation::cases(),
            'statutFiltre' => $statut,
            'typeFiltre' => $type,
            'repartition' => $repository->compterParStatut(),
        ]);
    }

    /**
     * Établissement du devis à partir du catalogue de formules.
     */
    #[Route('/nouvelle', name: 'app_admin_prestation_new', methods: ['GET', 'POST'])]
    #[IsGranted(Permission::PRESTATION_CREATE)]
    public function new(Request $request, PrestationRepository $repository): Response
    {
        $prestation = new Prestation();
        $form = $this->createForm(PrestationType::class, $prestation);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->appliquerTarif($prestation, $form->get('formule')->getData());
            $repository->save($prestation);

            $this->addFlash('success', sprintf(
                'Devis n°%d établi : %s FCFA.',
                $prestation->getId(),
                number_format($prestation->getMontant(), 0, ',', ' '),
            ));

            return $this->redirectToRoute('app_admin_prestation_show', ['id' => $prestation->getId()]);
        }

        return $this->render('admin/prestation/form.html.twig', [
            'form' => $form,
            'prestation' => $prestation,
            'titre' => 'Nouveau devis',
        ]);
    }

    /**
     * Vue de suivi : devis, planning, avancement et livrables.
     */
    #[Route('/{id}', name: 'app_admin_prestation_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(Prestation $prestation): Response
    {
        return $this->render('admin/prestation/show.html.twig', [
            'prestation' => $prestation,
            'transitions' => $this->prestationStateMachine->getEnabledTransitions($prestation),
            'formPlanification' => $this->createForm(PlanificationPrestationType::class, $prestation, [
                'action' => $this->generateUrl('app_admin_prestation_planifier', ['id' => $prestation->getId()]),
            ])->createView(),
            'formLivrable' => $this->createForm(LivrableType::class, null, [
                'action' => $this->generateUrl('app_admin_livrable_new', ['id' => $prestation->getId()]),
            ])->createView(),
            'formsFichier' => $this->formulairesFichier($prestation),
            'documents' => $this->documents->findPourReglable($prestation),
        ]);
    }

    /**
     * Un formulaire de dépôt par livrable non encore remis, construit comme
     * les autres plutôt qu'écrit à la main : les noms de champs restent ainsi
     * alignés sur le FormType.
     *
     * @return array<int, \Symfony\Component\Form\FormView>
     */
    private function formulairesFichier(Prestation $prestation): array
    {
        $formulaires = [];

        foreach ($prestation->getLivrables() as $livrable) {
            if ($livrable->estLivre()) {
                continue;
            }

            $formulaires[(int) $livrable->getId()] = $this->createForm(FichierLivrableType::class, null, [
                'action' => $this->generateUrl('app_admin_livrable_fichier', ['id' => $livrable->getId()]),
            ])->createView();
        }

        return $formulaires;
    }

    /**
     * Modification du devis. Fermée dès que la prestation est engagée : le
     * tarif et les options ont alors été acceptés par le client.
     */
    #[Route('/{id}/modifier', name: 'app_admin_prestation_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    #[IsGranted(Permission::PRESTATION_EDIT)]
    public function edit(Request $request, Prestation $prestation, PrestationRepository $repository): Response
    {
        if (StatutPrestation::DEVIS !== $prestation->getStatut()) {
            $this->addFlash('error', sprintf(
                'Le devis n\'est plus modifiable : la prestation est au statut « %s ».',
                $prestation->getStatut()->libelle(),
            ));

            return $this->redirectToRoute('app_admin_prestation_show', ['id' => $prestation->getId()]);
        }

        $form = $this->createForm(PrestationType::class, $prestation);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Le tarif est recalculé : la durée ou la formule ont pu changer.
            $this->appliquerTarif($prestation, $form->get('formule')->getData());
            $repository->save($prestation);

            $this->addFlash('success', sprintf(
                'Devis mis à jour : %s FCFA.',
                number_format($prestation->getMontant(), 0, ',', ' '),
            ));

            return $this->redirectToRoute('app_admin_prestation_show', ['id' => $prestation->getId()]);
        }

        return $this->render('admin/prestation/form.html.twig', [
            'form' => $form,
            'prestation' => $prestation,
            'titre' => sprintf('Modifier le devis n°%d', $prestation->getId()),
        ]);
    }

    /**
     * Planification : date, lieu et agent, puis passage au statut planifiée.
     */
    #[Route('/{id}/planifier', name: 'app_admin_prestation_planifier', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function planifier(Request $request, Prestation $prestation, PrestationRepository $repository): Response
    {
        $form = $this->createForm(PlanificationPrestationType::class, $prestation);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('error', $this->premiereErreur($form) ?? 'La planification est incomplète.');

            return $this->redirectToRoute('app_admin_prestation_show', ['id' => $prestation->getId()]);
        }

        if (!$this->prestationStateMachine->can($prestation, 'planifier')) {
            $this->addFlash('error', $this->motifDeBlocage($prestation, 'planifier'));

            return $this->redirectToRoute('app_admin_prestation_show', ['id' => $prestation->getId()]);
        }

        $this->prestationStateMachine->apply($prestation, 'planifier');
        $repository->save($prestation);

        $this->addFlash('success', sprintf(
            'Prestation planifiée le %s, confiée à %s.',
            $prestation->getDatePrevue()?->format('d/m/Y à H:i'),
            $prestation->getAgentAffecte()?->getNomComplet(),
        ));

        return $this->redirectToRoute('app_admin_prestation_show', ['id' => $prestation->getId()]);
    }

    #[Route(
        '/{id}/transition/{transition}',
        name: 'app_admin_prestation_transition',
        requirements: ['id' => '\d+', 'transition' => '[a-z_]+'],
        methods: ['POST'],
    )]
    public function transition(
        Request $request,
        Prestation $prestation,
        string $transition,
        PrestationRepository $repository,
    ): Response {
        if (!$this->isCsrfTokenValid('transition'.$prestation->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide : aucune modification effectuée.');

            return $this->redirectToRoute('app_admin_prestation_show', ['id' => $prestation->getId()]);
        }

        if (!$this->prestationStateMachine->can($prestation, $transition)) {
            $this->addFlash('error', $this->motifDeBlocage($prestation, $transition));

            return $this->redirectToRoute('app_admin_prestation_show', ['id' => $prestation->getId()]);
        }

        $this->prestationStateMachine->apply($prestation, $transition);
        $repository->save($prestation);

        $this->addFlash('success', sprintf(
            'Prestation n°%d : statut « %s ».',
            $prestation->getId(),
            $prestation->getStatut()->libelle(),
        ));

        return $this->redirectToRoute('app_admin_prestation_show', ['id' => $prestation->getId()]);
    }

    /**
     * Fige le tarif à partir de la formule choisie. Pour une formule à
     * paliers, la durée saisie détermine celui qui s'applique.
     */
    private function appliquerTarif(Prestation $prestation, Formule $formule): void
    {
        $duree = $prestation->getDureeSecondes();

        $prestation->setTarif(null !== $duree
            ? $this->tarificateur->figerPourValeur($formule, $duree)
            : $this->tarificateur->figer($formule));
    }

    /**
     * Distingue le refus dû à l'enchaînement des statuts de celui dû aux
     * habilitations ou aux règles métier, pour que le message reste
     * compréhensible.
     */
    private function motifDeBlocage(Prestation $prestation, string $transition): string
    {
        $refusParStatut = sprintf(
            'Opération impossible depuis le statut « %s ».',
            $prestation->getStatut()->libelle(),
        );

        foreach ($this->prestationStateMachine->buildTransitionBlockerList($prestation, $transition) as $blocage) {
            return TransitionBlocker::BLOCKED_BY_MARKING === $blocage->getCode()
                ? $refusParStatut
                : $blocage->getMessage();
        }

        return $refusParStatut;
    }

    private function premiereErreur(FormInterface $form): ?string
    {
        foreach ($form->getErrors(true) as $erreur) {
            return $erreur->getMessage();
        }

        return null;
    }
}
