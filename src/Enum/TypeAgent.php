<?php

namespace App\Enum;

use App\Entity\User;

/**
 * Métier d'un agent de terrain.
 */
enum TypeAgent: string
{
    case COLLECTEUR = 'collecteur';
    case CHAUFFEUR = 'chauffeur';

    public function libelle(): string
    {
        return match ($this) {
            self::COLLECTEUR => 'Agent collecteur',
            self::CHAUFFEUR => 'Chauffeur',
        };
    }

    /**
     * Rôle que doit porter le compte User rattaché à un agent de ce type.
     * La cohérence est vérifiée par App\Entity\Agent.
     */
    public function roleAttendu(): string
    {
        return match ($this) {
            self::COLLECTEUR => User::ROLE_AGENT_COLLECTEUR,
            self::CHAUFFEUR => User::ROLE_CHAUFFEUR,
        };
    }
}
