<?php

namespace App\Service;

use App\Entity\Paiement;
use App\Entity\Reglable;
use App\Enum\MoyenPaiement;
use App\Enum\TypePaiement;
use App\Exception\PasserelleNonConfigureeException;
use App\Exception\TransactionPasserelleException;
use App\Passerelle\Passerelles;
use App\Repository\PaiementRepository;
use Psr\Log\LoggerInterface;

/**
 * Ouvre une transaction chez un opérateur et en consigne la trace.
 *
 * L'ordre des opérations est le point important : la transaction est
 * **d'abord** ouverte chez l'opérateur, et le règlement n'est enregistré
 * qu'ensuite. Si l'opérateur refuse ou reste injoignable, rien n'est écrit —
 * il ne reste pas en base de règlement fantôme, éternellement en attente, dont
 * personne ne saurait jamais quoi faire.
 *
 * Le règlement créé est EN_ATTENTE et le reste : seule une notification de
 * l'opérateur, ou une interrogation de son API, peut le faire avancer (voir
 * App\Service\RecepteurWebhookPaiement).
 */
final class InitiateurPaiement
{
    public function __construct(
        private readonly Passerelles $passerelles,
        private readonly PaiementRepository $paiements,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param string $telephone Numéro du payeur, au format international
     * @param string $urlRetour Où renvoyer le client après paiement
     *
     * @throws PasserelleNonConfigureeException si l'opérateur n'a pas ses clés
     * @throws TransactionPasserelleException   si l'opérateur refuse la demande
     */
    public function initier(
        Reglable $dossier,
        int $montant,
        MoyenPaiement $moyen,
        TypePaiement $type,
        string $telephone,
        string $urlRetour,
    ): Paiement {
        if (!$moyen->estElectronique()) {
            throw new PasserelleNonConfigureeException(sprintf(
                'Un règlement en %s ne passe par aucune passerelle : il s\'enregistre directement.',
                $moyen->libelle(),
            ));
        }

        $passerelle = $this->passerelles->pour($moyen);

        if (!$passerelle->estConfiguree()) {
            throw new PasserelleNonConfigureeException(sprintf(
                'La passerelle %s n\'est pas configurée sur cet environnement.',
                $moyen->libelle(),
            ));
        }

        $paiement = new Paiement($dossier, $montant, $moyen, $type);

        // L'opérateur est appelé avant toute écriture : un refus ne doit
        // laisser aucune trace en base.
        $initiation = $passerelle->initier($paiement, $telephone, $urlRetour);

        $paiement->initierAupresDe(
            $initiation->referenceInterne,
            $initiation->referenceOperateur,
            $initiation->urlPaiement,
        );

        $this->paiements->save($paiement);

        $this->logger->info('Règlement {id} initié via {moyen} (référence {reference}).', [
            'id' => $paiement->getId(),
            'moyen' => $moyen->value,
            'reference' => $initiation->referenceInterne,
        ]);

        return $paiement;
    }

    /**
     * Interroge l'opérateur sur un règlement resté en attente et applique sa
     * réponse.
     *
     * C'est le recours lorsqu'une notification s'est perdue : le client a
     * payé, mais rien n'est arrivé. Le geste est sans risque — l'application
     * de l'événement est idempotente.
     *
     * @throws PasserelleNonConfigureeException
     * @throws TransactionPasserelleException
     */
    public function rafraichir(Paiement $paiement, RecepteurWebhookPaiement $recepteur): Paiement
    {
        $moyen = $paiement->getMoyen();

        if (null === $moyen || !$paiement->passeParUnePasserelle()) {
            throw new PasserelleNonConfigureeException(
                'Ce règlement ne passe par aucune passerelle : il n\'y a rien à interroger.'
            );
        }

        $evenement = $this->passerelles->pour($moyen)->verifierStatut($paiement);
        $recepteur->appliquer($paiement, $evenement);

        return $paiement;
    }
}
