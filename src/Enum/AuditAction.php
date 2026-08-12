<?php

namespace App\Enum;

/**
 * Nature de l'opération enregistrée dans le journal d'audit.
 */
enum AuditAction: string
{
    case CREATION = 'creation';
    case MODIFICATION = 'modification';
    case SUPPRESSION = 'suppression';

    public function libelle(): string
    {
        return match ($this) {
            self::CREATION => 'Création',
            self::MODIFICATION => 'Modification',
            self::SUPPRESSION => 'Suppression',
        };
    }

    /**
     * Suffixe de classe CSS utilisé par les gabarits (badge coloré).
     */
    public function couleur(): string
    {
        return match ($this) {
            self::CREATION => 'creation',
            self::MODIFICATION => 'modification',
            self::SUPPRESSION => 'suppression',
        };
    }
}
