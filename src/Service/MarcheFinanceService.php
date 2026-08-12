<?php

namespace App\Service;

use App\Entity\CommandeMarche;
use App\Enum\StatutCommandeMarche;
use App\Exception\IncoherenceFinanciereException;

/**
 * Autorité unique sur les montants du pôle Marché.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  LA RÈGLE
 *
 *  Deux sommes circulent dans une commande Marché, et elles ne se mélangent
 *  jamais :
 *
 *   • le BUDGET CONFIÉ est l'argent du client. L'agence le détient pour son
 *     compte et le lui doit intégralement, sous forme d'achats et de monnaie
 *     rendue. Ce n'est **jamais** un revenu, quel que soit le statut de la
 *     commande — pas même lorsqu'il est entièrement dépensé.
 *
 *   • les FRAIS DE SERVICE rémunèrent l'agence. Ils constituent **l'unique**
 *     produit du pôle.
 *
 *  Confondre les deux gonflerait le chiffre d'affaires de sommes qui ne
 *  nous appartiennent pas.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * Le calcul des montants ne vit qu'ici : l'entité CommandeMarche porte les
 * données, ce service porte l'arithmétique. Tous les montants sont des
 * entiers en FCFA.
 */
final class MarcheFinanceService
{
    /**
     * Somme réellement décaissée pour les achats.
     */
    public function totalDepenses(CommandeMarche $commande): int
    {
        $total = 0;

        foreach ($commande->getDepenses() as $depense) {
            $total += (int) $depense->getMontant();
        }

        return $total;
    }

    /**
     * Monnaie à restituer au client : budget confié − dépenses réelles.
     *
     * Bornée à zéro : lorsque les dépenses excèdent le budget, il n'y a rien
     * à rendre, c'est au contraire le client qui doit un complément. Cette
     * situation est décrite par depassementBudget() et non par une monnaie
     * négative, qui n'aurait aucun sens à l'accueil comme sur un reçu.
     */
    public function monnaieARendre(CommandeMarche $commande): int
    {
        return max(0, (int) $commande->getBudgetConfie() - $this->totalDepenses($commande));
    }

    /**
     * Somme avancée au-delà du budget confié, à réclamer au client.
     * Nulle tant que le budget suffit.
     */
    public function depassementBudget(CommandeMarche $commande): int
    {
        return max(0, $this->totalDepenses($commande) - (int) $commande->getBudgetConfie());
    }

    /**
     * Frais de service figés à la commande — le seul produit de l'agence.
     */
    public function fraisService(CommandeMarche $commande): int
    {
        return $commande->getFraisService()->getMontant();
    }

    public function bilan(CommandeMarche $commande): BilanMarche
    {
        return new BilanMarche(
            budgetConfie: (int) $commande->getBudgetConfie(),
            totalDepenses: $this->totalDepenses($commande),
            monnaieARendre: $this->monnaieARendre($commande),
            depassement: $this->depassementBudget($commande),
            fraisService: $this->fraisService($commande),
        );
    }

    /**
     * Contrôle que les comptes de la commande tombent juste.
     *
     * Sans argument, la méthode vérifie l'équilibre interne
     * (voir BilanMarche::estEquilibre()). Avec `$monnaieRendueConstatee`,
     * elle confronte en plus la somme réellement remise au client à celle
     * qui était due — le contrôle de caisse au retour du collecteur.
     *
     * @throws IncoherenceFinanciereException dès qu'un écart apparaît
     */
    public function verifierCoherence(CommandeMarche $commande, ?int $monnaieRendueConstatee = null): void
    {
        $bilan = $this->bilan($commande);

        if (!$bilan->estEquilibre()) {
            throw new IncoherenceFinanciereException(sprintf(
                'Comptes déséquilibrés : budget confié %d + dépassement %d ≠ dépenses %d + monnaie à rendre %d.',
                $bilan->budgetConfie,
                $bilan->depassement,
                $bilan->totalDepenses,
                $bilan->monnaieARendre,
            ));
        }

        if (null !== $monnaieRendueConstatee && $monnaieRendueConstatee !== $bilan->monnaieARendre) {
            throw new IncoherenceFinanciereException(sprintf(
                'Monnaie rendue incohérente : %d FCFA remis au client, %d FCFA attendus (écart de %d FCFA).',
                $monnaieRendueConstatee,
                $bilan->monnaieARendre,
                $monnaieRendueConstatee - $bilan->monnaieARendre,
            ));
        }
    }

    /**
     * Revenu produit par une commande : ses frais de service, et rien
     * d'autre. Une commande annulée n'en produit aucun.
     */
    public function revenuDe(CommandeMarche $commande): int
    {
        if (StatutCommandeMarche::ANNULEE === $commande->getStatut()) {
            return 0;
        }

        return $this->fraisService($commande);
    }

    /**
     * Chiffre d'affaires du pôle Marché.
     *
     * N'additionne que des frais de service. Les budgets confiés en sont
     * exclus par construction : ils ne sont jamais lus par cette méthode.
     *
     * @param iterable<CommandeMarche> $commandes
     */
    public function chiffreAffaires(iterable $commandes): int
    {
        $total = 0;

        foreach ($commandes as $commande) {
            $total += $this->revenuDe($commande);
        }

        return $total;
    }

    /**
     * Fonds détenus pour le compte des clients sur des commandes en cours.
     *
     * Comptablement un **passif** : cette somme est due aux clients. Elle est
     * publiée pour le suivi de trésorerie et ne doit jamais être additionnée
     * au chiffre d'affaires.
     *
     * @param iterable<CommandeMarche> $commandes
     */
    public function fondsClientsDetenus(iterable $commandes): int
    {
        $total = 0;

        foreach ($commandes as $commande) {
            if ($commande->getStatut()->estFinal()) {
                continue;
            }

            $total += (int) $commande->getBudgetConfie();
        }

        return $total;
    }

    /**
     * Total dû par le client : ses achats plus les frais de service.
     * Seule la part « frais » est un revenu.
     */
    public function coutTotalPourClient(CommandeMarche $commande): int
    {
        return $this->bilan($commande)->coutTotalPourClient();
    }

    /**
     * Somme que le client doit remettre au comptoir pour engager la commande :
     * le budget confié **plus** les frais de service.
     *
     * À ne pas confondre avec coutTotalPourClient(), qui regarde en arrière —
     * ce que l'opération aura finalement coûté, dépenses réelles à l'appui.
     * Celle-ci regarde en avant : c'est le montant qu'attend la caisse avant
     * que le collecteur ne parte, et donc celui que le suivi des règlements
     * confronte aux paiements reçus (voir App\Service\SuiviReglements).
     *
     * L'addition est faite ici, et nulle part ailleurs : c'est un montant à
     * encaisser, en aucun cas un chiffre d'affaires. Seule la part `frais`
     * appartient à l'agence — le budget lui revient sous forme d'achats et de
     * monnaie rendue.
     */
    public function montantAEncaisser(CommandeMarche $commande): int
    {
        return (int) $commande->getBudgetConfie() + $this->fraisService($commande);
    }
}
