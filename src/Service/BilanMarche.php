<?php

namespace App\Service;

/**
 * Photographie financière d'une commande Marché, en FCFA.
 *
 * La séparation entre l'argent du client et celui de l'agence est portée par
 * la structure elle-même : deux accesseurs distincts, `fondsClient()` et
 * `revenuAgence()`, et **aucune méthode ne les additionne**. Il n'existe donc
 * pas de « total » qui mélangerait les deux natures.
 *
 * Objet immuable, produit exclusivement par MarcheFinanceService::bilan().
 */
final class BilanMarche
{
    /**
     * @param int $budgetConfie    Argent remis par le client pour les achats.
     *                             Détenu pour son compte : jamais un revenu.
     * @param int $totalDepenses   Somme réellement décaissée pour les achats.
     * @param int $monnaieARendre  Reliquat dû au client. Toujours positif ou nul.
     * @param int $depassement     Somme avancée au-delà du budget, à réclamer
     *                             au client. Toujours positive ou nulle.
     * @param int $fraisService    Rémunération de l'agence. Seul revenu.
     */
    public function __construct(
        public readonly int $budgetConfie,
        public readonly int $totalDepenses,
        public readonly int $monnaieARendre,
        public readonly int $depassement,
        public readonly int $fraisService,
    ) {
    }

    /**
     * Fonds détenus pour le compte du client. Comptablement un passif : cette
     * somme est due, en nature (achats) ou en espèces (monnaie rendue).
     */
    public function fondsClient(): int
    {
        return $this->budgetConfie;
    }

    /**
     * Produit de l'agence sur cette commande. Rigoureusement les frais de
     * service, à l'exclusion de tout mouvement du budget confié.
     */
    public function revenuAgence(): int
    {
        return $this->fraisService;
    }

    public function budgetDepasse(): bool
    {
        return $this->depassement > 0;
    }

    public function budgetEntierementUtilise(): bool
    {
        return 0 === $this->monnaieARendre;
    }

    /**
     * Vérifie l'équilibre des comptes.
     *
     * Dans le cas nominal, l'identité attendue est exactement :
     *
     *     budget confié = total dépenses + monnaie à rendre
     *
     * Elle ne suffit plus dès que le budget est dépassé : le collecteur a
     * alors avancé de l'argent, et cette avance doit figurer à l'équation.
     * La forme générale, vraie dans tous les cas, est donc :
     *
     *     budget confié + dépassement = total dépenses + monnaie à rendre
     *
     * Les frais de service n'y apparaissent jamais : ils ne transitent pas
     * par le budget du client.
     */
    public function estEquilibre(): bool
    {
        return $this->budgetConfie + $this->depassement === $this->totalDepenses + $this->monnaieARendre;
    }

    /**
     * Ce que l'opération coûte au client : ses achats plus la rémunération de
     * l'agence. Fourni pour l'affichage et la facturation — ce n'est pas un
     * chiffre d'affaires, dont seule la part `fraisService` relève.
     */
    public function coutTotalPourClient(): int
    {
        return $this->totalDepenses + $this->fraisService;
    }
}
