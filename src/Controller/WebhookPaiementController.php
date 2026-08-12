<?php

namespace App\Controller;

use App\Exception\PasserelleNonConfigureeException;
use App\Exception\SignatureWebhookInvalideException;
use App\Exception\TransactionPasserelleException;
use App\Passerelle\Passerelles;
use App\Service\RecepteurWebhookPaiement;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Point d'entrée des notifications de paiement des opérateurs.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  UN ENDPOINT PUBLIC, ET CE QUE CELA IMPOSE
 *
 *  Les opérateurs appellent depuis leurs propres serveurs : ni session, ni
 *  jeton, ni jeton CSRF. L'URL est donc ouverte, et c'est **la signature qui
 *  tient lieu d'authentification** — il n'y en a pas d'autre. Une requête dont
 *  la signature ne se vérifie pas n'est pas traitée, pas journalisée comme un
 *  paiement, pas comptée : elle est refusée.
 *
 *  Le code de retour est le second point sensible. Un opérateur retransmet sa
 *  notification tant qu'il ne reçoit pas de 2xx. On acquitte donc **tout ce
 *  qui a été compris**, y compris une référence inconnue ou un règlement déjà
 *  résolu : retransmettre n'y changerait rien. Seule une panne de notre côté
 *  laisse remonter une erreur, pour que l'opérateur réessaie.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * L'accès anonyme est déclaré dans config/packages/security.yaml
 * (`^/webhooks` en PUBLIC_ACCESS).
 */
#[Route('/webhooks/paiement')]
class WebhookPaiementController extends AbstractController
{
    public function __construct(
        private readonly Passerelles $passerelles,
        private readonly RecepteurWebhookPaiement $recepteur,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Le segment désigne l'opérateur : /webhooks/paiement/wave,
     * /webhooks/paiement/orange-money, /webhooks/paiement/mtn-momo.
     *
     * Une URL par opérateur plutôt qu'une seule : chacun a sa signature et son
     * vocabulaire, et deviner l'émetteur d'après la charge utile serait à la
     * fois fragile et dangereux.
     */
    #[Route(
        '/{operateur}',
        name: 'app_webhook_paiement',
        requirements: ['operateur' => '[a-z_-]+'],
        methods: ['POST'],
    )]
    public function recevoir(string $operateur, Request $requete): Response
    {
        try {
            $passerelle = $this->passerelles->parSegment($operateur);
        } catch (PasserelleNonConfigureeException) {
            // Ni 500 ni détail : rien à apprendre à qui sonde l'URL.
            $this->logger->warning('Notification reçue pour un opérateur inconnu : {operateur}.', [
                'operateur' => $operateur,
            ]);

            return new JsonResponse(['statut' => 'refuse'], Response::HTTP_NOT_FOUND);
        }

        try {
            $resultat = $this->recepteur->traiter($passerelle, $requete);
        } catch (SignatureWebhookInvalideException $refus) {
            // Le motif exact reste dans le journal : le détailler dans la
            // réponse aiderait qui cherche à forger une signature.
            $this->logger->warning('Notification {operateur} refusée : {motif}', [
                'operateur' => $operateur,
                'motif' => $refus->getMessage(),
                'ip' => $requete->getClientIp(),
            ]);

            return new JsonResponse(['statut' => 'signature_invalide'], Response::HTTP_UNAUTHORIZED);
        } catch (PasserelleNonConfigureeException $absente) {
            // Secret de webhook manquant : c'est notre déploiement qui est en
            // faute. On refuse la notification plutôt que de l'accepter sans
            // la vérifier, et on le fait savoir.
            $this->logger->critical('Notification {operateur} impossible à vérifier : {motif}', [
                'operateur' => $operateur,
                'motif' => $absente->getMessage(),
            ]);

            return new JsonResponse(['statut' => 'non_configure'], Response::HTTP_SERVICE_UNAVAILABLE);
        } catch (TransactionPasserelleException $illisible) {
            // Charge utile inexploitable : la retransmettre ne servirait à
            // rien, on acquitte en 400.
            $this->logger->error('Notification {operateur} inexploitable : {motif}', [
                'operateur' => $operateur,
                'motif' => $illisible->getMessage(),
            ]);

            return new JsonResponse(['statut' => 'charge_invalide'], Response::HTTP_BAD_REQUEST);
        }

        if ($resultat->estAnormal()) {
            $this->logger->warning('Notification {operateur} : {resultat}.', [
                'operateur' => $operateur,
                'resultat' => $resultat->libelle(),
            ]);
        }

        // Acquittement : la notification a été comprise, l'opérateur peut
        // cesser de la retransmettre.
        return new JsonResponse(['statut' => $resultat->value], Response::HTTP_OK);
    }
}
