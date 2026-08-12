<?php

namespace App\Controller\Admin;

use App\Entity\CommandeMarche;
use App\Entity\DocumentCommercial;
use App\Entity\Prestation;
use App\Entity\Reglable;
use App\Entity\Reservation;
use App\Enum\TypeDocument;
use App\Repository\CommandeMarcheRepository;
use App\Repository\DocumentCommercialRepository;
use App\Repository\PrestationRepository;
use App\Repository\ReservationRepository;
use App\Security\Permission;
use App\Service\FabriqueDocuments;
use App\Service\GenerateurPdf;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Émission et téléchargement des devis et factures, pour les trois pôles.
 *
 * L'émission est un **acte** : elle consomme un numéro de la série, qui n'est
 * jamais réattribué. Elle se fait donc en POST, avec jeton CSRF, jamais par un
 * simple lien qu'un aspirateur de pages pourrait suivre.
 *
 * Le téléchargement, lui, est une lecture : le PDF est reconstruit à la volée
 * à partir des données figées dans le document. Deux téléchargements du même
 * document produisent donc le même papier.
 */
#[Route('/admin/documents')]
#[IsGranted(Permission::FACTURE_VIEW)]
class DocumentController extends AbstractController
{
    public function __construct(
        private readonly FabriqueDocuments $fabrique,
        private readonly GenerateurPdf $pdf,
        private readonly DocumentCommercialRepository $documents,
    ) {
    }

    /**
     * Registre des documents émis — la vue du comptable.
     */
    #[Route('', name: 'app_admin_document_index', methods: ['GET'])]
    public function index(Request $requete): Response
    {
        $type = TypeDocument::tryFrom((string) $requete->query->get('type', ''));
        $annee = $requete->query->getInt('annee') ?: null;

        return $this->render('admin/document/index.html.twig', [
            'documents' => $this->documents->findPourRegistre($type, $annee),
            'types' => TypeDocument::cases(),
            'typeFiltre' => $type,
            'anneeFiltre' => $annee,
            'annees' => range((int) date('Y'), (int) date('Y') - 4),
        ]);
    }

    /**
     * Émission d'un devis ou d'une facture pour un dossier.
     *
     * Le type est dans l'URL, le dossier désigné par son pôle et son
     * identifiant : un seul point d'entrée pour les trois pôles, puisque la
     * fabrique sait déjà les distinguer.
     */
    #[Route(
        '/emettre/{type}/{pole}/{id}',
        name: 'app_admin_document_emettre',
        requirements: ['type' => 'devis|facture', 'pole' => 'marche|prestation|location', 'id' => '\d+'],
        methods: ['POST'],
    )]
    public function emettre(
        Request $requete,
        string $type,
        string $pole,
        int $id,
        CommandeMarcheRepository $commandes,
        PrestationRepository $prestations,
        ReservationRepository $reservations,
    ): Response {
        $typeDocument = TypeDocument::from($type);
        $dossier = $this->dossier($pole, $id, $commandes, $prestations, $reservations);
        $retour = $this->retourVers($dossier);

        if (!$this->isCsrfTokenValid('document'.$pole.$id, (string) $requete->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide : aucun document n\'a été émis.');

            return $retour;
        }

        // Émettre une facture engage la comptabilité : l'habilitation est plus
        // étroite que celle du devis, qui reste un acte commercial.
        $this->denyAccessUnlessGranted(
            TypeDocument::FACTURE === $typeDocument ? Permission::FACTURE_CREATE : Permission::DEVIS_CREATE
        );

        $document = $this->fabrique->construire($dossier, $typeDocument);

        $this->addFlash('success', sprintf(
            '%s n° %s émis : %s FCFA.',
            $typeDocument->libelle(),
            $document->getNumero(),
            number_format($document->getTotalTtc(), 0, ',', ' '),
        ));

        return $this->redirectToRoute('app_admin_document_pdf', ['id' => $document->getId()]);
    }

    /**
     * Téléchargement du PDF. Reconstruit à la volée : rien n'est stocké.
     */
    #[Route('/{id}/pdf', name: 'app_admin_document_pdf', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function pdf(DocumentCommercial $document): Response
    {
        $reponse = new Response($this->pdf->rendre($document));

        $reponse->headers->set('Content-Type', 'application/pdf');
        $reponse->headers->set(
            'Content-Disposition',
            $reponse->headers->makeDisposition(
                ResponseHeaderBag::DISPOSITION_INLINE,
                $document->nomDeFichier(),
            ),
        );

        // Une pièce comptable ne se met pas en cache partagé.
        $reponse->headers->set('X-Content-Type-Options', 'nosniff');
        $reponse->setPrivate();
        $reponse->setMaxAge(0);

        return $reponse;
    }

    /**
     * Aperçu HTML du même document, pour mettre le gabarit au point sans
     * régénérer un PDF à chaque retouche. Réservé à l'administration.
     */
    #[Route('/{id}/apercu', name: 'app_admin_document_apercu', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[IsGranted(Permission::PARAMETRES_MANAGE)]
    public function apercu(DocumentCommercial $document): Response
    {
        return new Response($this->pdf->html($document));
    }

    private function dossier(
        string $pole,
        int $id,
        CommandeMarcheRepository $commandes,
        PrestationRepository $prestations,
        ReservationRepository $reservations,
    ): Reglable {
        $dossier = match ($pole) {
            'marche' => $commandes->find($id),
            'prestation' => $prestations->find($id),
            'location' => $reservations->find($id),
            default => null,
        };

        return $dossier ?? throw $this->createNotFoundException('Dossier introuvable.');
    }

    private function retourVers(Reglable $dossier): Response
    {
        return match (true) {
            $dossier instanceof CommandeMarche => $this->redirectToRoute('app_admin_marche_show', ['id' => $dossier->getId()]),
            $dossier instanceof Prestation => $this->redirectToRoute('app_admin_prestation_show', ['id' => $dossier->getId()]),
            $dossier instanceof Reservation => $this->redirectToRoute('app_admin_reservation_show', ['id' => $dossier->getId()]),
            default => $this->redirectToRoute('app_admin_document_index'),
        };
    }
}
