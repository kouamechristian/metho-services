<?php

namespace App\Controller\Admin;

use App\Entity\Formule;
use App\Enum\Pole;
use App\Form\FormuleType;
use App\Repository\FormuleRepository;
use App\Repository\TarifHistoriqueRepository;
use App\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Gestion de la grille tarifaire. Réservée à l'administration via les
 * habilitations TARIF_VIEW et TARIF_MANAGE (voir docs/permissions.md).
 */
#[Route('/admin/tarifs')]
#[IsGranted(Permission::TARIF_VIEW)]
class FormuleController extends AbstractController
{
    #[Route('', name: 'app_admin_formule_index', methods: ['GET'])]
    public function index(Request $request, FormuleRepository $repository): Response
    {
        $pole = Pole::tryFrom((string) $request->query->get('pole', ''));

        return $this->render('admin/formule/index.html.twig', [
            'formules' => $repository->findPourAdministration($pole),
            'poles' => Pole::cases(),
            'poleFiltre' => $pole,
        ]);
    }

    #[Route('/nouvelle', name: 'app_admin_formule_new', methods: ['GET', 'POST'])]
    #[IsGranted(Permission::TARIF_MANAGE)]
    public function new(Request $request, FormuleRepository $repository): Response
    {
        $formule = new Formule();
        $form = $this->createForm(FormuleType::class, $formule);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // La première période d'historique est ouverte automatiquement
            // par TarifHistoriqueSubscriber.
            $repository->save($formule);
            $this->addFlash('success', sprintf('Formule « %s » créée.', $formule->getLibelle()));

            return $this->redirectToRoute('app_admin_formule_show', ['id' => $formule->getId()]);
        }

        return $this->render('admin/formule/form.html.twig', [
            'form' => $form,
            'formule' => $formule,
            'titre' => 'Nouvelle formule',
        ]);
    }

    #[Route('/{id}', name: 'app_admin_formule_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(Formule $formule, TarifHistoriqueRepository $historiques): Response
    {
        return $this->render('admin/formule/show.html.twig', [
            'formule' => $formule,
            'historique' => $historiques->historiqueDe($formule),
        ]);
    }

    #[Route('/{id}/modifier', name: 'app_admin_formule_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    #[IsGranted(Permission::TARIF_MANAGE)]
    public function edit(Request $request, Formule $formule, FormuleRepository $repository): Response
    {
        $montantInitial = $formule->getMontant();
        $form = $this->createForm(FormuleType::class, $formule);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $repository->save($formule);

            $this->addFlash('success', $montantInitial !== $formule->getMontant()
                ? sprintf(
                    'Formule mise à jour. Le montant passe de %s à %s FCFA ; les commandes déjà passées conservent leur montant.',
                    number_format((int) $montantInitial, 0, ',', ' '),
                    number_format((int) $formule->getMontant(), 0, ',', ' '),
                )
                : 'Formule mise à jour.');

            return $this->redirectToRoute('app_admin_formule_show', ['id' => $formule->getId()]);
        }

        return $this->render('admin/formule/form.html.twig', [
            'form' => $form,
            'formule' => $formule,
            'titre' => sprintf('Modifier « %s »', $formule->getLibelle()),
        ]);
    }

    #[Route('/{id}/basculer', name: 'app_admin_formule_toggle', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted(Permission::TARIF_MANAGE)]
    public function basculer(Request $request, Formule $formule, FormuleRepository $repository): Response
    {
        if (!$this->isCsrfTokenValid('basculer'.$formule->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide : aucune modification effectuée.');

            return $this->redirectToRoute('app_admin_formule_index');
        }

        $formule->setActif(!$formule->isActif());
        $repository->save($formule);
        $this->addFlash('success', sprintf(
            'Formule « %s » %s.',
            $formule->getLibelle(),
            $formule->isActif() ? 'réactivée' : 'désactivée',
        ));

        return $this->redirectToRoute('app_admin_formule_index');
    }

    /**
     * Suppression définitive, historique des prix compris. Destinée à
     * corriger une formule créée par erreur : une formule qui a déjà servi
     * doit être désactivée, non supprimée.
     */
    #[Route('/{id}/supprimer', name: 'app_admin_formule_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted(Permission::TARIF_MANAGE)]
    public function delete(Request $request, Formule $formule, FormuleRepository $repository): Response
    {
        if (!$this->isCsrfTokenValid('supprimer'.$formule->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide : aucune suppression effectuée.');

            return $this->redirectToRoute('app_admin_formule_index');
        }

        $libelle = $formule->getLibelle();
        $repository->remove($formule);
        $this->addFlash('success', sprintf('Formule « %s » supprimée, ainsi que son historique de prix.', $libelle));

        return $this->redirectToRoute('app_admin_formule_index');
    }
}
