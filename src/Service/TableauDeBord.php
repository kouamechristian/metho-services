<?php

namespace App\Service;

use App\Entity\CommandeMarche;
use App\Entity\Periode;
use App\Entity\Prestation;
use App\Entity\Reservation;
use App\Enum\Pole;
use App\Enum\StatutCommandeMarche;
use App\Enum\StatutPrestation;
use App\Enum\StatutReservation;
use App\Enum\TypeAgent;
use App\Repository\AgentRepository;
use App\Repository\CommandeMarcheRepository;
use App\Repository\PrestationRepository;
use App\Repository\ReservationRepository;
use App\Repository\VehiculeRepository;

/**
 * Assemble les indicateurs de pilotage de l'agence.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  DEUX RÈGLES QUI COMMANDENT TOUS LES CHIFFRES
 *
 *  1. **Le chiffre d'affaires n'est que du revenu.** Pour le pôle Marché,
 *     seuls les frais de service en relèvent : le budget confié est l'argent
 *     du client. Le calcul n'est d'ailleurs pas fait ici — il est demandé à
 *     MarcheFinanceService, qui en porte l'autorité. Les cautions de location
 *     sont écartées pour la même raison.
 *
 *  2. **Un dossier annulé ne produit rien, un dossier non engagé non plus.**
 *     Un devis en attente d'acceptation ou une demande de réservation non
 *     validée sont des intentions, pas des ventes. Les compter gonflerait le
 *     chiffre d'affaires de sommes qui pourraient ne jamais entrer.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * La période s'entend en dates d'**engagement** : date de commande, date de
 * devis, date de début de location. Une affaire appartient à l'exercice où
 * elle est prise, non à celui où elle s'achève.
 *
 * Tous les montants sont des entiers en FCFA.
 */
final class TableauDeBord
{
    public function __construct(
        private readonly CommandeMarcheRepository $commandes,
        private readonly PrestationRepository $prestations,
        private readonly ReservationRepository $reservations,
        private readonly VehiculeRepository $vehicules,
        private readonly AgentRepository $agents,
        private readonly MarcheFinanceService $marche,
        private readonly CalendrierParc $calendrier,
    ) {
    }

    public function synthese(Periode $periode): SyntheseTableauDeBord
    {
        $du = $periode->getDebut() ?? new \DateTimeImmutable('first day of this month');
        $au = $periode->getFin() ?? new \DateTimeImmutable('tomorrow');

        $commandes = $this->commandes->findEntre($du, $au);
        $prestations = $this->prestations->findEntre($du, $au);
        $reservations = $this->reservations->findEntre($du, $au);

        return new SyntheseTableauDeBord(
            periode: $periode,
            poles: [
                Pole::MARCHE->value => $this->indicateursMarche($commandes),
                Pole::PRESTATION->value => $this->indicateursPrestations($prestations),
                Pole::LOCATION->value => $this->indicateursLocation($reservations),
            ],
            parc: $this->occupationDuParc($periode),
            collecteurs: $this->activiteDesCollecteurs($commandes),
            chauffeurs: $this->activiteDesChauffeurs($reservations),
            evolution: $this->evolutionMensuelle($periode, $commandes, $prestations, $reservations),
        );
    }

    // -----------------------------------------------------------------
    // Pôle Marché
    // -----------------------------------------------------------------

    /**
     * @param list<CommandeMarche> $commandes
     */
    private function indicateursMarche(array $commandes): IndicateursPole
    {
        $parStatut = $this->compter(
            $commandes,
            static fn (CommandeMarche $c): string => $c->getStatut()->value,
            array_column(StatutCommandeMarche::cases(), 'value'),
        );

        $engagees = array_filter(
            $commandes,
            static fn (CommandeMarche $c): bool => StatutCommandeMarche::ANNULEE !== $c->getStatut(),
        );

        return new IndicateursPole(
            pole: Pole::MARCHE,
            total: count($commandes),
            // L'addition des frais de service appartient à MarcheFinanceService :
            // c'est là, et nulle part ailleurs, qu'on distingue le revenu du
            // budget confié.
            chiffreAffaires: $this->marche->chiffreAffaires($commandes),
            engages: count($engagees),
            annules: $parStatut[StatutCommandeMarche::ANNULEE->value] ?? 0,
            parStatut: $parStatut,
            libelles: $this->libelles(StatutCommandeMarche::cases()),
            // Budgets détenus pour le compte des clients : un passif, jamais
            // un produit.
            fondsClients: $this->marche->fondsClientsDetenus($commandes),
        );
    }

    // -----------------------------------------------------------------
    // Pôle Prestations
    // -----------------------------------------------------------------

