<?php

namespace App\Passerelle;

use App\Enum\StatutPaiement;

/**
 * Ce qu'une passerelle nous apprend d'une transaction, qu'elle l'ait poussé
 * par webhook ou répondu à une interrogation de statut.
 *
 * Les deux chemins produisent le même objet, à dessein : le traitement d'une
 * confirmation ne doit pas dépendre de la façon dont l'information est
 * arrivée. C'est ce qui permet de reprendre un webhook perdu par une simple
 * interrogation, sans code parallèle.
 *
 * L'événement porte le **statut déjà traduit** dans le vocabulaire de
 * l'application : chaque passerelle sait interpréter les libellés de son
 * opérateur, et personne d'autre n'a à les connaître.
 *
 * Objet-valeur immuable.
 */
final class EvenementPaiement
{
    public function __construct(
        /** Notre référence, telle que renvoyée par l'opérateur. */
        public readonly string $referenceInterne,

        public readonly StatutPaiement $statut,

        /** Référence de la transaction chez l'opérateur, si connue. */
        public readonly ?string $referenceOperateur = null,

        /**
         * Montant annoncé par l'opérateur, en FCFA. Confronté au montant
         * attendu avant toute confirmation : un écart signale une transaction
         * qui n'est pas celle qu'on croit.
         */
        public readonly ?int $montant = null,

        /** Code ou libellé d'échec renvoyé par l'opérateur. */
        public readonly ?string $codeEchec = null,

        /** Statut brut de l'opérateur, conservé pour le diagnostic. */
        public readonly ?string $statutBrut = null,
    ) {
    }

    public function estConfirmation(): bool
    {
        return StatutPaiement::CONFIRME === $this->statut;
    }

    public function estEchec(): bool
    {
        return StatutPaiement::ECHOUE === $this->statut;
    }

    /**
     * L'opérateur n'a pas encore tranché : la transaction reste en cours. Un
     * tel événement ne fait rien avancer, il ne doit surtout pas être pris
     * pour un échec.
     */
    public function estEnCours(): bool
    {
        return StatutPaiement::EN_ATTENTE === $this->statut;
    }
}
