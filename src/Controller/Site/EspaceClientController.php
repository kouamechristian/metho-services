<?php

namespace App\Controller\Site;

use App\Entity\CommandeMarche;
use App\Entity\DepenseMarche;
use App\Entity\DocumentCommercial;
use App\Entity\Livrable;
use App\Entity\Prestation;
use App\Entity\Reservation;
use App\Enum\StatutCommandeMarche;
use App\Enum\StatutPrestation;
use App\Enum\StatutReservation;
use App\Repository\ArticleCommandeRepository;
use App\Repository\ClientRepository;
use App\Repository\CommandeMarcheRepository;
use App\Repository\DocumentCommercialRepository;
use App\Repository\PrestationRepository;
use App\Repository\ReservationRepository;
use App\Security\Permission;
use App\Service\GenerateurPdf;
use App\Service\MarcheFinanceService;
use App\Service\StockageJustificatifs;
use App\Service\StockageLivrables;
use App\Service\SuiviReglements;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Espace client : suivi des dossiers et historique.
 *
 * Tout ce que rend ce contrôleur est borné au client **résolu depuis le
 * compte connecté**, jamais depuis un identifiant transmis dans l'URL. Il
 * n'existe donc aucun paramètre à modifier pour voir le dossier d'un autre —
 * même principe que l'API (voir App\Api\AccesApi).
 *
 * L'espace est facultatif : on peut commander sans compte. Il n'apporte que
 * le suivi.
 */
#[Route('/espace-client', name: 'app_espace_client')]
#[IsGranted(Permission::ESPACE_CLIENT_ACCESS)]
class EspaceClientController extends AbstractController
{
    public function __construct(
        private readonly ClientRepository $clients,
        private readonly ArticleCommandeRepository $articles,
    ) {
    }

    #[Route('', name: '', methods: ['GET'])]
    public function index(
        CommandeMarcheRepository $commandes,
        PrestationRepository $prestations,
        ReservationRepository $reservations,
        DocumentCommercialRepository $documents,
        SuiviReglements $suivi,
    ): Response {
        $client = $this->clients->findOneByUser($this->getUser());

        if (null === $client) {
            // Compte client sans fiche : rien à suivre, et le dire vaut mieux
            // qu'afficher un écran vide sans explication.
            return $this->render('site/espace/sans_fiche.html.twig');
        }

        return $this->render('site/espace/index.html.twig', [
            'client' => $client,
            'commandes' => $commandes->findPourClient($client),
            'prestations' => $prestations->findPourClient($client),
            'reservations' => $reservations->findPourClient($client),
            'documents' => $documents->findPourClient($client),
            'bilan' => $suivi->bilanClient($client),
        ]);
    }

    #[Route('/commandes/{id}', name: '_commande', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function commande(CommandeMarche $commande, MarcheFinanceService $finance): Response
    {
        $this->exigerQueCeSoitLeSien($commande->getClient()?->getId());

        return $this->render('site/espace/commande.html.twig', [
            'commande' => $commande,
            'bilan' => $finance->bilan($commande),
            // Les étapes de la frise viennent de l'énumération, qui porte le
            // regroupement des sept statuts internes en quatre repères
            // lisibles. Le gabarit n'a pas à connaître cette règle.
            'etapes' => StatutCommandeMarche::etapesDeSuivi(),
            // Prévision de course, présentée comme telle : c'est l'argent du
            // client qui sera engagé, il a le droit de savoir ce qu'on prévoit.
            // Elle n'entre dans aucun décompte (voir docs/finance-marche.md).
            'estimation' => $this->articles->estimationPourCommande($commande),
        ]);
    }

