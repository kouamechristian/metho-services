<?php

namespace App\Service;

use App\Entity\Client;
use App\Entity\Reglable;

/**
 * Situation de règlement d'un client, tous pôles confondus.
 *
 * L'agrégat conserve le détail dossier par dossier : un solde global de
 * 150 000 FCFA ne dit pas s'il provient d'une commande impayée ou de trois
 * locations partiellement réglées, et c'est cette seconde information qui sert
 * à relancer.
 *
 * Objet immuable, produit exclusivement par SuiviReglements::bilanClient().
 */
final class BilanClient
{
    /**
     * @param array<int, array{dossier: Reglable, bilan: BilanReglement}> $dossiers
     *                                                                              Détail par dossier, dans l'ordre où ils ont été relevés
     */
    public function __construct(
        public readonly Client $client,
        public readonly BilanReglement $ensemble,
        public readonly array $dossiers = [],
    ) {
    }

    public function totalDu(): int
    {
        return $this->ensemble->totalDu;
    }

    public function totalPaye(): int
    {
        return $this->ensemble->totalPaye;
    }

    public function soldeRestant(): int
    {
        return $this->ensemble->soldeRestant();
    }

    public function estSolde(): bool
    {
        return $this->ensemble->estSolde();
    }

    public function nombreDeDossiers(): int
    {
        return count($this->dossiers);
    }

    /**
     * Dossiers sur lesquels il reste quelque chose à encaisser — la liste de
     * relance, précisément.
     *
     * @return array<int, array{dossier: Reglable, bilan: BilanReglement}>
     */
    public function dossiersNonSoldes(): array
    {
        return array_values(array_filter(
            $this->dossiers,
            static fn (array $ligne): bool => !$ligne['bilan']->estSolde(),
        ));
    }

    /**
     * Dossiers dont aucun règlement n'a été reçu : les impayés francs, à
     * distinguer d'un dossier partiellement réglé.
     *
     * @return array<int, array{dossier: Reglable, bilan: BilanReglement}>
     */
    public function dossiersImpayes(): array
    {
        return array_values(array_filter(
            $this->dossiers,
            static fn (array $ligne): bool => $ligne['bilan']->estImpaye(),
        ));
    }
}
