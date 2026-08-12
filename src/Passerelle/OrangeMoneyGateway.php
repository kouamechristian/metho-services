<?php

namespace App\Passerelle;

use App\Entity\Paiement;
use App\Enum\MoyenPaiement;
use App\Enum\StatutPaiement;
use App\Exception\SignatureWebhookInvalideException;
use App\Exception\TransactionPasserelleException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Passerelle Orange Money — API Web Payment.
 *
 * Le marchand crée une commande (`order_id`, ici notre référence interne),
 * Orange rend une URL de paiement et un `pay_token` ; le client valide, puis
 * Orange notifie l'URL déclarée au contrat (`notif_url`).
 *
 * Le `pay_token` est indispensable pour interroger le statut : il est conservé
 * comme référence opérateur du règlement.
 *
 * ⚠️ Deux points relèvent du contrat marchand et doivent être confirmés (voir
 * docs/paiements.md) :
 *
 *  • **l'authentification.** L'implémentation envoie la clé configurée en
 *    jeton porteur. Si votre contrat impose un jeton OAuth2 obtenu auprès du
 *    point d'entrée `/oauth/v3/token`, c'est ici — et seulement ici — qu'il
 *    faut l'intercaler : rien d'autre dans l'application n'en dépend.
 *  • **la signature des notifications.** Le nom de l'en-tête est paramétré
 *    (EN_TETE_SIGNATURE) ; le condensat porte sur le corps brut.
 */
final class OrangeMoneyGateway extends PasserelleHttp implements PaymentGatewayInterface
{
    public const EN_TETE_SIGNATURE = 'X-Orange-Signature';

    public function moyen(): MoyenPaiement
    {
        return MoyenPaiement::ORANGE_MONEY;
    }

    protected function nom(): string
    {
        return 'Orange Money';
    }

    public function initier(Paiement $paiement, string $telephone, string $urlRetour): InitiationPaiement
    {
        $this->configuration->exigerLInitiation($this->nom());

        $reference = ReferenceInterne::generer();

        $reponse = $this->appeler('POST', $this->configuration->url('/webpayment'), [
            'auth_bearer' => $this->configuration->cleApi,
            'json' => [
                'merchant_key' => $this->configuration->identifiantMarchand,
                'currency' => 'OUV' === $this->configuration->environnement ? 'OUV' : 'XOF',
                'order_id' => $reference,
                'amount' => $paiement->getMontant(),
                'return_url' => $urlRetour,
                'cancel_url' => $urlRetour,
                'reference' => 'Metho Services',
            ],
        ]);

        $url = $this->lire($reponse, ['payment_url']);
        $jeton = $this->lire($reponse, ['pay_token']);

        if (null === $url || null === $jeton) {
            throw new TransactionPasserelleException(
                'Orange Money n\'a pas renvoyé d\'URL de paiement et de pay_token exploitables.'
            );
        }

        $this->logger->info('Commande Orange Money ouverte pour la référence {reference}.', [
            'reference' => $reference,
        ]);

        return new InitiationPaiement(
            referenceInterne: $reference,
            referenceOperateur: $jeton,
            urlPaiement: $url,
        );
    }

    public function verifierSignature(Request $requete): void
    {
        $secret = $this->configuration->exigerUnSecretWebhook($this->nom());
        $signature = $requete->headers->get(self::EN_TETE_SIGNATURE, '');

        if ('' === $signature) {
            throw new SignatureWebhookInvalideException(sprintf(
                'En-tête %s absent.',
                self::EN_TETE_SIGNATURE,
            ));
        }

        $this->signatures->verifier($requete->getContent(), $signature, $secret);
    }

    public function interpreter(Request $requete): EvenementPaiement
    {
        $charge = $this->charge($requete);

        $reference = $this->lire($charge, ['order_id', 'data.order_id']);

        if (null === $reference) {
            throw new TransactionPasserelleException(
                'Notification Orange Money sans order_id : impossible de la rattacher à un règlement.'
            );
        }

        $statutBrut = $this->lire($charge, ['status', 'data.status']);

        return new EvenementPaiement(
            referenceInterne: $reference,
            statut: $this->traduire($statutBrut),
            referenceOperateur: $this->lire($charge, ['txnid', 'pay_token', 'data.txnid']),
            montant: $this->lireMontant($charge, ['amount', 'data.amount']),
            codeEchec: $this->lire($charge, ['message', 'errorMessage']),
            statutBrut: $statutBrut,
        );
    }

    public function verifierStatut(Paiement $paiement): EvenementPaiement
    {
        $this->configuration->exigerLInitiation($this->nom());

        $jeton = $paiement->getReferenceTransaction();

        if (null === $jeton) {
            throw new TransactionPasserelleException(
                'Ce règlement ne porte aucun pay_token : son statut ne peut pas être interrogé.'
            );
        }

        $reponse = $this->appeler('POST', $this->configuration->url('/transactionstatus'), [
            'auth_bearer' => $this->configuration->cleApi,
            'json' => [
                'order_id' => $paiement->getReferenceInterne(),
                'amount' => $paiement->getMontant(),
                'pay_token' => $jeton,
            ],
        ]);

        $statutBrut = $this->lire($reponse, ['status']);

        return new EvenementPaiement(
            referenceInterne: $this->lire($reponse, ['order_id']) ?? (string) $paiement->getReferenceInterne(),
            statut: $this->traduire($statutBrut),
            referenceOperateur: $this->lire($reponse, ['txnid']) ?? $jeton,
            montant: $this->lireMontant($reponse, ['amount']),
            statutBrut: $statutBrut,
        );
    }

    /**
     * Vocabulaire d'Orange Money ramené à celui de l'application. Un statut
     * inconnu laisse la transaction en cours plutôt que de la déclarer échouée.
     */
    private function traduire(?string $statut): StatutPaiement
    {
        return match (strtoupper((string) $statut)) {
            'SUCCESS', 'SUCCESSFUL', 'COMPLETED' => StatutPaiement::CONFIRME,
            'FAILED', 'FAILURE', 'CANCELLED', 'CANCELED', 'EXPIRED', 'REJECTED' => StatutPaiement::ECHOUE,
            default => StatutPaiement::EN_ATTENTE,
        };
    }
}