    /**
     * @param list<Prestation> $prestations
     */
    private function indicateursPrestations(array $prestations): IndicateursPole
    {
        $parStatut = $this->compter(
            $prestations,
            static fn (Prestation $p): string => $p->getStatut()->value,
            array_column(StatutPrestation::cases(), 'value'),
        );

        // Un devis n'est pas une vente : il ne compte que confirmé.
        $engagees = array_filter($prestations, static fn (Prestation $p): bool => !in_array(
            $p->getStatut(),
            [StatutPrestation::ANNULEE, StatutPrestation::DEVIS],
            true,
        ));

        $chiffreAffaires = 0;

        foreach ($engagees as $prestation) {
            $chiffreAffaires += $prestation->getMontant();
        }

        return new IndicateursPole(
            pole: Pole::PRESTATION,
            total: count($prestations),
            chiffreAffaires: $chiffreAffaires,
            engages: count($engagees),
            annules: $parStatut[StatutPrestation::ANNULEE->value] ?? 0,
            parStatut: $parStatut,
            libelles: $this->libelles(StatutPrestation::cases()),
        );
    }

    // -----------------------------------------------------------------
    // Pôle Location
    // -----------------------------------------------------------------

    /**
     * @param list<Reservation> $reservations
     */
    private function indicateursLocation(array $reservations): IndicateursPole
    {
        $parStatut = $this->compter(
            $reservations,
            static fn (Reservation $r): string => $r->getStatut()->value,
            array_column(StatutReservation::cases(), 'value'),
        );

        // Une demande n'est pas une vente : elle ne compte que confirmée.
        $engagees = array_filter($reservations, static fn (Reservation $r): bool => !in_array(
            $r->getStatut(),
            [StatutReservation::ANNULEE, StatutReservation::DEMANDE],
            true,
        ));

        $chiffreAffaires = 0;
        $cautions = 0;

        foreach ($engagees as $reservation) {
            $chiffreAffaires += $reservation->getMontant();

            // La caution est consignée, pas gagnée : elle rejoint les fonds
            // détenus pour le compte des clients.
            if (!$reservation->getCaution()->estReglee()) {
                $cautions += (int) $reservation->getCaution()->getMontant();
            }
        }

        return new IndicateursPole(
            pole: Pole::LOCATION,
            total: count($reservations),
            chiffreAffaires: $chiffreAffaires,
            engages: count($engagees),
            annules: $parStatut[StatutReservation::ANNULEE->value] ?? 0,
            parStatut: $parStatut,
            libelles: $this->libelles(StatutReservation::cases()),
            fondsClients: $cautions,
        );
    }

    // -----------------------------------------------------------------
    // Parc de véhicules
    // -----------------------------------------------------------------

    /**
     * Taux d'occupation, compté en véhicules-jours.
     *
     * La grille est celle du calendrier du parc : le même code produit
     * l'affichage et l'indicateur, ce qui garantit qu'ils ne divergeront
     * jamais.
     */
    private function occupationDuParc(Periode $periode): OccupationParc
    {
        $vehicules = $this->vehicules->findPourAdministration();
        $jours = $periode->joursCouverts();

        if ([] === $vehicules || [] === $jours) {
            return new OccupationParc(vehicules: count($vehicules), jours: count($jours));
        }

        $lignes = $this->calendrier->construire(
            $vehicules,
            $this->reservations->findPourCalendrier($periode),
            $periode,
        );

        $loues = 0;
        $maintenance = 0;
        $demandes = 0;

        foreach ($lignes as $ligne) {
            foreach ($ligne['jours'] as $journee) {
                match ($journee['etat']) {
                    CalendrierParc::RESERVE, CalendrierParc::EN_COURS, CalendrierParc::TERMINE => ++$loues,
                    CalendrierParc::MAINTENANCE => ++$maintenance,
                    CalendrierParc::DEMANDE => ++$demandes,
                    default => null,
                };
            }
        }

        return new OccupationParc(
            vehicules: count($vehicules),
            jours: count($jours),
            joursLoues: $loues,
            joursMaintenance: $maintenance,
            joursDemandes: $demandes,
        );
    }

    // -----------------------------------------------------------------
    // Activité des agents
    // -----------------------------------------------------------------

    /**
     * @param list<CommandeMarche> $commandes
     *
     * @return list<ActiviteAgent>
     */
    private function activiteDesCollecteurs(array $commandes): array
    {
        $activites = [];

        foreach ($this->agents->findByType(TypeAgent::COLLECTEUR) as $agent) {
            $siennes = array_filter(
                $commandes,
                static fn (CommandeMarche $c): bool => $c->getAgentCollecteur() === $agent,
            );

            $terminees = 0;
            $enCours = 0;
            $budget = 0;

            foreach ($siennes as $commande) {
                $budget += (int) $commande->getBudgetConfie();

                if (StatutCommandeMarche::LIVREE === $commande->getStatut()) {
                    ++$terminees;
                } elseif (!$commande->getStatut()->estFinal()) {
                    ++$enCours;
                }
            }

            $activites[] = new ActiviteAgent(
                agent: $agent,
                type: TypeAgent::COLLECTEUR,
                affectes: count($siennes),
                termines: $terminees,
                enCours: $enCours,
                budgetManie: $budget,
            );
        }

        return $this->trierParCharge($activites);
    }

