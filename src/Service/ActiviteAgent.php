<?php

namespace App\Service;

use App\Entity\Agent;
use App\Enum\TypeAgent;

/**
 * Activité d'un agent de terrain sur une période.
 *
 * Deux métiers, deux façons de compter : un collecteur se mesure aux courses
 * qu'il mène et au budget qu'il manie, un chauffeur aux locations qu'il conduit
 * et aux journées passées au volant. La structure porte les deux, chacune
 * n'étant renseignée que pour le métier concerné.
 *
 * Ce sont des indicateurs de **charge de travail**, pas de rendement : ils
 * disent qui est sollicité et qui ne l'est pas, ce dont l'encadrement a besoin
 * pour répartir. En tirer une évaluation individuelle serait un détournement —
 * le nombre de courses dépend d'abord de ce qu'on affecte à chacun.
 *
 * Objet immuable, produit exclusivement par TableauDeBord.
 */
final class ActiviteAgent
{
    public function __construct(
        public readonly Agent $agent,
        public readonly TypeAgent $type,
        /** Dossiers affectés sur la période, tous statuts confondus. */
        public readonly int $affectes = 0,
        /** Dossiers menés à leur terme : commande livrée, location rendue. */
        public readonly int $termines = 0,
        /** Dossiers encore ouverts à la fin de la période. */
        public readonly int $enCours = 0,
        /** Budget client manié — collecteurs seulement. */
        public readonly int $budgetManie = 0,
        /** Journées de conduite — chauffeurs seulement. */
        public readonly int $joursDeConduite = 0,
    ) {
    }

    public function nomComplet(): string
    {
        return $this->agent->getNomComplet();
    }

    public function estDisponible(): bool
    {
        return $this->agent->estAffectable();
    }

    /**
     * Part des dossiers affectés menés à leur terme, en pourcentage entier.
     * Cent pour cent quand rien n'a été affecté : il n'y a alors rien qui
     * traîne.
     */
    public function tauxAchevement(): int
    {
        return $this->affectes > 0 ? (int) round(100 * $this->termines / $this->affectes) : 100;
    }

    public function estInactif(): bool
    {
        return 0 === $this->affectes;
    }
}
