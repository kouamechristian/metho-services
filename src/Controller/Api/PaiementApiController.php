<?php

namespace App\Controller\Api;

use App\Api\AccesApi;
use App\Api\Vue;
use App\Entity\Paiement;
use App\Entity\Reglable;
use App\Enum\MoyenPaiement;
use App\Enum\TypePaiement;
use App\Exception\PasserelleNonConfigureeException;
use App\Exception\TransactionPasserelleException;
use App\Repository\CommandeMarcheRepository;
use App\Repository\PaiementRepository;
use App\Repository\PrestationRepository;
use App\Repository\ReservationRepository;
use App\Service\InitiateurPaiement;
use App\Service\RecepteurWebhookPaiement;
use App\Service\SuiviReglements;
use Nelmio\ApiDocBundle\Attribute\Security as DocSecurity;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Règlements : initiation d'un paiement mobile et suivi de son statut.
 *
 * L'API n'invente aucun montant et n'écrit aucun statut. Elle ouvre une
 * transaction chez l'opérateur par InitiateurPaiement, puis rend l'état que la
 * passerelle a constaté. **Seul un webhook signé — ou une interrogation de
 * l'opérateur — confirme un paiement** : un appel de l'application mobile
 * disant « c'est payé » ne serait qu'une déclaration.
 *
 * Voir docs/paiements.md pour la mécanique complète.
 */
