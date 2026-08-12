<?php

namespace App\Controller\Api;

use App\Api\AccesApi;
use App\Attribute\ExigeScope;
use App\Api\Vue;
use App\Entity\CommandeMarche;
use App\Entity\DocumentCommercial;
use App\Entity\Paiement;
use App\Entity\Prestation;
use App\Entity\Reservation;
use App\Repository\CommandeMarcheRepository;
use App\Repository\DocumentCommercialRepository;
use App\Repository\PrestationRepository;
use App\Repository\ReservationRepository;
use App\Service\GenerateurPdf;
use App\Service\SuiviReglements;
use App\Security\ScopeApi;
use Nelmio\ApiDocBundle\Attribute\Security as DocSecurity;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Espace client : historique, soldes et documents.
 *
 * Tout ce que rend ce contrôleur est borné au client du compte connecté —
 * jamais par un identifiant transmis dans la requête, toujours par la fiche
 * client résolue depuis le jeton. Il n'existe donc aucun paramètre à modifier
 * pour voir le dossier d'un autre.
 */
#[Route('/api/moi')]
#[OA\Tag(name: 'Espace client')]
#[DocSecurity(name: 'Bearer')]
#[ExigeScope(ScopeApi::CLIENT)]
class EspaceClientApiController extends ApiController
{
    public function __construct(
        private readonly AccesApi $acces,
        private readonly SuiviReglements $suivi,
    ) {
    }

    /**
     * Historique complet, tous pôles confondus.
     */
    #[Route('/dossiers', name: 'api_moi_dossiers', methods: ['GET'])]
    #[OA\Get(
        summary: 'Historique des dossiers du client',
        description: 'Commandes Marché, prestations et réservations, du plus récent au plus ancien.',
    )]
    #[OA\Response(response: 200, description: 'Dossiers')]
    #[OA\Response(response: 403, description: 'Compte sans fiche client')]
    public function dossiers(
        CommandeMarcheRepository $commandes,
        PrestationRepository $prestations,
        ReservationRepository $reservations,
    ): JsonResponse {
        $client = $this->acces->client();

        return $this->json([
            'client' => Vue::client($client),
            'commandes' => Vue::liste(
                $commandes->findPourClient($client),
                static fn (CommandeMarche $c): array => Vue::commandeMarche($c),
            ),
            'prestations' => Vue::liste(
                $prestations->findPourClient($client),
                static fn (Prestation $p): array => Vue::prestation($p),
            ),
            'reservations' => Vue::liste(
                $reservations->findPourClient($client),
                static fn (Reservation $r): array => Vue::reservation($r),
            ),
        ]);
    }

    /**
     * Situation de règlement : ce qui reste dû, dossier par dossier.
     *
     * Le détail est conservé à côté du total : un solde global ne dit pas s'il
     * vient d'une commande impayée ou de trois locations à moitié réglées, et
     * c'est cette seconde information qui permet d'agir.
     */
    #[Route('/soldes', name: 'api_moi_soldes', methods: ['GET'])]
    #[OA\Get(summary: 'Soldes du client, dossier par dossier')]
    #[OA\Response(response: 200, description: 'Soldes')]
    public function soldes(): JsonResponse
    {
        $bilan = $this->suivi->bilanClient($this->acces->client());

        return $this->json([
            'ensemble' => Vue::bilanReglement($bilan->ensemble),
            'dossiers' => array_map(
                static fn (array $ligne): array => [
                    'dossier' => (string) $ligne['dossier'],
                    'bilan' => Vue::bilanReglement($ligne['bilan']),
                ],
                $bilan->dossiers,
            ),
        ]);
    }

    /**
     * Règlements du client, du plus récent au plus ancien.
     */
    #[Route('/reglements', name: 'api_moi_reglements', methods: ['GET'])]
    #[OA\Get(summary: 'Règlements du client')]
    #[OA\Response(response: 200, description: 'Règlements')]
    public function reglements(): JsonResponse
    {
        return $this->json([
            'reglements' => Vue::liste(
                $this->suivi->reglementsDuClient($this->acces->client()),
                static fn (Paiement $p): array => Vue::paiement($p),
            ),
        ]);
    }

    /**
     * Devis et factures émis au nom du client.
     */
    #[Route('/documents', name: 'api_moi_documents', methods: ['GET'])]
    #[OA\Get(summary: 'Devis et factures du client')]
    #[OA\Response(response: 200, description: 'Documents')]
    public function documents(DocumentCommercialRepository $documents): JsonResponse
    {
        return $this->json([
            'documents' => Vue::liste(
                $documents->findPourClient($this->acces->client()),
                Vue::document(...),
            ),
        ]);
    }

    /**
     * Téléchargement du PDF d'un document.
     *
     * L'appartenance est vérifiée sur le document lui-même : un identifiant
     * deviné n'ouvre pas la facture du voisin.
     */
    #[Route('/documents/{id}/pdf', name: 'api_moi_document_pdf', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[OA\Get(summary: 'Télécharger un document en PDF')]
    #[OA\Response(response: 200, description: 'PDF', content: new OA\MediaType(mediaType: 'application/pdf'))]
    #[OA\Response(response: 403, description: 'Document introuvable ou hors périmètre')]
    public function documentPdf(DocumentCommercial $document, GenerateurPdf $pdf): Response
    {
        $client = $this->acces->client();

        if ($document->getClient()?->getId() !== $client->getId()) {
            return $this->erreur('Document introuvable.', Response::HTTP_FORBIDDEN);
        }

        $reponse = new Response($pdf->rendre($document));
        $reponse->headers->set('Content-Type', 'application/pdf');
        $reponse->headers->set(
            'Content-Disposition',
            $reponse->headers->makeDisposition(
                ResponseHeaderBag::DISPOSITION_ATTACHMENT,
                $document->nomDeFichier(),
            ),
        );
        $reponse->headers->set('X-Content-Type-Options', 'nosniff');
        $reponse->setPrivate();

        return $reponse;
    }
}
