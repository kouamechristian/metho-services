<?php

namespace App\Controller\Admin;

use App\Entity\Formule;
use App\Entity\PalierTarifaire;
use App\Form\PalierTarifaireType;
use App\Repository\PalierTarifaireRepository;
use App\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Gestion des paliers d'une formule. Les paliers vivent toujours dans le
 * contexte de leur formule : la navigation ramène systématiquement à sa fiche.
 */
#[Route('/admin/tarifs')]
#[IsGranted(Permission::TARIF_MANAGE)]
class PalierTarifaireController extends AbstractController
{
    #[Route(
        '/{id}/paliers/nouveau',
        name: 'app_admin_palier_new',
        requirements: ['id' => '\d+'],
        methods: ['GET', 'POST'],
    )]
    public function new(Request $request, Formule $formule, PalierTarifaireRepository $repository): Response
    {
        $palier = new PalierTarifaire();
        $formule->addPalier($palier);
        $palier->setPosition($formule->getPaliers()->count());

        $form = $this->createForm(PalierTarifaireType::class, $palier, [
            'unite_bornes' => $formule->getTypeTarif()?->uniteBornes(),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $repository->save($palier);
            $this->addFlash('success', sprintf('Palier « %s » ajouté.', $palier->getLibelle()));

            return $this->redirectToRoute('app_admin_formule_show', ['id' => $formule->getId()]);
        }

        return $this->render('admin/formule/palier_form.html.twig', [
            'form' => $form,
            'formule' => $formule,
            'palier' => $palier,
            'titre' => sprintf('Nouveau palier — %s', $formule->getLibelle()),
        ]);
    }

    #[Route(
        '/paliers/{id}/modifier',
        name: 'app_admin_palier_edit',
        requirements: ['id' => '\d+'],
        methods: ['GET', 'POST'],
    )]
    public function edit(Request $request, PalierTarifaire $palier, PalierTarifaireRepository $repository): Response
    {
        $formule = $palier->getFormule();
        $montantInitial = $palier->getMontant();

        $form = $this->createForm(PalierTarifaireType::class, $palier, [
            'unite_bornes' => $formule?->getTypeTarif()?->uniteBornes(),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $repository->save($palier);

            $this->addFlash('success', $montantInitial !== $palier->getMontant()
                ? sprintf(
                    'Palier mis à jour. Le montant passe de %s à %s FCFA ; les commandes déjà passées conservent leur montant.',
                    number_format((int) $montantInitial, 0, ',', ' '),
                    number_format((int) $palier->getMontant(), 0, ',', ' '),
                )
                : 'Palier mis à jour.');

            return $this->redirectToRoute('app_admin_formule_show', ['id' => $formule?->getId()]);
        }

        return $this->render('admin/formule/palier_form.html.twig', [
            'form' => $form,
            'formule' => $formule,
            'palier' => $palier,
            'titre' => sprintf('Modifier le palier « %s »', $palier->getLibelle()),
        ]);
    }

    #[Route(
        '/paliers/{id}/supprimer',
        name: 'app_admin_palier_delete',
        requirements: ['id' => '\d+'],
        methods: ['POST'],
    )]
    public function delete(Request $request, PalierTarifaire $palier, PalierTarifaireRepository $repository): Response
    {
        $formule = $palier->getFormule();

        if (!$this->isCsrfTokenValid('supprimer-palier'.$palier->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide : aucune suppression effectuée.');

            return $this->redirectToRoute('app_admin_formule_show', ['id' => $formule?->getId()]);
        }

        $libelle = $palier->getLibelle();
        $repository->remove($palier);
        $this->addFlash('success', sprintf('Palier « %s » supprimé, ainsi que son historique de prix.', $libelle));

        return $this->redirectToRoute('app_admin_formule_show', ['id' => $formule?->getId()]);
    }
}
