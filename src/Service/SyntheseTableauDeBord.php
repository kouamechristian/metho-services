<?php

namespace App\Service;

use App\Entity\Periode;
use App\Enum\Pole;

/**
 * Photographie de l'activité de l'agence sur une période.
 *
 * Le chiffre d'affaires consolidé n'additionne que des revenus : frais de
 * service pour le pôle Marché, tarifs pour les deux autres. Les sommes
 * détenues pour le compte des clients — budgets confiés, cautions — sont
 * publiées à part, dans `fondsClients`, et **aucune méthode ne les
 * additionne** au chiffre d'affaires. C'est la règle du pôle Marché
 * (voir docs/finance-marche.md), tenue jusqu'au tableau de bord.
 *
 * Objet immuable, produit exclusivement par TableauDeBord.
 */
final class SyntheseTableauDeBord
{
    /**
     * @param array<string, IndicateursPole> $poles       valeur du pôle => indicateurs
     * @param list<ActiviteAgent>            $collecteurs
     * @param list<ActiviteAgent>            $chauffeurs
     * @param list<array{libelle: string, valeurs: array<string, int>, total: int}> $evolution
     *                                                    une entrée par mois de la période
     */
    public function __construct(
        public readonly Periode $periode,
        public readonly array $poles,
        public readonly OccupationParc $parc,
        public readonly array $collecteurs = [],
        public readonly array $chauffeurs = [],
        public readonly array $evolution = [],
    ) {
    }

    /**
     * Chiffre d'affaires consolidé : la somme des revenus des trois pôles, et
     * rien d'autre.
     */
    public function chiffreAffaires(): int
    {
        return array_sum(array_map(
            static fn (IndicateursPole $p): int => $p->chiffreAffaires,
            $this->poles,
        ));
    }

    /**
     * Sommes détenues pour le compte des clients sur la période. Comptablement
     * un **passif** : cette somme leur est due. Publiée pour le suivi de
     * trésorerie, jamais mêlée au chiffre d'affaires.
     */
    public function fondsClients(): int
    {
        return array_sum(array_map(
            static fn (IndicateursPole $p): int => $p->fondsClients,
            $this->poles,
        ));
    }

    public function nombreDeDossiers(): int
    {
        return array_sum(array_map(
            static fn (IndicateursPole $p): int => $p->total,
            $this->poles,
        ));
    }

    public function pole(Pole $pole): ?IndicateursPole
    {
        return $this->poles[$pole->value] ?? null;
    }

    /**
     * Part de chaque pôle dans le chiffre d'affaires, en pourcentage entier.
     *
     * @return list<array{pole: Pole, montant: int, part: int}>
     */
    public function repartitionDuChiffreAffaires(): array
    {
        $total = $this->chiffreAffaires();
        $lignes = [];

        foreach ($this->poles as $indicateurs) {
            $lignes[] = [
                'pole' => $indicateurs->pole,
                'montant' => $indicateurs->chiffreAffaires,
                'part' => $total > 0 ? (int) round(100 * $indicateurs->chiffreAffaires / $total) : 0,
            ];
        }

        return $lignes;
    }

    /**
     * Plus haute valeur mensuelle, pour mettre les barres du graphique à
     * l'échelle. Un plancher à 1 évite la division par zéro sur une période
     * sans activité.
     */
    public function sommetDeLEvolution(): int
    {
        $sommet = 0;

        foreach ($this->evolution as $mois) {
            $sommet = max($sommet, $mois['total']);
        }

        return max(1, $sommet);
    }

    /**
     * @return list<ActiviteAgent>
     */
    public function agents(): array
    {
        return [...$this->collecteurs, ...$this->chauffeurs];
    }

    public function estVide(): bool
    {
        return 0 === $this->nombreDeDossiers();
    }
}
