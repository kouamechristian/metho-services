<?php

namespace App\Controller\Admin;

use App\Entity\Vehicule;
use App\Enum\CategorieVehicule;
use App\Enum\EtatVehicule;
use App\Form\VehiculeType;
use App\Repository\VehiculeRepository;
use App\Security\Permission;
use App\Service\StockagePhotosVehicules;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Gestion du parc de véhicules du pôle Location.
 *
 * La consultation est ouverte aux chauffeurs (VEHICULE_VIEW) — ils doivent
 * savoir quel véhicule est disponible — tandis que l'entrée, la modification
 * et la sortie d'un véhicule relèvent de l'encadrement (VEHICULE_MANAGE).
 * Voir docs/permissions.md.
 */
#[Route('/admin/vehicules')]
#[IsGranted(Permission::VEHICULE_VIEW)]
class VehiculeController extends AbstractController
{
    public function __construct(
        private readonly StockagePhotosVehicules $stockage,
    ) {
    }

    #[Route('', name: 'app_admin_vehicule_index', methods: ['GET'])]
    public function index(Request $request, VehiculeRepository $repository): Response
    {
        $etat = EtatVehicule::tryFrom((string) $request->query->get('etat', ''));
        $categorie = CategorieVehicule::tryFrom((string) $request->query->get('categorie', ''));

        return $this->render('admin/vehicule/index.html.twig', [
            'vehicules' => $repository->findPourAdministration($etat, $categorie),
            'etats' => EtatVehicule::cases(),
            'categories' => CategorieVehicule::cases(),
            'etatFiltre' => $etat,
            'categorieFiltre' => $categorie,
            'effectifs' => $repository->compterParEtat(),
        ]);
    }

    #[Route('/nouveau', name: 'app_admin_vehicule_new', methods: ['GET', 'POST'])]
    #[IsGranted(Permission::VEHICULE_MANAGE)]
    public function new(Request $request, VehiculeRepository $repository): Response
    {
        $vehicule = new Vehicule();
        $form = $this->createForm(VehiculeType::class, $vehicule);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $photo = $form->get('photo')->getData();
            $chemin = $photo instanceof UploadedFile ? $this->stockage->enregistrer($photo) : null;
            $vehicule->setPhoto($chemin);

            try {
                $repository->save($vehicule);
            } catch (\Throwable $erreur) {
                // La photo est déjà écrite : si l'enregistrement échoue, elle
                // ne doit pas rester sur le disque sans fiche qui la référence.
                $this->stockage->supprimer($chemin);

                throw $erreur;
            }

            $this->addFlash('success', sprintf(
                'Véhicule %s ajouté au parc.',
                $vehicule->getImmatriculation(),
            ));

            return $this->redirectToRoute('app_admin_vehicule_show', ['id' => $vehicule->getId()]);
        }

