<?php

namespace App\Attribute;

/**
 * Marque une entité comme « sensible » : toute création, modification ou
 * suppression la concernant est journalisée par App\EventSubscriber\AuditSubscriber.
 *
 * Exemple :
 *
 *   #[Auditable(libelle: 'Paiement', champsMasques: ['numeroCarte'])]
 *   class Paiement { … }
 *
 * Aucune autre intervention n'est nécessaire : la journalisation est
 * automatique dès que l'attribut est posé.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Auditable
{
    /**
     * @param string       $libelle       Nom lisible de l'entité dans le journal.
     *                                    Par défaut, le nom court de la classe.
     * @param list<string> $champsIgnores Champs totalement exclus du journal
     *                                    (données volumineuses, techniques ou inutiles).
     * @param list<string> $champsMasques Champs dont la modification est journalisée
     *                                    mais dont la valeur est remplacée par des points.
     *                                    À utiliser pour tout secret : mot de passe,
     *                                    coordonnées bancaires, jeton…
     */
    public function __construct(
        public readonly string $libelle = '',
        public readonly array $champsIgnores = [],
        public readonly array $champsMasques = [],
    ) {
    }
}