    #[Route('/prestations/{id}', name: '_prestation', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function prestation(
        Prestation $prestation,
        SuiviReglements $suivi,
        DocumentCommercialRepository $documents,
    ): Response {
        $this->exigerQueCeSoitLeSien($prestation->getClient()?->getId());

        return $this->render('site/espace/prestation.html.twig', [
            'prestation' => $prestation,
            'etapes' => StatutPrestation::etapesDeSuivi(),
            // Ce qu'il reste à régler sur ce dossier précis : le client n'a
            // pas à déduire son solde du total de son espace.
            'reglement' => $suivi->bilan($prestation),
            'documents' => $documents->findPourReglable($prestation),
        ]);
    }

    #[Route('/reservations/{id}', name: '_reservation', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function reservation(
        Reservation $reservation,
        SuiviReglements $suivi,
        DocumentCommercialRepository $documents,
    ): Response {
        $this->exigerQueCeSoitLeSien($reservation->getClient()?->getId());

        return $this->render('site/espace/reservation.html.twig', [
            'reservation' => $reservation,
            'etapes' => StatutReservation::etapesDeSuivi(),
            'reglement' => $suivi->bilan($reservation),
            'documents' => $documents->findPourReglable($reservation),
        ]);
    }

    /**
     * Téléchargement d'un devis ou d'une facture.
     */
    #[Route('/documents/{id}/pdf', name: '_document', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function document(DocumentCommercial $document, GenerateurPdf $pdf): Response
    {
        $this->exigerQueCeSoitLeSien($document->getClient()?->getId());

        $reponse = new Response($pdf->rendre($document));
        $reponse->headers->set('Content-Type', 'application/pdf');
        $reponse->headers->set('Content-Disposition', $reponse->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $document->nomDeFichier(),
        ));
        $reponse->headers->set('X-Content-Type-Options', 'nosniff');
        $reponse->setPrivate();

        return $reponse;
    }

    /**
     * Photo du reçu d'une dépense engagée sur le budget du client.
     *
     * ─────────────────────────────────────────────────────────────────────
     *  POURQUOI LE CLIENT Y A DROIT
     *
     *  Le budget confié **reste son argent** : il est dépensé sur
     *  justificatifs, et le reliquat lui est rendu à la livraison (voir
     *  docs/finance-marche.md). Lui refuser la vue des reçus reviendrait à
     *  lui demander de croire sur parole le décompte de ce qu'on a pris dans
     *  sa poche.
     *
     *  La pièce reste comptable et reste hors de public/ : elle n'est servie
     *  que par ce contrôleur, borné au client résolu depuis le compte
     *  connecté — jamais depuis un identifiant d'URL. Une dépense qui n'est
     *  pas la sienne répond « introuvable », comme un dossier étranger.
     *
     *  Deux routes pour un même fichier, comme pour les devis et factures
     *  (app_admin_marche_justificatif / app_espace_client_justificatif) :
     *  chacune porte une règle d'accès, et une seule.
     * ─────────────────────────────────────────────────────────────────────
     */
    #[Route('/justificatifs/{id}', name: '_justificatif', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function justificatif(DepenseMarche $depense, StockageJustificatifs $stockage): Response
    {
        $this->exigerQueCeSoitLeSien($depense->getCommande()?->getClient()?->getId());

        $cheminRelatif = $depense->getJustificatif();

        if (null === $cheminRelatif || null === $chemin = $stockage->cheminAbsolu($cheminRelatif)) {
            throw $this->createNotFoundException('Aucun justificatif pour cette dépense.');
        }

        // Le type est redéterminé à la lecture, à partir du contenu réel : on
        // ne renvoie jamais un en-tête déduit d'une donnée stockée en base.
        $type = $stockage->typeMime($cheminRelatif);

        if (null === $type) {
            throw $this->createNotFoundException('Le justificatif n\'est plus un fichier image valide.');
        }

        $reponse = new BinaryFileResponse($chemin);
        $reponse->headers->set('Content-Type', $type);
        $reponse->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_INLINE,
            sprintf('recu-depense-%d.%s', $depense->getId(), pathinfo($chemin, \PATHINFO_EXTENSION)),
        );
        $reponse->headers->set('X-Content-Type-Options', 'nosniff');
        $reponse->setPrivate();
        $reponse->setMaxAge(0);

        return $reponse;
    }

    /**
     * Téléchargement d'un livrable de prestation.
     *
     * ─────────────────────────────────────────────────────────────────────
     *  POURQUOI CETTE ROUTE MANQUAIT
     *
     *  Une prestation se solde par des fichiers remis au client — un montage,
     *  une maquette, un dossier. L'espace client en annonçait le nombre
     *  (« 2 sur 3 remis ») sans permettre de les obtenir : le client voyait
     *  qu'on avait livré, et devait réclamer les pièces par un autre canal.
     *
     *  Le fichier vit hors de public/ et n'est servi que par ce contrôleur,
     *  borné au client résolu depuis le compte connecté. Un livrable **non
     *  encore remis** n'est pas téléchargeable : la date de livraison fait
     *  foi, pas la présence du fichier sur le disque — un montage déposé pour
     *  relecture interne n'est pas une pièce remise.
     * ─────────────────────────────────────────────────────────────────────
     */
    #[Route('/livrables/{id}', name: '_livrable', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function livrable(Livrable $livrable, StockageLivrables $stockage): Response
    {
        $this->exigerQueCeSoitLeSien($livrable->getPrestation()?->getClient()?->getId());

        $cheminRelatif = $livrable->getFichier();

        if (!$livrable->estLivre() || null === $cheminRelatif || null === $chemin = $stockage->cheminAbsolu($cheminRelatif)) {
            throw $this->createNotFoundException('Ce livrable ne vous a pas encore été remis.');
        }

        $type = $stockage->typeMime($cheminRelatif);

        if (null === $type) {
            throw $this->createNotFoundException('Le fichier n\'est plus d\'un format accepté.');
        }

        $reponse = new BinaryFileResponse($chemin);
        $reponse->headers->set('Content-Type', $type);
        $reponse->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            sprintf('livrable-%d.%s', $livrable->getId(), pathinfo($chemin, \PATHINFO_EXTENSION)),
        );
        $reponse->headers->set('X-Content-Type-Options', 'nosniff');
        $reponse->setPrivate();
        $reponse->setMaxAge(0);

        return $reponse;
    }

    /**
     * Le dossier appartient-il bien au compte connecté ?
     *
     * Un identifiant deviné ne doit rien ouvrir. Le message est le même que
     * pour un dossier inexistant : distinguer les deux permettrait de sonder
     * l'existence des dossiers d'autrui.
     */
    private function exigerQueCeSoitLeSien(?int $proprietaire): void
    {
        $client = $this->clients->findOneByUser($this->getUser());

        if (null === $client || null === $proprietaire || $proprietaire !== $client->getId()) {
            throw $this->createNotFoundException('Dossier introuvable.');
        }
    }
}
