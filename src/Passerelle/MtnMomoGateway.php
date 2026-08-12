<?php

namespace App\Passerelle;

use App\Entity\Paiement;
use App\Enum\MoyenPaiement;
use App\Enum\StatutPaiement;
use App\Exception\SignatureWebhookInvalideException;
use App\Exception\TransactionPasserelleException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Passerelle MTN MoMo — API Collection.
 *
 * MTN fonctionne autrement que Wave et Orange : il n'y a pas d'URL de
 * paiement. Le marchand émet une demande de paiement (`requesttopay`), le
 * client la valide **sur son téléphone**, puis MTN appelle l'URL de callback.
 *
 * Deux particularités commandent l'implémentation :
 *
 *  • **la référence interne doit être un UUID.** MTN l'exige dans l'en-tête
 *    `X-Reference-Id`, et c'est elle qui sert ensuite à interroger le statut.
 *    ReferenceInterne::generer() produit un UUID v4 pour cette raison.
 *
 *  • **le callback n'est qu'un déclencheur.** MTN ne le signe pas de façon
 *    normalisée : l'application le traite donc comme un simple signal et va
 *    toujours lire l'état réel auprès de l'API — d'où
 *    exigeUneConfirmationParStatut() qui rend vrai. Si votre contrat prévoit
 *    un secret partagé, la signature est vérifiée **en plus**, jamais à la
 *    place.
 *
 * L'authentification MTN se fait en deux temps : un jeton porteur, obtenu par
 * authentification basique (`userId` / clé d'API), accompagne chaque appel
 * avec la clé d'abonnement.
 */
final class MtnMomoGateway extends PasserelleHttp implements PaymentGatewayInterface
{
    public const EN_TETE_SIGNATURE = 'X-Momo-Signature';

    /** Le jeton MTN vit une heure ; on le renouvelle avec de la marge. */
    private const DUREE_JETON_SECONDES = 3000;

    private ?string $jeton = null;

    private int $jetonExpireA = 0;

    public function moyen(): MoyenPaiement
    {
        return MoyenPaiement::MTN_MOMO;
    }

    protected function nom(): string
    {
        return 'MTN MoMo';
    }

    /**
     * Le callback MTN ne fait pas foi : l'état réel est toujours relu auprès
     * de l'API avant d'écrire quoi que ce soit.
     */
    public function exigeUneConfirmationParStatut(): bool
    {
        return true;
    }

    public function initier(Paiement $paiement, string $telephone, string $urlRetour): InitiationPaiement
    {
        $this->configuration->exigerLInitiation($this->nom());

        // MTN impose un UUID : c'est à la fois l'identifiant de la demande et
        // la clé d'interrogation du statut.
        $reference = ReferenceInterne::generer();

        $this->appeler('POST', $this->configuration->url('/collection/v1_0/requesttopay'), [
            'auth_bearer' => $this->jeton(),
            'headers' => [
                'X-Reference-Id' => $reference,
                'X-Target-Environment' => $this->configuration->environnement,
                'X-Callback-Url' => $urlRetour,
                'Ocp-Apim-Subscription-Key' => $this->configuration->cleAbonnement,
            ],
            'json' => [
                'amount' => (string) $paiement->getMontant(),
                'currency' => 'XOF',
                'externalId' => $reference,
                'payer' => [
                    'partyIdType' => 'MSISDN',
                    'partyId' => $this->normaliserTelephone($telephone),
                ],
                'payerMessage' => 'Metho Services',
                'payeeNote' => 'Règlement '.$reference,
            ],
        ]);

        $this->logger->info('Demande MTN MoMo émise pour la référence {reference}.', [
            'reference' => $reference,
        ]);

        // Pas d'URL de paiement : le client valide sur son téléphone.
        return new InitiationPaiement(
            referenceInterne: $reference,
            referenceOperateur: $reference,
        );
    }

    public function verifierSignature(Request $requete): void
    {
        $signature = $requete->headers->get(self::EN_TETE_SIGNATURE, '');

        // Aucun secret configuré et aucune signature reçue : le callback est
        // accepté comme simple déclencheur, puisque rien n'en sera cru sans
        // interrogation de l'API (voir exigeUneConfirmationParStatut()).
        if (!$this->configuration->permetLaVerificationDeSignature() && '' === $signature) {
            $this->logger->notice('Callback MTN MoMo non signé : il ne servira que de déclencheur.');

            return;
        }

        // Dès qu'un secret existe, la signature devient obligatoire : on ne
        // retombe jamais silencieusement sur le mode non signé.
        $secret = $this->configuration->exigerUnSecretWebhook($this->nom());

        if ('' === $signature) {
            throw new SignatureWebhookInvalideException(sprintf(
                'En-tête %s absent alors qu\'un secret est configuré.',
                self::EN_TETE_SIGNATURE,
            ));
        }

        $this->signatures->verifier($requete->getContent(), $signature, $secret);
    }

    public function interpreter(Request $requete): EvenementPaiement
    {
        $charge = $this->charge($requete);

        $reference = $this->lire($charge, ['externalId', 'referenceId', 'financialTransactionId']);

        if (null === $reference) {
            throw new TransactionPasserelleException(
                'Callback MTN MoMo sans externalId : impossible de le rattacher à un règlement.'
            );
        }

        $statutBrut = $this->lire($charge, ['status']);

        return new EvenementPaiement(
            referenceInterne: $reference,
            statut: $this->traduire($statutBrut),
            referenceOperateur: $this->lire($charge, ['financialTransactionId']) ?? $reference,
            montant: $this->lireMontant($charge, ['amount']),
            codeEchec: $this->lire($charge, ['reason', 'reason.code']),
            statutBrut: $statutBrut,
        );
    }

    public function verifierStatut(Paiement $paiement): EvenementPaiement
    {
        $this->configuration->exigerLInitiation($this->nom());

        $reference = $paiement->getReferenceInterne();

        if (null === $reference) {
            throw new TransactionPasserelleException(
                'Ce règlement ne porte aucune référence MTN : son statut ne peut pas être interrogé.'
            );
        }

        $reponse = $this->appeler(
            'GET',
            $this->configuration->url('/collection/v1_0/requesttopay/'.rawurlencode($reference)),
            [
                'auth_bearer' => $this->jeton(),
                'headers' => [
                    'X-Target-Environment' => $this->configuration->environnement,
                    'Ocp-Apim-Subscription-Key' => $this->configuration->cleAbonnement,
                ],
            ],
        );

        $statutBrut = $this->lire($reponse, ['status']);

        return new EvenementPaiement(
            referenceInterne: $this->lire($reponse, ['externalId']) ?? $reference,
            statut: $this->traduire($statutBrut),
            referenceOperateur: $this->lire($reponse, ['financialTransactionId']) ?? $reference,
            montant: $this->lireMontant($reponse, ['amount']),
            codeEchec: $this->lire($reponse, ['reason', 'reason.code']),
            statutBrut: $statutBrut,
        );
    }

    /**
     * Jeton porteur, mis en cache le temps de sa validité : MTN facture et
     * limite ces appels, il serait absurde d'en demander un par transaction.
     */
    private function jeton(): string
    {
        if (null !== $this->jeton && time() < $this->jetonExpireA) {
            return $this->jeton;
        }

        $reponse = $this->appeler('POST', $this->configuration->url('/collection/token/'), [
            'auth_basic' => [$this->configuration->identifiantMarchand, $this->configuration->cleApi],
            'headers' => ['Ocp-Apim-Subscription-Key' => $this->configuration->cleAbonnement],
        ]);

        $jeton = $this->lire($reponse, ['access_token']);

        if (null === $jeton) {
            throw new TransactionPasserelleException('MTN MoMo n\'a pas délivré de jeton d\'accès.');
        }

        $duree = (int) ($this->lire($reponse, ['expires_in']) ?? self::DUREE_JETON_SECONDES);
        $this->jeton = $jeton;
        // Renouvellement anticipé : un jeton qui expire pendant l'appel ferait
        // échouer une transaction pour rien.
        $this->jetonExpireA = time() + max(60, $duree - 60);

        return $jeton;
    }

    /**
     * MTN attend un MSISDN sans « + » ni séparateur.
     */
    private function normaliserTelephone(string $telephone): string
    {
        return ltrim((string) preg_replace('/[^0-9]/', '', $telephone), '0');
    }

    /**
     * Vocabulaire de MTN ramené à celui de l'application. PENDING est le
     * statut normal tant que le client n'a pas saisi son code.
     */
    private function traduire(?string $statut): StatutPaiement
    {
        return match (strtoupper((string) $statut)) {
            'SUCCESSFUL', 'SUCCEEDED', 'SUCCESS' => StatutPaiement::CONFIRME,
            'FAILED', 'REJECTED', 'TIMEOUT', 'EXPIRED' => StatutPaiement::ECHOUE,
            default => StatutPaiement::EN_ATTENTE,
        };
    }
}