    /**
     * @param list<Reservation> $reservations
     *
     * @return list<ActiviteAgent>
     */
    private function activiteDesChauffeurs(array $reservations): array
    {
        $activites = [];

        foreach ($this->agents->findByType(TypeAgent::CHAUFFEUR) as $agent) {
            $siennes = array_filter(
                $reservations,
                static fn (Reservation $r): bool => $r->getChauffeur() === $agent,
            );

            $terminees = 0;
            $enCours = 0;
            $jours = 0;

            foreach ($siennes as $reservation) {
                $statut = $reservation->getStatut();

                if (StatutReservation::ANNULEE !== $statut) {
                    $jours += $reservation->getNombreDeJours();
                }

                if (StatutReservation::TERMINEE === $statut) {
                    ++$terminees;
                } elseif (!$statut->estFinal()) {
                    ++$enCours;
                }
            }

            $activites[] = new ActiviteAgent(
                agent: $agent,
                type: TypeAgent::CHAUFFEUR,
                affectes: count($siennes),
                termines: $terminees,
                enCours: $enCours,
                joursDeConduite: $jours,
            );
        }

        return $this->trierParCharge($activites);
    }

    /**
     * Les plus sollicités d'abord : c'est le déséquilibre de charge qu'on
     * cherche à voir, et il saute aux yeux quand les extrêmes se font face.
     *
     * @param list<ActiviteAgent> $activites
     *
     * @return list<ActiviteAgent>
     */
    private function trierParCharge(array $activites): array
    {
        usort(
            $activites,
            static fn (ActiviteAgent $a, ActiviteAgent $b): int => $b->affectes <=> $a->affectes
                ?: strcmp($a->nomComplet(), $b->nomComplet()),
        );

        return $activites;
    }

    // -----------------------------------------------------------------
    // Évolution mensuelle
    // -----------------------------------------------------------------

    /**
     * Nombre de dossiers par mois et par pôle, pour le graphique d'évolution.
     *
     * Les mois sans activité sont conservés : les omettre produirait une
     * courbe qui saute d'octobre à janvier sans qu'on voie le creux.
     *
     * @param list<CommandeMarche> $commandes
     * @param list<Prestation>     $prestations
     * @param list<Reservation>    $reservations
     *
     * @return list<array{libelle: string, valeurs: array<string, int>, total: int}>
     */
    private function evolutionMensuelle(
        Periode $periode,
        array $commandes,
        array $prestations,
        array $reservations,
    ): array {
        $mois = [];
        $debut = $periode->getDebut();
        $fin = $periode->getFin();

        if (null === $debut || null === $fin) {
            return [];
        }

        for ($curseur = $debut->modify('first day of this month'); $curseur < $fin; $curseur = $curseur->modify('+1 month')) {
            $mois[$curseur->format('Y-m')] = [
                'libelle' => $curseur->format('m/Y'),
                'valeurs' => [
                    Pole::MARCHE->value => 0,
                    Pole::PRESTATION->value => 0,
                    Pole::LOCATION->value => 0,
                ],
                'total' => 0,
            ];
        }

        $sources = [
            Pole::MARCHE->value => array_map(
                static fn (CommandeMarche $c): \DateTimeImmutable => $c->getDateCommande(),
                $commandes,
            ),
            Pole::PRESTATION->value => array_map(
                static fn (Prestation $p): \DateTimeImmutable => $p->getDateCreation(),
                $prestations,
            ),
            Pole::LOCATION->value => array_values(array_filter(array_map(
                static fn (Reservation $r): ?\DateTimeImmutable => $r->getDateDebut(),
                $reservations,
            ))),
        ];

        foreach ($sources as $pole => $dates) {
            foreach ($dates as $date) {
                $cle = $date->format('Y-m');

                if (isset($mois[$cle])) {
                    ++$mois[$cle]['valeurs'][$pole];
                    ++$mois[$cle]['total'];
                }
            }
        }

        return array_values($mois);
    }

    // -----------------------------------------------------------------
    // Outils
    // -----------------------------------------------------------------

    /**
     * Compte les dossiers par statut, en conservant les statuts à zéro : un
     * statut absent du tableau se lirait comme une donnée manquante, alors
     * qu'il signifie « aucun ».
     *
     * @param list<object>            $dossiers
     * @param callable(object): string $statut
     * @param list<string>            $tous
     *
     * @return array<string, int>
     */
    private function compter(array $dossiers, callable $statut, array $tous): array
    {
        $comptes = array_fill_keys($tous, 0);

        foreach ($dossiers as $dossier) {
            $cle = $statut($dossier);
            $comptes[$cle] = ($comptes[$cle] ?? 0) + 1;
        }

        return $comptes;
    }

    /**
     * @param list<\BackedEnum> $statuts
     *
     * @return array<string, string>
     */
    private function libelles(array $statuts): array
    {
        $libelles = [];

        foreach ($statuts as $statut) {
            /** @phpstan-ignore-next-line les énumérations de statut portent toutes libelle() */
            $libelles[$statut->value] = $statut->libelle();
        }

        return $libelles;
    }
}
