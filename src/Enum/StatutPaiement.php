<?php

namespace App\Enum;

/**
 * Sort d'un règlement.
 *
 * Un seul de ces statuts vaut encaissement : CONFIRME. C'est la règle
 * cardinale du suivi des règlements — un paiement en attente ne réduit pas le
 * solde d'un client, et un paiement échoué n'a jamais existé pour la caisse
 * (voir App\Service\SuiviReglements).
 */
enum StatutPaiement: string
{
    case EN_ATTENTE = 'en_attente';
    case CONFIRME = 'confirme';
    case ECHOUE = 'echoue';

    public function libelle(): string
    {
        return match ($this) {
            self::EN_ATTENTE => 'En attente',
            self::CONFIRME => 'Confirmé',
            self::ECHOUE => 'Échoué',
        };
    }

    /**
     * L'argent est-il réellement entré en caisse ? Seul un règlement confirmé
     * compte dans le total payé.
     */
    public function vautEncaissement(): bool
    {
        return self::CONFIRME === $this;
    }

    /**
     * Un statut définitif ne se rejoue pas : un règlement confirmé ou échoué
     * est clos. Corriger une erreur passe par un nouveau mouvement, jamais par
     * la réécriture du précédent.
     */
    public function estFinal(): bool
    {
        return self::EN_ATTENTE !== $this;
    }

    /**
     * Suffixe de classe CSS pour les badges du back office.
     */
    public function couleur(): string
    {
        return match ($this) {
            self::CONFIRME => 'creation',
            self::ECHOUE => 'suppression',
            self::EN_ATTENTE => 'modification',
        };
    }
}
