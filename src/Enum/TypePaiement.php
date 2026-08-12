<?php

namespace App\Enum;

/**
 * Nature d'un règlement au regard du dossier qu'il solde.
 *
 * BUDGET_MARCHE tient une place à part : ce n'est pas un produit de l'agence
 * mais l'argent que le client confie pour ses achats. Il ne peut donc se
 * rattacher qu'à une commande du pôle Marché, et n'entre jamais dans le
 * chiffre d'affaires (voir docs/finance-marche.md).
 */
enum TypePaiement: string
{
    case ACOMPTE = 'acompte';
    case SOLDE = 'solde';
    case BUDGET_MARCHE = 'budget_marche';

    public function libelle(): string
    {
        return match ($this) {
            self::ACOMPTE => 'Acompte',
            self::SOLDE => 'Solde',
            self::BUDGET_MARCHE => 'Budget confié (Marché)',
        };
    }

    /**
     * Ce règlement porte-t-il de l'argent qui reste au client ?
     *
     * Le budget confié est détenu pour son compte : il revient sous forme
     * d'achats et de monnaie rendue. Le confondre avec un acompte gonflerait
     * le chiffre d'affaires de sommes qui ne nous appartiennent pas.
     */
    public function estFondsClient(): bool
    {
        return self::BUDGET_MARCHE === $this;
    }

    /**
     * Type réservé aux commandes du pôle Marché : une prestation ou une
     * location n'ont pas de budget confié.
     */
    public function estReserveAuMarche(): bool
    {
        return self::BUDGET_MARCHE === $this;
    }
}
