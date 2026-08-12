<?php

namespace App\Enum;

/**
 * Nature d'un document commercial.
 *
 * Les deux n'engagent pas de la même façon : un devis est une proposition, que
 * l'on peut refaire autant de fois qu'il le faut ; une facture constate une
 * créance et ne se réécrit pas. C'est cette différence qui commande la
 * numérotation — deux séries distinctes — et l'impossibilité de modifier une
 * facture émise.
 */
enum TypeDocument: string
{
    case DEVIS = 'devis';
    case FACTURE = 'facture';

    public function libelle(): string
    {
        return match ($this) {
            self::DEVIS => 'Devis',
            self::FACTURE => 'Facture',
        };
    }

    /**
     * Préfixe de la série de numérotation. Il doit rester stable dans le
     * temps : c'est lui qu'on lit sur les documents déjà émis.
     */
    public function prefixe(): string
    {
        return match ($this) {
            self::DEVIS => 'DV',
            self::FACTURE => 'FA',
        };
    }

    /**
     * Un document définitif ne se modifie plus. Une facture émise est une
     * pièce comptable : la corriger passe par un avoir, jamais par une
     * réécriture.
     */
    public function estDefinitif(): bool
    {
        return self::FACTURE === $this;
    }

    /**
     * Durée de validité par défaut, en jours. Un devis expire ; une facture,
     * elle, porte une échéance de règlement.
     */
    public function delaiEnJours(): int
    {
        return match ($this) {
            self::DEVIS => 30,
            self::FACTURE => 30,
        };
    }

    public function libelleDelai(): string
    {
        return match ($this) {
            self::DEVIS => 'Validité',
            self::FACTURE => 'Échéance de règlement',
        };
    }
}
