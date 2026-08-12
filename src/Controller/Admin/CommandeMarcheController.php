<?php

namespace App\Controller\Admin;

use App\Entity\ArticleCommande;
use App\Entity\CommandeMarche;
use App\Entity\DepenseMarche;
use App\Entity\Formule;
use App\Enum\StatutArticle;
use App\Enum\StatutCommandeMarche;
use App\Form\AffectationCollecteurType;
use App\Form\ArticleCommandeType;
use App\Form\CommandeMarcheType;
use App\Form\DepenseMarcheType;
use App\Form\JustificatifDepenseType;
use App\Repository\ArticleCommandeRepository;
use App\Repository\CommandeMarcheRepository;
use App\Repository\DepenseMarcheRepository;
use App\Repository\DocumentCommercialRepository;
use App\Security\Permission;
use App\Service\MarcheFinanceService;
use App\Service\StockageJustificatifs;
use App\Service\Tarificateur;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Workflow\TransitionBlocker;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Traitement des commandes du pôle Marché.
 *
 * Aucun changement de statut n'est écrit directement : tout passe par la
 * machine à états `commande_marche`, qui refuse les enchaînements interdits
 * et applique les habilitations via TransitionCommandeMarcheGuard.
 *
 * La journalisation n'est pas appelée ici : AuditSubscriber intercepte les
 * écritures Doctrine, si bien qu'aucune action ne peut lui échapper, pas même
 * si l'on oubliait d'y penser.
 */
#[Route('/admin/marche')]
#[IsGranted(Permission::MARCHE_VIEW)]
class CommandeMarcheController extends AbstractController
{
    public function __construct(
        private readonly WorkflowInterface $commandeMarcheStateMachine,
        private readonly MarcheFinanceService $finance,
        private readonly StockageJustificatifs $justificatifs,
        private readonly DocumentCommercialRepository $documents,
        private readonly ArticleCommandeRepository $articles,
    ) {
    }

    /**
     * Premier message d'erreur du formulaire, pour que le refus soit motivé
     * plutôt que générique — « image trop lourde », « format refusé »…
     */
    private function premiereErreur(FormInterface $form): ?string
    {
        foreach ($form->getErrors(true) as $erreur) {
            return $erreur->getMessage();
        }

        return null;
    }

    #[Route('', name: 'app_admin_marche_index', methods: ['GET'])]
    public function index(Request $request, CommandeMarcheRepository $repository): Response
    {
        $statut = StatutCommandeMarche::tryFrom((string) $request->query->get('statut', ''));

        $commandes = $repository->findPourSuivi($statut);

        return $this->render('admin/marche/index.html.twig', [
            'commandes' => $commandes,
            'bilans' => $this->bilans($commandes),
            'statuts' => StatutCommandeMarche::cases(),
            'statutFiltre' => $statut,
            'repartition' => $repository->compterParStatut(),
        ]);
    }

