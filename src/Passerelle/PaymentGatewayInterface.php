<?php

namespace App\Passerelle;

use App\Entity\Paiement;
use App\Enum\MoyenPaiement;
use App\Exception\PasserelleNonConfigureeException;
use App\Exception\SignatureWebhookInvalideException;
use App\Exception\TransactionPasserelleException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Contrat commun aux passerelles de paiement mobile.
 *
 * Les trois opérateurs ivoiriens — Wave, Orange Money, MTN MoMo — n'ont ni la
 * même API, ni le même vocabulaire de statuts, ni la même façon de signer
 * leurs notifications. Cette interface est la frontière derrière laquelle ces
 * différences restent enfermées : le reste de l'application ne connaît que
 * `Paiement`, `InitiationPaiement` et `EvenementPaiement`.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  LE CYCLE D'UNE TRANSACTION
 *
 *    initier()          → la transaction est ouverte chez l'opérateur, le
 *                         paiement passe EN_ATTENTE et porte désormais une
 *                         référence interne.
 *    (le client paie)
 *    verifierSignature() → la notification reçue vient bien de l'opérateur.
 *    interpreter()      → elle est traduite en EvenementPaiement.
 *    verifierStatut()   → l'opérateur est interrogé directement. C'est le
 *                         recours quand un webhook se perd, et la source de
 *                         vérité quand le doute subsiste.
 *
 *  Un webhook n'est jamais qu'une **annonce**. Il est signé, donc digne de
 *  foi, mais il peut arriver deux fois, dans le désordre, ou jamais.
 *  L'idempotence du traitement et la possibilité d'interroger l'opérateur
 *  sont ce qui rend l'ensemble fiable — pas la confiance dans la notification.
 * ─────────────────────────────────────────────────────────────────────────
 */
interface PaymentGatewayInterface
{
    /**
     * Moyen de paiement couvert par cette passerelle. C'est la clé qui permet
     * au registre App\Passerelle\Passerelles de choisir la bonne.
     */
    public function moyen(): MoyenPaiement;

    /**
     * La passerelle dispose-t-elle de ses clés ? Une passerelle non
     * configurée est visible dans le back office mais refuse d'initier.
     */
    public function estConfiguree(): bool;

    /**
     * Faut-il confirmer toute notification en interrogeant l'opérateur avant
     * d'écrire quoi que ce soit ?
     *
     * Vrai pour les opérateurs dont la notification n'est pas signée de façon
     * exploitable, ou dont la documentation présente le callback comme un
     * simple déclencheur — MTN MoMo aujourd'hui. La notification sert alors à
     * savoir *quand* regarder, jamais *quoi* écrire.
     */
    public function exigeUneConfirmationParStatut(): bool;

    /**
     * Ouvre une transaction chez l'opérateur.
     *
     * Le paiement reçoit sa référence interne ici : c'est elle qui permettra
     * de rattacher la notification à venir. La méthode ne modifie pas le
     * paiement — elle rend ce qu'il faut y écrire, l'écriture relevant de
     * App\Service\InitiateurPaiement.
     *
     * @param string $telephone Numéro du payeur, au format international
     * @param string $urlRetour Où renvoyer le client après paiement
     *
     * @throws PasserelleNonConfigureeException si les clés manquent
     * @throws TransactionPasserelleException   si l'opérateur refuse la demande
     */
    public function initier(Paiement $paiement, string $telephone, string $urlRetour): InitiationPaiement;

    /**
     * Authentifie une notification entrante.
     *
     * Ne rend rien : soit la signature est valide, soit une exception est
     * levée. Un booléen inviterait à écrire `if (!$verifie)` et à oublier un
     * cas ; ici, l'appelant ne peut pas continuer par mégarde.
     *
     * @throws SignatureWebhookInvalideException signature absente, mal formée,
     *                                           erronée ou périmée
     * @throws PasserelleNonConfigureeException  si aucun secret n'est configuré
     */
    public function verifierSignature(Request $requete): void;

    /**
     * Traduit une notification authentifiée dans le vocabulaire de
     * l'application.
     *
     * @throws TransactionPasserelleException si la charge utile est
     *                                        inexploitable
     */
    public function interpreter(Request $requete): EvenementPaiement;

    /**
     * Interroge l'opérateur sur l'état réel d'une transaction.
     *
     * Recours lorsqu'un webhook manque, et arbitre en cas de doute : c'est la
     * seule source d'information que personne ne peut nous pousser.
     *
     * @throws PasserelleNonConfigureeException
     * @throws TransactionPasserelleException
     */
    public function verifierStatut(Paiement $paiement): EvenementPaiement;
}
