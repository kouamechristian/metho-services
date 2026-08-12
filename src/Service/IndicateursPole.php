<?php

namespace App\Service;

use App\Enum\Pole;

/**
 * Indicateurs d'un pôle sur une période.
 *
 * La structure sépare volontairement **le nombre de dossiers** et **le chiffre
 * d'affaires** : ce sont deux grandeurs qui ne se déduisent pas l'une de
 * l'autre, et les confondre donnerait un « panier moyen » trompeur sur des
 * dossiers annulés ou en cours.
 *
 * `chiffreAffaires` ne retient que ce qui est **acquis ou engagé** : les
 * dossiers annulés en sont exclus, comme ceux qui n'ont pas dépassé le stade
 * de la proposition (devis non confirmé, demande non validée). Pour le pôle
 * Marché, il s'agit des seuls frais de service — jamais du budget confié.
 *
 * Objet immuable, produit exclusivement par TableauDeBord.
 */
final class IndicateursPole
{
    /**
     * @param array<string, int> $parStatut   valeur du statut => nombre de dossiers
     * @param array<string, string> $libelles valeur du statut => libellé lisible
     */
    public function __construct(
        public readonly Pole $pole,
        public readonly int $total,
        public readonly int $chiffreAffaires,
        public readonly int $engages,
        public readonly int $annules,
        public readonly array $parStatut = [],
        public readonly array $libelles = [],
        /**
         * Sommes encaissées pour le compte du client — budget confié du pôle
         * Marché, cautions du pôle Location. Publiées à part pour le suivi de
         * trésorerie, jamais additionnées au chiffre d'affaires.
         */
        public readonly int $fondsClients = 0,
    ) {
    }

    /**
     * Part des dossiers annulés, en pourcentage entier.
     */
    public function tauxAnnulation(): int
    {
        return $this->total > 0 ? (int) round(100 * $this->annules / $this->total) : 0;
    }

    /**
     * Revenu moyen par dossier effectivement engagé. Les annulés en sont
     * exclus : les compter écraserait la moyenne sans rien apprendre.
     */
    public function panierMoyen(): int
    {
        return $this->engages > 0 ? (int) round($this->chiffreAffaires / $this->engages) : 0;
    }

    /**
     * Répartition par statut, ordonnée du plus fréquent au plus rare, prête à
     * dessiner.
     *
     * @return list<array{statut: string, libelle: string, nombre: int, part: int}>
     */
    public function repartition(): array
    {
        $lignes = [];

        foreach ($this->parStatut as $statut => $nombre) {
            $lignes[] = [
                'statut' => $statut,
                'libelle' => $this->libelles[$statut] ?? $statut,
                'nombre' => $nombre,
                'part' => $this->total > 0 ? (int) round(100 * $nombre / $this->total) : 0,
            ];
        }

        usort($lignes, static fn (array $a, array $b): int => $b['nombre'] <=> $a['nombre']);

        return $lignes;
    }

    public function estVide(): bool
    {
        return 0 === $this->total;
    }
}