#[Route('/api/paiements')]
#[OA\Tag(name: 'Paiements')]
#[DocSecurity(name: 'Bearer')]
class PaiementApiController extends ApiController
{
    public function __construct(
        private readonly AccesApi $acces,
        private readonly PaiementRepository $paiements,
        private readonly SuiviReglements $suivi,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Ouvre une transaction chez l'opérateur.
     *
     * La réponse porte l'URL de paiement lorsque l'opérateur en fournit une
     * (Wave, Orange Money) ; chez MTN, la demande part sur le téléphone du
     * client et il n'y a rien à ouvrir. Le règlement naît EN_ATTENTE et le
     * reste jusqu'à confirmation.
     */
    #[Route('/initier', name: 'api_paiement_initier', methods: ['POST'])]
    #[OA\Post(summary: 'Initier un paiement mobile')]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['pole', 'dossierId', 'montant', 'moyen', 'telephone'],
            properties: [
                new OA\Property(property: 'pole', type: 'string', enum: ['marche', 'prestation', 'location']),
                new OA\Property(property: 'dossierId', type: 'integer'),
                new OA\Property(property: 'montant', type: 'integer', description: 'En FCFA'),
                new OA\Property(property: 'moyen', type: 'string', enum: ['wave', 'orange_money', 'mtn_momo']),
                new OA\Property(property: 'type', type: 'string', enum: ['acompte', 'solde', 'budget_marche'], default: 'acompte'),
                new OA\Property(property: 'telephone', type: 'string', example: '+225 07 00 00 00 00'),
                new OA\Property(property: 'urlRetour', type: 'string', nullable: true),
            ],
        ),
    )]
    #[OA\Response(response: 201, description: 'Transaction ouverte : suivre urlPaiement si elle est présente')]
    #[OA\Response(response: 400, description: 'Dossier, moyen ou montant invalides')]
    #[OA\Response(response: 502, description: 'Opérateur injoignable ou refus de la passerelle')]
    #[OA\Response(response: 503, description: 'Passerelle non configurée sur cet environnement')]
    public function initier(
        Request $requete,
        InitiateurPaiement $initiateur,
        CommandeMarcheRepository $commandes,
        PrestationRepository $prestations,
        ReservationRepository $reservations,
    ): JsonResponse {
        $donnees = $this->charge($requete);

        $dossier = $this->resoudreDossier(
            (string) ($donnees['pole'] ?? ''),
            (int) ($donnees['dossierId'] ?? 0),
            $commandes,
            $prestations,
            $reservations,
        );

        if (null === $dossier) {
            return $this->erreur('Dossier inconnu.', JsonResponse::HTTP_BAD_REQUEST);
        }

        // Nul ne paie le dossier d'un autre.
        $this->acces->exigerLAccesAu($dossier);

        $moyen = MoyenPaiement::tryFrom((string) ($donnees['moyen'] ?? ''));

        if (null === $moyen || !$moyen->estElectronique()) {
            return $this->erreur(
                'Moyen de paiement inconnu, ou non réglable par l\'API : les espèces s\'encaissent au comptoir.',
                JsonResponse::HTTP_BAD_REQUEST,
            );
        }

        $montant = (int) ($donnees['montant'] ?? 0);

        if ($montant <= 0) {
            return $this->erreur('Le montant doit être supérieur à zéro.', JsonResponse::HTTP_BAD_REQUEST);
        }

        $type = TypePaiement::tryFrom((string) ($donnees['type'] ?? 'acompte')) ?? TypePaiement::ACOMPTE;

        try {
            $paiement = $initiateur->initier(
                $dossier,
                $montant,
                $moyen,
                $type,
                (string) ($donnees['telephone'] ?? ''),
                $this->urlDeRetour($requete, $donnees['urlRetour'] ?? null),
            );
        } catch (PasserelleNonConfigureeException $absente) {
            return $this->erreur($absente->getMessage(), JsonResponse::HTTP_SERVICE_UNAVAILABLE);
        } catch (TransactionPasserelleException $refus) {
            return $this->erreur($refus->getMessage(), JsonResponse::HTTP_BAD_GATEWAY);
        }

        return $this->json(
            ['paiement' => Vue::paiement($paiement, avecUrl: true)],
            JsonResponse::HTTP_CREATED,
        );
    }

    /**
     * État d'un règlement.
     *
     * Le paramètre `rafraichir` interroge l'opérateur au lieu de se fier à ce
     * que porte la base : c'est le recours quand une notification s'est
     * perdue. L'opération est idempotente.
     */
    #[Route('/{id}', name: 'api_paiement_statut', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[OA\Get(summary: 'Statut d\'un règlement')]
    #[OA\Parameter(
        name: 'rafraichir',
        in: 'query',
        description: "Interroge l'opérateur plutôt que de lire l'état enregistré",
        schema: new OA\Schema(type: 'boolean', default: false),
    )]
    #[OA\Response(response: 200, description: 'Règlement')]
    #[OA\Response(response: 403, description: 'Règlement introuvable ou hors périmètre')]
    #[OA\Response(response: 502, description: 'Opérateur injoignable')]
    public function statut(
        Paiement $paiement,
        Request $requete,
        InitiateurPaiement $initiateur,
        RecepteurWebhookPaiement $recepteur,
    ): JsonResponse {
        $dossier = $paiement->getReglable();

        if (null === $dossier) {
            return $this->erreur('Règlement orphelin.', JsonResponse::HTTP_NOT_FOUND);
        }

        $this->acces->exigerLAccesAu($dossier);

        if ($requete->query->getBoolean('rafraichir') && $paiement->passeParUnePasserelle()) {
            try {
                $initiateur->rafraichir($paiement, $recepteur);
            } catch (TransactionPasserelleException $panne) {
                return $this->erreur($panne->getMessage(), JsonResponse::HTTP_BAD_GATEWAY);
            } catch (PasserelleNonConfigureeException $absente) {
                return $this->erreur($absente->getMessage(), JsonResponse::HTTP_SERVICE_UNAVAILABLE);
            }
        }

        return $this->json(['paiement' => Vue::paiement($paiement)]);
    }

    /**
     * Règlements et solde d'un dossier.
     */
    #[Route('/dossier/{pole}/{id}', name: 'api_paiement_dossier', requirements: ['pole' => 'marche|prestation|location', 'id' => '\d+'], methods: ['GET'])]
    #[OA\Get(summary: 'Règlements et solde d\'un dossier')]
    #[OA\Response(response: 200, description: 'Solde et historique des règlements')]
    public function soldeDuDossier(
        string $pole,
        int $id,
        CommandeMarcheRepository $commandes,
        PrestationRepository $prestations,
        ReservationRepository $reservations,
    ): JsonResponse {
        $dossier = $this->resoudreDossier($pole, $id, $commandes, $prestations, $reservations);

        if (null === $dossier) {
            return $this->erreur('Dossier inconnu.', JsonResponse::HTTP_NOT_FOUND);
        }

        $this->acces->exigerLAccesAu($dossier);

        return $this->json([
            'bilan' => Vue::bilanReglement($this->suivi->bilan($dossier)),
            'reglements' => Vue::liste(
                $this->suivi->reglementsDe($dossier),
                static fn (Paiement $p): array => Vue::paiement($p),
            ),
        ]);
    }

    /**
     * URL vers laquelle l'opérateur renverra le payeur, ramenée au domaine de
     * l'application.
     *
     * ─────────────────────────────────────────────────────────────────────
     *  POURQUOI NE PAS REPRENDRE CE QU'ON NOUS DONNE
     *
     *  Cette adresse est transmise telle quelle à Wave ou Orange Money, qui y
     *  renvoient le client une fois le paiement fait. Reprise sans contrôle,
     *  elle transforme un parcours de paiement légitime en redirection
     *  ouverte : le client part payer chez son opérateur et atterrit sur une
     *  page choisie par un tiers, au moment précis où il s'attend à revenir
     *  chez nous. C'est le contexte idéal pour lui redemander ses
     *  identifiants.
     *
     *  Seules sont donc acceptées une adresse relative et une adresse absolue
     *  pointant sur notre propre hôte. Toute autre valeur est **ignorée** au
     *  profit du défaut, plutôt que refusée : une application mal réglée doit
     *  pouvoir encaisser, pas se bloquer.
     * ─────────────────────────────────────────────────────────────────────
     */
    private function urlDeRetour(Request $requete, mixed $demandee): string
    {
        $defaut = $this->generateUrl(
            'api_paiement_statut',
            ['id' => 0],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );

        if (!\is_string($demandee) || '' === $demandee) {
            return $defaut;
        }

        // Adresse relative : elle ne peut désigner que nous. « // » est exclu,
        // c'est une adresse protocole-relative, donc un autre hôte possible.
        if (str_starts_with($demandee, '/') && !str_starts_with($demandee, '//')) {
            return $requete->getSchemeAndHttpHost().$demandee;
        }

        $parties = parse_url($demandee);

        if (false === $parties || !isset($parties['host'], $parties['scheme'])) {
            return $defaut;
        }

        $memeHote = 0 === strcasecmp($parties['host'], $requete->getHost());
        $protocoleWeb = \in_array(strtolower($parties['scheme']), ['http', 'https'], true);

        if (!$memeHote || !$protocoleWeb) {
            $this->logger->warning('URL de retour écartée : {url} ne pointe pas sur {hote}.', [
                'url' => $demandee,
                'hote' => $requete->getHost(),
            ]);

            return $defaut;
        }

        return $demandee;
    }

    private function resoudreDossier(
        string $pole,
        int $id,
        CommandeMarcheRepository $commandes,
        PrestationRepository $prestations,
        ReservationRepository $reservations,
    ): ?Reglable {
        if ($id <= 0) {
            return null;
        }

        return match ($pole) {
            'marche' => $commandes->find($id),
            'prestation' => $prestations->find($id),
            'location' => $reservations->find($id),
            default => null,
        };
    }
}