        return $this->render('admin/vehicule/form.html.twig', [
            'form' => $form,
            'vehicule' => $vehicule,
            'titre' => 'Nouveau véhicule',
        ]);
    }

    #[Route('/{id}', name: 'app_admin_vehicule_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(Vehicule $vehicule): Response
    {
        return $this->render('admin/vehicule/show.html.twig', [
            'vehicule' => $vehicule,
            'etats' => EtatVehicule::cases(),
        ]);
    }

    #[Route('/{id}/modifier', name: 'app_admin_vehicule_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    #[IsGranted(Permission::VEHICULE_MANAGE)]
    public function edit(Request $request, Vehicule $vehicule, VehiculeRepository $repository): Response
    {
        $form = $this->createForm(VehiculeType::class, $vehicule, [
            'avec_photo_existante' => $vehicule->aUnePhoto(),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $ancienne = $vehicule->getPhoto();
            $photo = $form->get('photo')->getData();
            $retrait = $form->has('supprimerPhoto') && true === $form->get('supprimerPhoto')->getData();

            if ($photo instanceof UploadedFile) {
                $vehicule->setPhoto($this->stockage->enregistrer($photo));
            } elseif ($retrait) {
                $vehicule->setPhoto(null);
            }

            $repository->save($vehicule);

            // Après l'enregistrement seulement : si l'écriture en base avait
            // échoué, la fiche aurait conservé sa photo d'origine.
            if ($ancienne !== $vehicule->getPhoto()) {
                $this->stockage->supprimer($ancienne);
            }

            $this->addFlash('success', sprintf(
                'Fiche du véhicule %s mise à jour.',
                $vehicule->getImmatriculation(),
            ));

            return $this->redirectToRoute('app_admin_vehicule_show', ['id' => $vehicule->getId()]);
        }

        return $this->render('admin/vehicule/form.html.twig', [
            'form' => $form,
            'vehicule' => $vehicule,
            'titre' => sprintf('Modifier %s', $vehicule->getImmatriculation()),
        ]);
    }

    /**
     * Changement d'état depuis la liste ou la fiche : le geste courant de
     * l'exploitation — départ en location, entrée à l'atelier, retour au parc
     * — sans repasser par le formulaire complet.
     */
    #[Route('/{id}/etat', name: 'app_admin_vehicule_etat', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted(Permission::VEHICULE_MANAGE)]
    public function changerEtat(Request $request, Vehicule $vehicule, VehiculeRepository $repository): Response
    {
        if (!$this->isCsrfTokenValid('etat'.$vehicule->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide : aucune modification effectuée.');

            return $this->redirectToRoute('app_admin_vehicule_index');
        }

        $nouvel = EtatVehicule::tryFrom((string) $request->request->get('etat', ''));

        if (null === $nouvel) {
            $this->addFlash('error', 'État inconnu : aucune modification effectuée.');

            return $this->redirectToRoute('app_admin_vehicule_show', ['id' => $vehicule->getId()]);
        }

        if ($nouvel === $vehicule->getEtat()) {
            $this->addFlash('info', sprintf(
                'Le véhicule %s est déjà « %s ».',
                $vehicule->getImmatriculation(),
                $nouvel->libelle(),
            ));

            return $this->redirectToRoute('app_admin_vehicule_show', ['id' => $vehicule->getId()]);
        }

        $vehicule->setEtat($nouvel);
        $repository->save($vehicule);

        $this->addFlash('success', sprintf(
            'Véhicule %s : état « %s ».',
            $vehicule->getImmatriculation(),
            $nouvel->libelle(),
        ));

        return $this->redirectToRoute('app_admin_vehicule_show', ['id' => $vehicule->getId()]);
    }

    /**
     * Sortie définitive du parc, photo comprise. Destinée à corriger une fiche
     * créée par erreur : un véhicule cédé ou hors service se met en
     * maintenance, il ne se supprime pas — son historique de location doit
     * rester lisible.
     */
    #[Route('/{id}/supprimer', name: 'app_admin_vehicule_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted(Permission::VEHICULE_MANAGE)]
    public function delete(Request $request, Vehicule $vehicule, VehiculeRepository $repository): Response
    {
        if (!$this->isCsrfTokenValid('supprimer'.$vehicule->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide : aucune suppression effectuée.');

            return $this->redirectToRoute('app_admin_vehicule_index');
        }

        $immatriculation = $vehicule->getImmatriculation();
        $photo = $vehicule->getPhoto();

        $repository->remove($vehicule);

        // Après la suppression en base seulement : une photo effacée alors que
        // la fiche subsiste laisserait une vignette morte.
        $this->stockage->supprimer($photo);

        $this->addFlash('success', sprintf('Véhicule %s retiré du parc.', $immatriculation));

        return $this->redirectToRoute('app_admin_vehicule_index');
    }

    /**
     * Seule voie d'accès aux photos : les fichiers sont stockés hors de
     * public/, le serveur web ne peut donc pas les livrer de lui-même. Le
     * contrôle d'habilitation s'applique aussi bien à la vignette de la liste
     * qu'à une URL recopiée dans un autre onglet.
     */
    #[Route('/{id}/photo', name: 'app_admin_vehicule_photo', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function photo(Vehicule $vehicule): Response
    {
        $cheminRelatif = $vehicule->getPhoto();

        if (null === $cheminRelatif || null === $chemin = $this->stockage->cheminAbsolu($cheminRelatif)) {
            throw $this->createNotFoundException('Aucune photo pour ce véhicule.');
        }

        // Le type est redéterminé à la lecture, à partir du contenu réel : on
        // ne renvoie jamais un en-tête déduit d'une donnée stockée en base.
        $type = $this->stockage->typeMime($cheminRelatif);

        if (null === $type) {
            throw $this->createNotFoundException('La photo n\'est plus un fichier image valide.');
        }

        $reponse = new BinaryFileResponse($chemin);
        $reponse->headers->set('Content-Type', $type);

        // Affichage dans le navigateur, sous un nom lisible qui ne révèle pas
        // le nom de stockage.
        $reponse->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_INLINE,
            sprintf('vehicule-%d.%s', $vehicule->getId(), pathinfo($chemin, \PATHINFO_EXTENSION)),
        );

        // Interdit au navigateur de réinterpréter le type annoncé, et aux
        // caches partagés de conserver la photo.
        $reponse->headers->set('X-Content-Type-Options', 'nosniff');
        $reponse->setPrivate();
        $reponse->setMaxAge(0);

        return $reponse;
    }
}
