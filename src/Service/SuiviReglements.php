<?php

namespace App\Service;

use App\Entity\Client;
use App\Entity\CommandeMarche;
use App\Entity\Paiement;
use App\Entity\Prestation;
use App\Entity\Reglable;
use App\Entity\Reservation;
use App\Enum\StatutPaiement;
use App\Repository\CommandeMarcheRepository;
use App\Repository\PaiementRepository;
use App\Repository\PrestationRepository;
use App\Repository\ReservationRepository;

/**
 * Autorité unique sur l'état des règlements : ce qui est dû, ce qui est payé,
 * ce qui reste.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  LES DEUX RÈGLES
 *
 *  1. **Seul un règlement CONFIRMÉ compte comme payé.** Un paiement mobile
 *     saisi mais non confirmé par l'opérateur ne réduit aucun solde : il est
 *     annoncé à part. Un règlement échoué n'a jamais existé pour la caisse.
 *
 *  2. **Le dû n'est pas un revenu.** Le budget confié d'une commande Marché et
 *     la caution d'une location sont dus au comptoir, mais restent l'argent du
 *     client. Ils sont comptés dans le total dû — la caisse les attend — et
 *     isolés dans `partConsignee`, pour que nul ne les prenne pour du chiffre
 *     d'affaires.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * Le service ne calcule pas lui-même ce que coûte une commande Marché : il le
 * demande à MarcheFinanceService, seule autorité en la matière. Il n'y a donc
 * qu'un endroit au monde où budget et frais s'additionnent, et c'est là-bas.
 *
 * Tous les montants sont des entiers en FCFA.
 */
final class SuiviReglements
{
    public function __construct(
        private readonly PaiementRepository $paiements,
        private readonly MarcheFinanceService $marche,
        private readonly CommandeMarcheRepository $commandes,
        private readonly PrestationRepository $prestations,
        private readonly ReservationRepository $reservations,
    ) {
    }

    // -----------------------------------------------------------------
    // Par dossier
    // -----------------------------------------------------------------

    /**
     * Somme que le client doit remettre pour ce dossier, part consignée
     * comprise.
     */
    public function montantDu(Reglable $reglable): int
    {
        return match (true) {
            // Budget confié + frais de service : l'addition appartient à
            // MarcheFinanceService, qui en porte la justification.
            $reglable instanceof CommandeMarche => $this->marche->montantAEncaisser($reglable),

            // Tarif figé à l'acceptation du devis.
            $reglable instanceof Prestation => $reglable->getMontant(),

            // Tarif figé, augmenté de la caution que le comptoir encaisse.
            $reglable instanceof Reservation => $reglable->getMontant() + $this->cautionDue($reglable),

            default => throw new \InvalidArgumentException(sprintf(
                'Aucun montant dû ne sait se calculer pour un %s.',
                get_debug_type($reglable),
            )),
        };
    }

    /**
     * Part du dû qui reste l'argent du client : budget confié pour une
     * commande Marché, caution pour une location. Nulle pour une prestation,
     * dont le tarif est intégralement acquis à l'agence.
     */
    public function partConsignee(Reglable $reglable): int
    {
        return match (true) {
            $reglable instanceof CommandeMarche => (int) $reglable->getBudgetConfie(),
            $reglable instanceof Reservation => $this->cautionDue($reglable),
            default => 0,
        };
    }

    /**
     * Somme des règlements confirmés reçus pour ce dossier.
     */
    public function totalPaye(Reglable $reglable): int
    {
        return $this->paiements->totalPour($reglable, StatutPaiement::CONFIRME);
    }

    /**
     * Ce qu'il reste à encaisser sur ce dossier.
     */
    public function soldeRestant(Reglable $reglable): int
    {
        return $this->bilan($reglable)->soldeRestant();
    }

    /**
     * État complet des règlements d'un dossier.
     *
     * Les trois totaux sont demandés à la base plutôt que calculés en
     * mémoire : le suivi n'a pas à charger tous les paiements d'une commande
     * pour en connaître la somme.
     */
    public function bilan(Reglable $reglable): BilanReglement
    {
        return new BilanReglement(
            totalDu: $this->montantDu($reglable),
            totalPaye: $this->paiements->totalPour($reglable, StatutPaiement::CONFIRME),
            totalEnAttente: $this->paiements->totalPour($reglable, StatutPaiement::EN_ATTENTE),
            totalEchoue: $this->paiements->totalPour($reglable, StatutPaiement::ECHOUE),
            partConsignee: $this->partConsignee($reglable),
            nombreReglements: count($this->paiements->findPourReglable($reglable)),
        );
    }

    /**
     * Règlements enregistrés pour ce dossier, du plus ancien au plus récent.
     *
     * @return list<Paiement>
     */
    public function reglementsDe(Reglable $reglable): array
    {
        return $this->paiements->findPourReglable($reglable);
    }

    public function estSolde(Reglable $reglable): bool
    {
        return $this->bilan($reglable)->estSolde();
    }

    // -----------------------------------------------------------------
    // Par client
    // -----------------------------------------------------------------

    /**
     * Situation d'un client sur l'ensemble de ses dossiers, tous pôles
     * confondus, détail compris.
     */
    public function bilanClient(Client $client): BilanClient
    {
        $lignes = [];
        $totalDu = 0;
        $totalPaye = 0;
        $totalEnAttente = 0;
        $totalEchoue = 0;
        $partConsignee = 0;
        $nombreReglements = 0;

        foreach ($this->dossiersDe($client) as $dossier) {
            $bilan = $this->bilan($dossier);

            $lignes[] = ['dossier' => $dossier, 'bilan' => $bilan];
            $totalDu += $bilan->totalDu;
            $totalPaye += $bilan->totalPaye;
            $totalEnAttente += $bilan->totalEnAttente;
            $totalEchoue += $bilan->totalEchoue;
            $partConsignee += $bilan->partConsignee;
            $nombreReglements += $bilan->nombreReglements;
        }

        return new BilanClient(
            client: $client,
            ensemble: new BilanReglement(
                totalDu: $totalDu,
                totalPaye: $totalPaye,
                totalEnAttente: $totalEnAttente,
                totalEchoue: $totalEchoue,
                partConsignee: $partConsignee,
                nombreReglements: $nombreReglements,
            ),
            dossiers: $lignes,
        );
    }

    /**
     * Tous les dossiers réglables d'un client : commandes Marché, prestations
     * et réservations.
     *
     * @return list<Reglable>
     */
    public function dossiersDe(Client $client): array
    {
        return [
            ...$this->commandes->findPourClient($client),
            ...$this->prestations->findPourClient($client),
            ...$this->reservations->findPourClient($client),
        ];
    }

    /**
     * Tous les règlements d'un client, du plus récent au plus ancien.
     *
     * @return list<Paiement>
     */
    public function reglementsDuClient(Client $client): array
    {
        return $this->paiements->findPourClient($client);
    }

    /**
     * Caution attendue au comptoir. Une caution déjà réglée — restituée ou
     * retenue — n'est plus à encaisser : le mouvement a eu lieu.
     */
    private function cautionDue(Reservation $reservation): int
    {
        $caution = $reservation->getCaution();

        return $caution->estReglee() ? 0 : (int) $caution->getMontant();
    }
}
