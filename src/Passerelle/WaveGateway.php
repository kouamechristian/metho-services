<?php

namespace App\Passerelle;

use App\Entity\Paiement;
use App\Enum\MoyenPaiement;
use App\Enum\StatutPaiement;
use App\Exception\SignatureWebhookInvalideException;
use App\Exception\TransactionPasserelleException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Passerelle Wave — API Checkout.
 *
 * Wave ouvre une « session de paiement » et rend une URL vers laquelle envoyer
 * le client ; celui-ci valide dans son application Wave, puis Wave notifie le
 * marchand.
 *
 * Notre `client_reference` est la référence interne du règlement : c'est elle
 * qui revient dans la notification et permet de la rattacher. La référence
 * Wave (`id` de session) est conservée de son côté pour le rapprochement.
 *
 * ⚠️ Le schéma de signature et le nom des champs sont ceux de l'API Checkout
 * telle que documentée par Wave ; ils sont **paramétrés**, pas figés (voir
 * docs/paiements.md, § « Ce qui doit être confirmé auprès de l'opérateur »).
 */
final class WaveGateway extends PasserelleHttp implements PaymentGatewayInterface
{
    /**
     * En-tête portant l'horodatage et le condensat, sur le modèle
     * « t=1735689600, v1=9f86d081… ».
     */
    public const EN_TETE_SIGNATURE = 'Wave-Signature';

    public function moyen(): MoyenPaiement
    {
        return MoyenPaiement::WAVE;
    }

    protected function nom(): string
    {
        return 'Wave';
    }

    public function initier(Paiement $paiement, string $telephone, string $urlRetour): InitiationPaiement
    {
        $this->configuration->exigerLInitiation($this->nom());

        $reference = ReferenceInterne::generer();

        $reponse = $this->appeler('POST', $this->configuration->url('/v1/checkout/sessions'), [
            'auth_bearer' => $this->configuration->cleApi,
            'json' => [
                'amount' => (string) $paiement->getMontant(),
                'currency' => 'XOF',
                'client_reference' => $reference,
                'success_url' => $urlRetour,
                'error_url' => $urlRetour,
            ],
        ]);

        $identifiant = $this->lire($reponse, ['id']);
        $url = $this->lire($reponse, ['wave_launch_url', 'launch_url']);

        if (null === $url) {
            throw new TransactionPasserelleException(
                'Wave n\'a pas renvoyé d\'URL de paiement : la session n\'a pas pu être ouverte.'
            );
        }

        $this->logger->info('Session Wave ouverte pour la référence {reference}.', ['reference' => $reference]);

        return new InitiationPaiement(
            referenceInterne: $reference,
            referenceOperateur: $identifiant,
            urlPaiement: $url,
        );
    }

    public function verifierSignature(Request $requete): void
    {
        $secret = $this->configuration->exigerUnSecretWebhook($this->nom());
        $enTete = $requete->headers->get(self::EN_TETE_SIGNATURE, '');

        if ('' === $enTete) {
            throw new SignatureWebhookInvalideException('En-tête Wave-Signature absent.');
        }

        // Le condensat porte sur « horodatage + corps brut », d'où la
        // signature horodatée : elle referme aussi la porte au rejeu.
        $this->signatures->verifierHorodatee($requete->getContent(), $enTete, $secret);
    }

    public function interpreter(Request $requete): EvenementPaiement
    {
        $charge = $this->charge($requete);

        $reference = $this->lire($charge, ['data.client_reference', 'client_reference']);

        if (null === $reference) {
            throw new TransactionPasserelleException(
                'Notification Wave sans client_reference : impossible de la rattacher à un règlement.'
            );
        }

        $statutBrut = $this->lire($charge, ['data.payment_status', 'payment_status', 'type']);

        return new EvenementPaiement(
            referenceInterne: $reference,
            statut: $this->traduire($statutBrut),
            referenceOperateur: $this->lire($charge, ['data.id', 'id']),
            montant: $this->lireMontant($charge, ['data.amount', 'amount']),
            codeEchec: $this->lire($charge, ['data.last_payment_error.message', 'error.message']),
            statutBrut: $statutBrut,
        );
    }

    public function verifierStatut(Paiement $paiement): EvenementPaiement
    {
        $this->configuration->exigerLInitiation($this->nom());

        $session = $paiement->getReferenceTransaction();

        if (null === $session) {
            throw new TransactionPasserelleException(
                'Ce règlement ne porte aucune référence de session Wave : son statut ne peut pas être interrogé.'
            );
        }

        $reponse = $this->appeler(
            'GET',
            $this->configuration->url('/v1/checkout/sessions/'.rawurlencode($session)),
            ['auth_bearer' => $this->configuration->cleApi],
        );

        $statutBrut = $this->lire($reponse, ['payment_status']);

        return new EvenementPaiement(
            referenceInterne: $this->lire($reponse, ['client_reference']) ?? (string) $paiement->getReferenceInterne(),
            statut: $this->traduire($statutBrut),
            referenceOperateur: $this->lire($reponse, ['id']) ?? $session,
            montant: $this->lireMontant($reponse, ['amount']),
            statutBrut: $statutBrut,
        );
    }

    /**
     * Vocabulaire de Wave ramené à celui de l'application.
     *
     * Tout statut inconnu est traité comme « en cours » et non comme un
     * échec : un libellé que nous ne connaissons pas encore ne doit jamais
     * faire échouer un paiement qui a peut-être abouti.
     */
    private function traduire(?string $statut): StatutPaiement
    {
        return match (strtolower((string) $statut)) {
            'succeeded', 'success', 'complete', 'completed',
            'checkout.session.completed' => StatutPaiement::CONFIRME,
            'failed', 'cancelled', 'canceled', 'expired',
            'checkout.session.payment_failed' => StatutPaiement::ECHOUE,
            default => StatutPaiement::EN_ATTENTE,
        };
    }
}