    #[Route('/nouvelle', name: 'app_admin_marche_new', methods: ['GET', 'POST'])]
    #[IsGranted(Permission::MARCHE_CREATE)]
    public function new(
        Request $request,
        CommandeMarcheRepository $repository,
        Tarificateur $tarificateur,
    ): Response {
        $commande = new CommandeMarche();
        $form = $this->createForm(CommandeMarcheType::class, $commande);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var Formule $formule */
            $formule = $form->get('formule')->getData();

            // Les frais sont recopiés maintenant : une évolution ultérieure de
            // la grille tarifaire n'affectera pas cette commande.
            $commande->setFraisService($tarificateur->figer($formule));
            $repository->save($commande);

            $this->addFlash('success', sprintf(
                'Commande n°%d enregistrée pour %s.',
                $commande->getId(),
                $commande->getClient()?->getNom(),
            ));

            return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande->getId()]);
        }

        return $this->render('admin/marche/new.html.twig', ['form' => $form]);
    }

    /**
     * Vue de suivi : l'état financier et l'avancement de la commande, tous
     * deux recalculés à chaque affichage à partir des données du moment.
     */
    #[Route('/{id}', name: 'app_admin_marche_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(CommandeMarche $commande): Response
    {
        return $this->render('admin/marche/show.html.twig', [
            'commande' => $commande,
            'bilan' => $this->finance->bilan($commande),
            'transitions' => $this->commandeMarcheStateMachine->getEnabledTransitions($commande),
            // La même frise que dans l'espace client : l'agence et le client
            // regardent le même avancement, il n'y en a qu'un à décrire.
            'etapes' => StatutCommandeMarche::etapesDeSuivi(),
            'formAffectation' => $this->createForm(AffectationCollecteurType::class, $commande, [
                'action' => $this->generateUrl('app_admin_marche_affecter', ['id' => $commande->getId()]),
            ])->createView(),
            'formDepense' => $this->createForm(DepenseMarcheType::class, new DepenseMarche(), [
                'action' => $this->generateUrl('app_admin_marche_depense_new', ['id' => $commande->getId()]),
                'articles' => $this->articles->findADepenser($commande),
            ])->createView(),
            'formArticle' => $this->createForm(ArticleCommandeType::class, new ArticleCommande(), [
                'action' => $this->generateUrl('app_admin_marche_article_new', ['id' => $commande->getId()]),
            ])->createView(),
            // Prévision, jamais un montant dû — voir ArticleCommande.
            'estimation' => $this->articles->estimationPourCommande($commande),
            'formsJustificatif' => $this->formulairesJustificatif($commande),
            'documents' => $this->documents->findPourReglable($commande),
        ]);
    }

    /**
     * Un formulaire de téléversement par dépense, pour joindre ou remplacer
     * le reçu sans repasser par la saisie du montant.
     *
     * @return array<int, \Symfony\Component\Form\FormView>
     */
    private function formulairesJustificatif(CommandeMarche $commande): array
    {
        $formulaires = [];

        foreach ($commande->getDepenses() as $depense) {
            $formulaires[(int) $depense->getId()] = $this->createForm(JustificatifDepenseType::class, null, [
                'action' => $this->generateUrl('app_admin_marche_justificatif_upload', ['id' => $depense->getId()]),
            ])->createView();
        }

        return $formulaires;
    }

    /**
     * Applique une transition de la machine à états. Marquer une commande
     * payée, démarrer la course ou livrer passent tous par ici.
     */
    #[Route(
        '/{id}/transition/{transition}',
        name: 'app_admin_marche_transition',
        requirements: ['id' => '\d+', 'transition' => '[a-z_]+'],
        methods: ['POST'],
    )]
    public function transition(
        Request $request,
        CommandeMarche $commande,
        string $transition,
        CommandeMarcheRepository $repository,
    ): Response {
        if (!$this->isCsrfTokenValid('transition'.$commande->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide : aucune modification effectuée.');

            return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande->getId()]);
        }

        if (!$this->commandeMarcheStateMachine->can($commande, $transition)) {
            $this->addFlash('error', $this->motifDeBlocage($commande, $transition));

            return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande->getId()]);
        }

        // Effet de bord propre à la livraison : l'entité exige une date, et la
        // validation la refuserait absente.
        if ('livrer' === $transition && null === $commande->getDateLivraison()) {
            $commande->setDateLivraison(new \DateTimeImmutable());
        }

        $this->commandeMarcheStateMachine->apply($commande, $transition);
        $repository->save($commande);

        $this->addFlash('success', sprintf(
            'Commande n°%d : statut « %s ».',
            $commande->getId(),
            $commande->getStatut()->libelle(),
        ));

        return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande->getId()]);
    }

    /**
     * Affectation d'un collecteur : le choix de l'agent et la transition
     * `affecter_collecteur` forment une seule opération.
     */
    #[Route('/{id}/affecter', name: 'app_admin_marche_affecter', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function affecter(
        Request $request,
        CommandeMarche $commande,
        CommandeMarcheRepository $repository,
    ): Response {
        $form = $this->createForm(AffectationCollecteurType::class, $commande);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('error', 'Aucun collecteur valide n\'a été choisi.');

            return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande->getId()]);
        }

        if (!$this->commandeMarcheStateMachine->can($commande, 'affecter_collecteur')) {
            $this->addFlash('error', $this->motifDeBlocage($commande, 'affecter_collecteur'));

            return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande->getId()]);
        }

        $this->commandeMarcheStateMachine->apply($commande, 'affecter_collecteur');
        $repository->save($commande);

        $this->addFlash('success', sprintf(
            'Commande n°%d affectée à %s.',
            $commande->getId(),
            $commande->getAgentCollecteur()?->getNomComplet(),
        ));

        return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande->getId()]);
    }

    #[Route(
        '/{id}/depenses/nouvelle',
        name: 'app_admin_marche_depense_new',
        requirements: ['id' => '\d+'],
        methods: ['POST'],
    )]
    #[IsGranted(Permission::MARCHE_COMMANDE_EXECUTER, subject: 'commande')]
    public function nouvelleDepense(
        Request $request,
        CommandeMarche $commande,
        DepenseMarcheRepository $repository,
    ): Response {
        $depense = new DepenseMarche();
        $form = $this->createForm(DepenseMarcheType::class, $depense, [
            'articles' => $this->articles->findADepenser($commande),
        ]);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('error', $this->premiereErreur($form)
                ?? 'La dépense n\'a pas pu être enregistrée : vérifiez la saisie.');

            return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande->getId()]);
        }

        $fichier = $form->get('fichier')->getData();
        $chemin = $fichier instanceof UploadedFile ? $this->justificatifs->enregistrer($fichier) : null;
        $depense->setJustificatif($chemin);

        $article = $form->get('article')->getData();

        try {
            $commande->addDepense($depense);

            // Le lien est posé par l'article, qui bascule alors en « acheté ».
            // La dépense, elle, ignore tout des articles : elle reste la seule
            // source du bilan, et n'a pas à connaître ce qui s'y rattache.
            if ($article instanceof ArticleCommande && $article->getCommande() === $commande) {
                $article->setDepense($depense);
            }

            $repository->save($depense);
        } catch (\Throwable $erreur) {
            // Le fichier est déjà écrit : si l'enregistrement échoue, il ne
            // doit pas rester sur le disque sans ligne qui le référence.
            $this->justificatifs->supprimer($chemin);

            throw $erreur;
        }

        $bilan = $this->finance->bilan($commande);
        $this->addFlash('success', $bilan->budgetDepasse()
            ? sprintf(
                'Dépense enregistrée. Budget dépassé de %s FCFA.',
                number_format($bilan->depassement, 0, ',', ' '),
            )
            : sprintf(
                'Dépense enregistrée. Monnaie à rendre : %s FCFA.',
                number_format($bilan->monnaieARendre, 0, ',', ' '),
            ));

        return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande->getId()]);
    }

    /**
     * Joint un reçu à une dépense déjà saisie, ou remplace celui qui s'y
     * trouve. L'ancien fichier est effacé pour ne pas laisser d'orphelin.
     */
    #[Route(
        '/depenses/{id}/justificatif',
        name: 'app_admin_marche_justificatif_upload',
        requirements: ['id' => '\d+'],
        methods: ['POST'],
    )]
    public function televerserJustificatif(
        Request $request,
        DepenseMarche $depense,
        DepenseMarcheRepository $repository,
    ): Response {
        $commande = $depense->getCommande();
        $this->denyAccessUnlessGranted(Permission::MARCHE_COMMANDE_EXECUTER, $commande);

        $form = $this->createForm(JustificatifDepenseType::class);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('error', $this->premiereErreur($form) ?? 'Le justificatif n\'a pas pu être enregistré.');

            return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande?->getId()]);
        }

        /** @var UploadedFile $fichier */
        $fichier = $form->get('fichier')->getData();
        $ancien = $depense->getJustificatif();

        $depense->setJustificatif($this->justificatifs->enregistrer($fichier));
        $repository->save($depense);

        // Après l'enregistrement seulement : si l'écriture avait échoué, la
        // dépense aurait conservé son reçu d'origine.
        $this->justificatifs->supprimer($ancien);

        $this->addFlash('success', null === $ancien
            ? sprintf('Reçu joint à la dépense « %s ».', $depense->getLibelle())
            : sprintf('Reçu de la dépense « %s » remplacé.', $depense->getLibelle()));

        return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande?->getId()]);
    }

    #[Route(
        '/depenses/{id}/supprimer',
        name: 'app_admin_marche_depense_delete',
        requirements: ['id' => '\d+'],
        methods: ['POST'],
    )]
    public function supprimerDepense(
        Request $request,
        DepenseMarche $depense,
        DepenseMarcheRepository $repository,
    ): Response {
        $commande = $depense->getCommande();
        $this->denyAccessUnlessGranted(Permission::MARCHE_COMMANDE_EXECUTER, $commande);

        if (!$this->isCsrfTokenValid('depense'.$depense->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide : aucune suppression effectuée.');

            return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande?->getId()]);
        }

        $libelle = $depense->getLibelle();

        // L'article qu'elle soldait redevient à acheter.
        //
        // Le déliage est fait ici, explicitement, et non laissé au
        // `ON DELETE SET NULL` de la base : celui-ci n'est appliqué que si le
        // moteur fait respecter les clés étrangères — SQLite ne le fait pas
        // par défaut, et la suite de tests tourne dessus — et il laisserait de
        // toute façon l'ORM avec un article pointant vers une dépense
        // disparue le temps de la requête. La contrainte reste en base comme
        // filet, pas comme mécanisme.
        $this->articles->findParDepense($depense)?->setDepense(null);

        $repository->remove($depense);
        $this->addFlash('success', sprintf('Dépense « %s » supprimée.', $libelle));

        return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande?->getId()]);
    }

    // -----------------------------------------------------------------
    //  La liste de courses, ligne à ligne
    // -----------------------------------------------------------------

    /**
     * Ajoute une ligne à la liste de courses.
     *
     * Le texte libre déposé par le client n'est pas touché : il reste la
     * demande, mot pour mot. Voir App\Entity\ArticleCommande.
     */
    #[Route(
        '/{id}/articles/nouveau',
        name: 'app_admin_marche_article_new',
        requirements: ['id' => '\d+'],
        methods: ['POST'],
    )]
    #[IsGranted(Permission::MARCHE_COMMANDE_EXECUTER, subject: 'commande')]
    public function nouvelArticle(Request $request, CommandeMarche $commande): Response
    {
        $article = new ArticleCommande();
        $form = $this->createForm(ArticleCommandeType::class, $article);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('error', $this->premiereErreur($form)
                ?? 'L\'article n\'a pas pu être ajouté : vérifiez la saisie.');

            return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande->getId()]);
        }

        $commande->addArticle($article);
        $this->articles->save($article);

        $this->addFlash('success', sprintf('Article « %s » ajouté à la liste.', $article->getLibelle()));

        return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande->getId()]);
    }

    /**
     * Marque un article introuvable au marché, ou le remet à acheter.
     *
     * Les deux seuls états qu'on pose à la main : « acheté » se gagne en
     * enregistrant une dépense, jamais en cochant une case.
     */
    #[Route(
        '/articles/{id}/statut',
        name: 'app_admin_marche_article_statut',
        requirements: ['id' => '\d+'],
        methods: ['POST'],
    )]
    public function statutArticle(Request $request, ArticleCommande $article): Response
    {
        $commande = $article->getCommande();
        $this->denyAccessUnlessGranted(Permission::MARCHE_COMMANDE_EXECUTER, $commande);

        if (!$this->isCsrfTokenValid('article'.$article->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide : aucun changement effectué.');

            return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande?->getId()]);
        }

        if (null !== $article->getDepense()) {
            // Une dépense y est rattachée : le statut n'est plus une opinion,
            // c'est un fait comptable. Le délier passe par la suppression de
            // la dépense, qui laisse une trace, pas par un bouton d'état.
            $this->addFlash('error', 'Cet article est soldé par une dépense : supprimez-la d\'abord.');

            return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande?->getId()]);
        }

        $article->setStatut(
            StatutArticle::INTROUVABLE === $article->getStatut()
                ? StatutArticle::A_ACHETER
                : StatutArticle::INTROUVABLE,
        );
        $this->articles->save($article);

        return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande?->getId()]);
    }

    #[Route(
        '/articles/{id}/supprimer',
        name: 'app_admin_marche_article_delete',
        requirements: ['id' => '\d+'],
        methods: ['POST'],
    )]
    public function supprimerArticle(Request $request, ArticleCommande $article): Response
    {
        $commande = $article->getCommande();
        $this->denyAccessUnlessGranted(Permission::MARCHE_COMMANDE_EXECUTER, $commande);

        if (!$this->isCsrfTokenValid('article'.$article->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide : aucune suppression effectuée.');

            return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande?->getId()]);
        }

        // Retirer une ligne de courses ne retire pas la dépense qui l'a
        // soldée : l'argent est sorti, le bilan doit continuer de le compter.
        $libelle = $article->getLibelle();
        $this->articles->remove($article);

        $this->addFlash('success', sprintf('Article « %s » retiré de la liste.', $libelle));

        return $this->redirectToRoute('app_admin_marche_show', ['id' => $commande?->getId()]);
    }

    /**
     * Distingue le refus dû à l'enchaînement des statuts de celui dû aux
     * habilitations, pour que le message reste compréhensible.
     */
    private function motifDeBlocage(CommandeMarche $commande, string $transition): string
    {
        $refusParStatut = sprintf(
            'Opération impossible depuis le statut « %s ».',
            $commande->getStatut()->libelle(),
        );

        foreach ($this->commandeMarcheStateMachine->buildTransitionBlockerList($commande, $transition) as $blocage) {
            // Le blocage lié au statut porte un message technique en anglais,
            // sans clé de traduction : on le reformule. Ceux qui viennent du
            // guard sont déjà rédigés en français.
            return TransitionBlocker::BLOCKED_BY_MARKING === $blocage->getCode()
                ? $refusParStatut
                : $blocage->getMessage();
        }

        return $refusParStatut;
    }

    /**
     * @param list<CommandeMarche> $commandes
     *
     * @return array<int, \App\Service\BilanMarche>
     */
    private function bilans(array $commandes): array
    {
        $bilans = [];

        foreach ($commandes as $commande) {
            $bilans[(int) $commande->getId()] = $this->finance->bilan($commande);
        }

        return $bilans;
    }
}
