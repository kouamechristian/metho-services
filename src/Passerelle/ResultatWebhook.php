<?php

namespace App\Passerelle;

/**
 * Issue du traitement d'une notification de paiement.
 *
 * Chaque cas dit s'il faut que l'opérateur **réessaie**. C'est la seule
 * question qui compte pour la réponse HTTP : une notification qu'on ne saura
 * jamais traiter — référence inconnue, règlement déjà résolu — doit être
 * acquittée, faute de quoi l'opérateur la retransmettra indéfiniment.
 */
enum ResultatWebhook: string
{
    /** Le règlement passe à confirmé. */
    case CONFIRME = 'confirme';

    /** L'opérateur annonce un échec. */
    case ECHOUE = 'echoue';

    /** L'opérateur n'a pas encore tranché : rien n'est écrit. */
    case EN_ATTENTE = 'en_attente';

    /** Notification déjà appliquée : le règlement était résolu. */
    case DEJA_TRAITE = 'deja_traite';

    /** Aucun règlement ne porte cette référence. */
    case INCONNU = 'inconnu';

    /** Le montant annoncé ne correspond pas à celui attendu : rien n'est écrit. */
    case MONTANT_DIVERGENT = 'montant_divergent';

    public function libelle(): string
    {
        return match ($this) {
            self::CONFIRME => 'Règlement confirmé',
            self::ECHOUE => 'Règlement échoué',
            self::EN_ATTENTE => 'Transaction toujours en cours',
            self::DEJA_TRAITE => 'Notification déjà traitée',
            self::INCONNU => 'Référence inconnue',
            self::MONTANT_DIVERGENT => 'Montant divergent',
        };
    }

    /**
     * L'écriture a-t-elle eu lieu ?
     */
    public function aModifieLeReglement(): bool
    {
        return self::CONFIRME === $this || self::ECHOUE === $this;
    }

    /**
     * Faut-il que l'opérateur retente sa notification ?
     *
     * Non dans tous les cas, y compris ceux où rien n'a été écrit : une
     * référence inconnue le restera, et un montant divergent relève d'une
     * intervention humaine, pas d'une retransmission. Seule une panne de notre
     * côté — qui se traduit par une exception, donc un code 500 — mérite un
     * nouvel essai.
     */
    public function exigeUneRetransmission(): bool
    {
        return false;
    }

    /**
     * Cas qui doivent réveiller quelqu'un : ils trahissent soit une erreur de
     * configuration, soit une tentative de fraude.
     */
    public function estAnormal(): bool
    {
        return self::INCONNU === $this || self::MONTANT_DIVERGENT === $this;
    }
}
