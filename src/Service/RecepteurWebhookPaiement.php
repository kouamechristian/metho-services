<?php

namespace App\Service;

use App\Entity\Paiement;
use App\Exception\SignatureWebhookInvalideException;
use App\Exception\TransactionPasserelleException;
use App\Passerelle\EvenementPaiement;
use App\Passerelle\PaymentGatewayInterface;
use App\Passerelle\ResultatWebhook;
use App\Repository\PaiementRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Traite une notification de paiement, de la signature à l'écriture.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  QUATRE GARDES, DANS CET ORDRE
 *
 *  1. **Signature.** Une notification non authentifiée n'est jamais traitée.
 *     C'est la seule protection d'un endpoint public : sans elle, n'importe
 *     qui déclarerait ses règlements confirmés.
 *
 *  2. **Idempotence.** Un opérateur retransmet volontiers la même
 *     notification. Un règlement déjà résolu n'est jamais rejoué — ni pour le
 *     confirmer deux fois, ni pour faire échouer un paiement déjà encaissé.
 *
 *  3. **Confirmation à la source.** Lorsque l'opérateur ne signe pas ses
 *     callbacks de façon exploitable — MTN aujourd'hui —, la notification ne
 *     sert que de signal : l'état réel est relu auprès de son API.
 *
 *  4. **Concordance du montant.** Un montant annoncé différent de celui
 *     attendu n'est pas une erreur d'arrondi : c'est une transaction qui n'est
 *     pas celle qu'on croit. Rien n'est écrit, et l'incident est journalisé.
 * ─────────────────────────────────────────────────────────────────────────
 */
final class RecepteurWebhookPaiement
{
    public function __construct(
        private readonly PaiementRepository $paiements,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @throws SignatureWebhookInvalideException si la notification n'est pas authentique
     * @throws TransactionPasserelleException    si la charge utile est inexploitable
     */
    public function traiter(PaymentGatewayInterface $passerelle, Request $requete): ResultatWebhook
    {
        // 1. Authentification. Aucune exception n'est rattrapée ici : une
        // notification non signée ne doit pas être « traitée quand même ».
        $passerelle->verifierSignature($requete);

        $evenement = $passerelle->interpreter($requete);
        $paiement = $this->paiements->findOneBy(['referenceInterne' => $evenement->referenceInterne]);

        if (null === $paiement) {
            // Acquittée malgré tout : une référence inconnue le restera, et
            // l'opérateur retransmettrait sans fin.
            $this->logger->warning('Notification {moyen} pour une référence inconnue : {reference}.', [
                'moyen' => $passerelle->moyen()->value,
                'reference' => $evenement->referenceInterne,
            ]);

            return ResultatWebhook::INCONNU;
        }

        // 2. Idempotence.
        if ($paiement->estResolu()) {
            $this->logger->info('Notification {moyen} déjà appliquée au règlement {id}.', [
                'moyen' => $passerelle->moyen()->value,
                'id' => $paiement->getId(),
            ]);

            return ResultatWebhook::DEJA_TRAITE;
        }

        // 3. Pour les opérateurs dont le callback n'est qu'un déclencheur,
        // l'état réel vient de leur API, jamais de la charge utile reçue.
        if ($passerelle->exigeUneConfirmationParStatut()) {
            $evenement = $passerelle->verifierStatut($paiement);
        }

        return $this->appliquer($paiement, $evenement);
    }

    /**
     * Applique un événement à un règlement, d'où qu'il vienne — notification
     * ou interrogation de statut.
     *
     * Le traitement est idempotent : rappelé avec le même événement, il ne
     * produit aucune écriture supplémentaire.
     */
    public function appliquer(Paiement $paiement, EvenementPaiement $evenement): ResultatWebhook
    {
        if ($paiement->estResolu()) {
            return ResultatWebhook::DEJA_TRAITE;
        }

        // 4. Concordance du montant.
        if (null !== $evenement->montant && $evenement->montant !== $paiement->getMontant()) {
            $this->logger->alert(
                'Montant divergent sur le règlement {id} : {annonce} annoncés, {attendu} attendus.',
                [
                    'id' => $paiement->getId(),
                    'annonce' => $evenement->montant,
                    'attendu' => $paiement->getMontant(),
                ],
            );

            return ResultatWebhook::MONTANT_DIVERGENT;
        }

        if ($evenement->estEnCours()) {
            // L'opérateur n'a pas tranché : surtout ne rien écrire. Un statut
            // inconnu de nous atterrit ici, et c'est voulu — mieux vaut un
            // règlement qui reste en attente qu'un paiement abouti déclaré
            // échoué.
            return ResultatWebhook::EN_ATTENTE;
        }

        if (null !== $evenement->referenceOperateur) {
            $paiement->setReferenceTransaction($evenement->referenceOperateur);
        }

        if ($evenement->estConfirmation()) {
            $paiement->confirmer();
            $this->paiements->save($paiement);

            $this->logger->info('Règlement {id} confirmé par {moyen}.', [
                'id' => $paiement->getId(),
                'moyen' => $paiement->getMoyen()?->value,
            ]);

            return ResultatWebhook::CONFIRME;
        }

        $paiement->marquerEchoue($evenement->codeEchec ?? $evenement->statutBrut);
        $this->paiements->save($paiement);

        $this->logger->info('Règlement {id} échoué chez {moyen} : {motif}.', [
            'id' => $paiement->getId(),
            'moyen' => $paiement->getMoyen()?->value,
            'motif' => $paiement->getCodeEchec() ?? 'motif non précisé',
        ]);

        return ResultatWebhook::ECHOUE;
    }
}
