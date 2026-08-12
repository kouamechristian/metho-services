<?php

namespace App\Service;

/**
 * État des règlements d'un dossier, en FCFA.
 *
 * Deux séparations sont portées par la structure elle-même :
 *
 *  • **payé ≠ promis.** Seuls les règlements confirmés entrent dans
 *    `totalPaye`. Ce qui est en attente de confirmation figure à part et ne
 *    réduit jamais le solde : un paiement mobile non confirmé n'est pas de
 *    l'argent en caisse.
 *
 *  • **encaissé ≠ gagné.** `partConsignee` isole les sommes qui restent au
 *    client — budget confié d'une commande Marché, caution d'une location.
 *    `partRevenu()` donne le reste, seul produit de l'agence. Aucune méthode
 *    ne présente le total dû comme un chiffre d'affaires.
 *
 * Objet immuable, produit exclusivement par SuiviReglements.
 */
final class BilanReglement
{
    /**
     * @param int $totalDu       Somme que le client doit remettre, part consignée comprise.
     * @param int $totalPaye     Règlements **confirmés** reçus.
     * @param int $totalEnAttente Règlements saisis mais non confirmés. Ne comptent pas.
     * @param int $totalEchoue   Règlements échoués, conservés pour la lecture de l'historique.
     * @param int $partConsignee Part du dû qui reste l'argent du client (budget Marché, caution).
     * @param int $nombreReglements Nombre de mouvements enregistrés, tous statuts confondus.
     */
    public function __construct(
        public readonly int $totalDu,
        public readonly int $totalPaye,
        public readonly int $totalEnAttente = 0,
        public readonly int $totalEchoue = 0,
        public readonly int $partConsignee = 0,
        public readonly int $nombreReglements = 0,
    ) {
    }

    /**
     * Ce qu'il reste à encaisser. Borné à zéro : un trop-perçu n'est pas un
     * solde négatif, il est décrit par tropPercu() — un solde négatif sur un
     * relevé client n'aurait aucun sens au comptoir.
     */
    public function soldeRestant(): int
    {
        return max(0, $this->totalDu - $this->totalPaye);
    }

    /**
     * Somme reçue au-delà du dû, à rendre ou à imputer ailleurs. Nulle tant
     * que le client n'a pas trop payé.
     */
    public function tropPercu(): int
    {
        return max(0, $this->totalPaye - $this->totalDu);
    }

    public function estSolde(): bool
    {
        return 0 === $this->soldeRestant();
    }

    public function estEntame(): bool
    {
        return $this->totalPaye > 0;
    }

    /**
     * Aucun règlement reçu alors qu'une somme est due.
     */
    public function estImpaye(): bool
    {
        return 0 === $this->totalPaye && $this->totalDu > 0;
    }

    /**
     * Part du dû qui rémunère l'agence : le total moins les sommes qui restent
     * au client. C'est le seul chiffre de cette structure qui approche un
     * produit.
     */
    public function partRevenu(): int
    {
        return max(0, $this->totalDu - $this->partConsignee);
    }

    /**
     * Avancement du règlement, en pourcentage entier borné à 100. Un dossier
     * sans montant dû est réputé soldé.
     */
    public function tauxDeReglement(): int
    {
        if ($this->totalDu <= 0) {
            return 100;
        }

        return min(100, (int) floor(100 * $this->totalPaye / $this->totalDu));
    }

    /**
     * Un règlement attend une confirmation d'opérateur : le solde affiché
     * peut donc encore bouger sans nouveau paiement.
     */
    public function aDesReglementsEnAttente(): bool
    {
        return $this->totalEnAttente > 0;
    }

    /**
     * Solde qu'on obtiendrait si tous les règlements en attente étaient
     * confirmés. Publié pour l'accueil — « il ne resterait rien à payer » —
     * et jamais substitué au solde réel.
     */
    public function soldeSiConfirmations(): int
    {
        return max(0, $this->totalDu - $this->totalPaye - $this->totalEnAttente);
    }
}
