<?php

namespace App\Passerelle;

/**
 * Ce que l'opérateur répond lorsqu'on lui demande d'ouvrir une transaction.
 *
 * Trois informations en sortent, et elles ont chacune leur usage :
 *
 *  • la **référence interne** est la nôtre. C'est elle que nous envoyons à
 *    l'opérateur et qu'il nous renverra dans son webhook : sans elle, une
 *    notification serait impossible à rattacher au bon règlement.
 *  • la **référence opérateur** est la sienne, à porter sur le reçu et à
 *    rapprocher de son relevé.
 *  • l'**URL de paiement** est celle vers laquelle envoyer le client pour
 *    qu'il valide. Certains opérateurs poussent au contraire une demande sur
 *    le téléphone du client : l'URL est alors absente, et c'est normal.
 *
 * Objet-valeur immuable.
 */
final class InitiationPaiement
{
    public function __construct(
        public readonly string $referenceInterne,
        public readonly ?string $referenceOperateur = null,
        public readonly ?string $urlPaiement = null,
    ) {
    }

    /**
     * Le client doit-il être redirigé vers une page de l'opérateur ?
     */
    public function exigeUneRedirection(): bool
    {
        return null !== $this->urlPaiement && '' !== $this->urlPaiement;
    }
}
