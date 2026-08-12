<?php

namespace App\Enum;

/**
 * Canal par lequel un règlement parvient à l'agence.
 *
 * Les trois opérateurs de monnaie électronique du marché ivoirien côtoient
 * l'espèce, qui reste majoritaire au comptoir. La distinction n'est pas
 * cosmétique : un paiement mobile porte une référence de transaction
 * vérifiable, l'espèce n'en a pas — c'est ce qui fonde les règles de saisie.
 */
enum MoyenPaiement: string
{
    case ESPECES = 'especes';
    case WAVE = 'wave';
    case ORANGE_MONEY = 'orange_money';
    case MTN_MOMO = 'mtn_momo';

    public function libelle(): string
    {
        return match ($this) {
            self::ESPECES => 'Espèces',
            self::WAVE => 'Wave',
            self::ORANGE_MONEY => 'Orange Money',
            self::MTN_MOMO => 'MTN MoMo',
        };
    }

    /**
     * Paiement électronique : la transaction laisse une trace chez
     * l'opérateur, dont la référence doit être saisie pour être rapprochée.
     */
    public function estElectronique(): bool
    {
        return self::ESPECES !== $this;
    }

    /**
     * La référence de transaction est-elle exigée ?
     *
     * Oui pour la monnaie électronique : sans elle, le règlement ne peut être
     * rapproché du relevé de l'opérateur. Non pour l'espèce, qui n'en produit
     * aucune — le reçu papier en tient lieu.
     */
    public function exigeUneReference(): bool
    {
        return $this->estElectronique();
    }

    /**
     * Un encaissement en espèces est acquis dès sa saisie ; un paiement
     * électronique reste en attente tant que l'opérateur ne l'a pas confirmé.
     */
    public function statutInitial(): StatutPaiement
    {
        return $this->estElectronique() ? StatutPaiement::EN_ATTENTE : StatutPaiement::CONFIRME;
    }
}
