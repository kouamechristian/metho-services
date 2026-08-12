<?php

namespace App\Controller\Admin;

use App\Entity\Livrable;
use App\Entity\Prestation;
use App\Form\FichierLivrableType;
use App\Form\LivrableType;
use App\Repository\LivrableRepository;
use App\Security\Permission;
use App\Service\StockageLivrables;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Livrables d'une prestation : description, dépôt du fichier et remise au
 * client.
 *
 * Les fichiers sont stockés hors de public/ ; leur téléchargement passe par
 * ce contrôleur, qui vérifie l'habilitation.
 */
#[Route('/admin/prestations')]
#[IsGranted(Permission::PRESTATION_VIEW)]
class LivrableController extends AbstractController
{
    public function __construct(
        private readonly StockageLivrables $stockage,
    ) {
    }

    #[Route(
        '/{id}/livrables/nouveau',
        name: 'app_admin_livrable_new',
        requirements: ['id' => '\d+'],
        methods: ['POST'],
    )]
    #[IsGranted(Permission::PRESTATION_REALISER, subject: 'prestation')]
    public function new(Request $request, Prestation $prestation, LivrableRepository $repository): Response
    {
        $livrable = new Livrable();
        $form = $this->createForm(LivrableType::class, $livrable);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('error', $this->premiereErreur($form) ?? 'Le livrable n\'a pas pu être enregistré.');

            return $this->redirectToRoute('app_admin_prestation_show', ['id' => $prestation->getId()]);
        }

        $fichier = $form->get('fichier')->getData();
        $chemin = $fichier instanceof UploadedFile ? $this->stockage->enregistrer($fichier) : null;
        $livrable->setFichier($chemin);

        try {
            $prestation->addLivrable($livrable);
            $repository->save($livrable);
        } catch (\Throwable $erreur) {
            // Le fichier est déjà écrit : si l'enregistrement échoue, il ne
            // doit pas rester sur le disque sans ligne qui le référence.
            $this->stockage->supprimer($chemin);

            throw $erreur;
        }

        $this->addFlash('success', 'Livrable enregistré.');

        return $this->redirectToRoute('app_admin_prestation_show', ['id' => $prestation->getId()]);
    }

    /**
     * Dépôt du fichier d'un livrable déjà décrit, ou remplacement.
     */
    #[Route(
        '/livrables/{id}/fichier',
        name: 'app_admin_livrable_fichier',
        requirements: ['id' => '\d+'],
        methods: ['POST'],
    )]
    public function deposerFichier(Request $request, Livrable $livrable, LivrableRepository $repository): Response
    {
        $prestation = $livrable->getPrestation();
        $this->denyAccessUnlessGranted(Permission::PRESTATION_REALISER, $prestation);

        $form = $this->createForm(FichierLivrableType::class);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('error', $this->premiereErreur($form) ?? 'Le fichier n\'a pas pu être déposé.');

            return $this->redirectToRoute('app_admin_prestation_show', ['id' => $prestation?->getId()]);
        }

        /** @var UploadedFile $fichier */
        $fichier = $form->get('fichier')->getData();
        $ancien = $livrable->getFichier();

        $livrable->setFichier($this->stockage->enregistrer($fichier));
        $repository->save($livrable);

        // Après l'enregistrement seulement : si l'écriture avait échoué, le
        // livrable aurait conservé son fichier d'origine.
        $this->stockage->supprimer($ancien);

        $this->addFlash('success', null === $ancien ? 'Fichier déposé.' : 'Fichier remplacé.');

        return $this->redirectToRoute('app_admin_prestation_show', ['id' => $prestation?->getId()]);
    }

    /**
     * Marque le livrable comme remis au client.
     */
    #[Route(
        '/livrables/{id}/remettre',
        name: 'app_admin_livrable_remettre',
        requirements: ['id' => '\d+'],
        methods: ['POST'],
    )]
    public function remettre(Request $request, Livrable $livrable, LivrableRepository $repository): Response
    {
        $prestation = $livrable->getPrestation();
        $this->denyAccessUnlessGranted(Permission::PRESTATION_REALISER, $prestation);

        if (!$this->isCsrfTokenValid('livrable'.$livrable->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide : aucune modification effectuée.');

            return $this->redirectToRoute('app_admin_prestation_show', ['id' => $prestation?->getId()]);
        }

        if (!$livrable->aUnFichier()) {
            $this->addFlash('error', 'Déposez d\'abord le fichier avant de marquer le livrable remis.');

            return $this->redirectToRoute('app_admin_prestation_show', ['id' => $prestation?->getId()]);
        }

        $livrable->marquerLivre();
        $repository->save($livrable);

        $this->addFlash('success', 'Livrable marqué comme remis au client.');

        return $this->redirectToRoute('app_admin_prestation_show', ['id' => $prestation?->getId()]);
    }

    #[Route(
        '/livrables/{id}/supprimer',
        name: 'app_admin_livrable_delete',
        requirements: ['id' => '\d+'],
        methods: ['POST'],
    )]
    public function delete(Request $request, Livrable $livrable, LivrableRepository $repository): Response
    {
        $prestation = $livrable->getPrestation();
        $this->denyAccessUnlessGranted(Permission::PRESTATION_REALISER, $prestation);

        if (!$this->isCsrfTokenValid('livrable'.$livrable->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide : aucune suppression effectuée.');

            return $this->redirectToRoute('app_admin_prestation_show', ['id' => $prestation?->getId()]);
        }

        $repository->remove($livrable);
        $this->addFlash('success', 'Livrable supprimé.');

        return $this->redirectToRoute('app_admin_prestation_show', ['id' => $prestation?->getId()]);
    }

    /**
     * Téléchargement du fichier remis. Seule voie d'accès : les fichiers sont
     * hors de la racine web.
     */
    #[Route(
        '/livrables/{id}/telecharger',
        name: 'app_admin_livrable_telecharger',
        requirements: ['id' => '\d+'],
        methods: ['GET'],
    )]
    public function telecharger(Livrable $livrable): Response
    {
        $cheminRelatif = $livrable->getFichier();

        if (null === $cheminRelatif || null === $chemin = $this->stockage->cheminAbsolu($cheminRelatif)) {
            throw $this->createNotFoundException('Aucun fichier pour ce livrable.');
        }

        // Le type est redéterminé à la lecture, à partir du contenu réel.
        $type = $this->stockage->typeMime($cheminRelatif);

        if (null === $type) {
            throw $this->createNotFoundException('Le fichier n\'est plus d\'un format accepté.');
        }

        $reponse = new BinaryFileResponse($chemin);
        $reponse->headers->set('Content-Type', $type);

        // Téléchargement plutôt qu'affichage : un livrable est une pièce
        // remise, et le catalogue de formats est plus large que des images.
        $reponse->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            sprintf('livrable-%d.%s', $livrable->getId(), pathinfo($chemin, \PATHINFO_EXTENSION)),
        );

        $reponse->headers->set('X-Content-Type-Options', 'nosniff');
        $reponse->setPrivate();
        $reponse->setMaxAge(0);

        return $reponse;
    }

    private function premiereErreur(FormInterface $form): ?string
    {
        foreach ($form->getErrors(true) as $erreur) {
            return $erreur->getMessage();
        }

        return null;
    }
}
