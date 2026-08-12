<?php

namespace App\Tests\Service;

use App\Entity\Agent;
use App\Entity\Client;
use App\Entity\CommandeMarche;
use App\Entity\DepenseMarche;
use App\Entity\MontantFige;
use App\Entity\Periode;
use App\Entity\Prestation;
use App\Entity\Reservation;
use App\Entity\User;
use App\Entity\Vehicule;
use App\Enum\CategorieVehicule;
use App\Enum\EtatVehicule;
use App\Enum\Pole;
use App\Enum\StatutCommandeMarche;
use App\Enum\StatutPrestation;
use App\Enum\StatutReservation;
use App\Enum\TypeAgent;
use App\Enum\TypePrestation;
use App\Repository\AgentRepository;
use App\Repository\CommandeMarcheRepository;
use App\Repository\PrestationRepository;
use App\Repository\ReservationRepository;
use App\Repository\VehiculeRepository;
use App\Service\CalendrierParc;
use App\Service\MarcheFinanceService;
use App\Service\TableauDeBord;
use PHPUnit\Framework\TestCase;

/**
 * Deux points critiques sont couverts ici :
 *
 *  • **le chiffre d'affaires n'est que du revenu.** Pour le pôle Marché, seuls
 *    les frais de service ; les budgets confiés et les cautions sont publiés à
 *    part, et aucune méthode ne les additionne au CA.
 *  • **un dossier annulé ou non engagé ne produit rien.** Un devis en attente
 *    et une demande non validée sont des intentions, pas des ventes.
 *
 * Les dépôts sont simulés : ce qui est éprouvé, c'est l'agrégation.
 */
class TableauDeBordTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Chiffre d'affaires
    // ---------------------------------------------------------------------

    /**
     * Le budget confié ne doit apparaître nulle part dans le chiffre
     * d'affaires : c'est l'argent du client.
     */
    public function testLeChiffreAffairesDuMarcheNeRetientQueLesFraisDeService(): void
    {
        $synthese = $this->tableau(commandes: [
            $this->commande(budget: 25000, frais: 2000),
            $this->commande(budget: 40000, frais: 3000),
        ])->synthese($this->periode());

        $marche = $synthese->pole(Pole::MARCHE);

        $this->assertSame(5000, $marche->chiffreAffaires, '2 000 + 3 000, jamais les 65 000 de budget.');
        $this->assertSame(65000, $marche->fondsClients, 'Les budgets sont un passif, publié à part.');
        $this->assertSame(5000, $synthese->chiffreAffaires());
        $this->assertSame(65000, $synthese->fondsClients());
    }

    public function testUneCommandeAnnuleeNeProduitAucunRevenu(): void
    {
        $synthese = $this->tableau(commandes: [
            $this->commande(budget: 25000, frais: 2000),
            $this->commande(budget: 25000, frais: 2000, statut: StatutCommandeMarche::ANNULEE),
        ])->synthese($this->periode());

        $marche = $synthese->pole(Pole::MARCHE);

        $this->assertSame(2000, $marche->chiffreAffaires);
        $this->assertSame(2, $marche->total);
        $this->assertSame(1, $marche->engages);
        $this->assertSame(1, $marche->annules);
        $this->assertSame(50, $marche->tauxAnnulation());
    }

    /**
     * Un devis n'est pas une vente tant que le client ne l'a pas accepté.
     */
    public function testUnDevisNonConfirmeNentrePasDansLeChiffreAffaires(): void
    {
        $synthese = $this->tableau(prestations: [
            $this->prestation(150000, StatutPrestation::DEVIS),
            $this->prestation(100000, StatutPrestation::CONFIRMEE),
            $this->prestation(80000, StatutPrestation::FACTUREE),
            $this->prestation(90000, StatutPrestation::ANNULEE),
        ])->synthese($this->periode());

        $prestations = $synthese->pole(Pole::PRESTATION);

        $this->assertSame(180000, $prestations->chiffreAffaires, '100 000 + 80 000 seulement.');
        $this->assertSame(4, $prestations->total);
        $this->assertSame(2, $prestations->engages);
        $this->assertSame(90000, $prestations->panierMoyen());
    }

    public function testUneDemandeDeReservationNonValideeNestPasUneVente(): void
    {
        $synthese = $this->tableau(reservations: [
            $this->reservation(90000, StatutReservation::DEMANDE),
            $this->reservation(60000, StatutReservation::CONFIRMEE),
            $this->reservation(30000, StatutReservation::TERMINEE),
            $this->reservation(45000, StatutReservation::ANNULEE),
        ])->synthese($this->periode());

        $location = $synthese->pole(Pole::LOCATION);

        $this->assertSame(90000, $location->chiffreAffaires, '60 000 + 30 000.');
        $this->assertSame(4, $location->total);
        $this->assertSame(2, $location->engages);
    }

    /**
     * La caution est consignée, pas gagnée : elle rejoint les fonds détenus
     * pour le compte des clients.
     */
    public function testLesCautionsNentrentPasDansLeChiffreAffaires(): void
    {
        $reservation = $this->reservation(60000, StatutReservation::CONFIRMEE)->setMontantCaution(50000);

        $synthese = $this->tableau(reservations: [$reservation])->synthese($this->periode());
        $location = $synthese->pole(Pole::LOCATION);

        $this->assertSame(60000, $location->chiffreAffaires);
        $this->assertSame(50000, $location->fondsClients);
    }

    public function testLeChiffreAffairesConsolideAdditionneLesTroisPoles(): void
    {
        $synthese = $this->tableau(
            commandes: [$this->commande(budget: 25000, frais: 2000)],
            prestations: [$this->prestation(150000, StatutPrestation::CONFIRMEE)],
            reservations: [$this->reservation(90000, StatutReservation::CONFIRMEE)],
        )->synthese($this->periode());

        $this->assertSame(242000, $synthese->chiffreAffaires(), '2 000 + 150 000 + 90 000.');
        $this->assertSame(3, $synthese->nombreDeDossiers());

        $parts = [];
        foreach ($synthese->repartitionDuChiffreAffaires() as $ligne) {
            $parts[$ligne['pole']->value] = $ligne['part'];
        }

        $this->assertSame(1, $parts['marche'], 'Le Marché pèse peu en CA : ce sont des frais.');
        $this->assertSame(62, $parts['prestation']);
        $this->assertSame(37, $parts['location']);
    }

    public function testUnePeriodeSansActiviteNeDivisePasParZero(): void
    {
        $synthese = $this->tableau()->synthese($this->periode());

        $this->assertTrue($synthese->estVide());
        $this->assertSame(0, $synthese->chiffreAffaires());
        $this->assertSame(0, $synthese->pole(Pole::MARCHE)->panierMoyen());
        $this->assertSame(0, $synthese->pole(Pole::MARCHE)->tauxAnnulation());
        $this->assertSame(1, $synthese->sommetDeLEvolution(), 'Plancher à 1 pour l\'échelle.');
    }

    // ---------------------------------------------------------------------
    // Répartition par statut
    // ---------------------------------------------------------------------

    public function testLesStatutsSansDossierRestentAZeroPlutotQueDisparaitre(): void
    {
        $synthese = $this->tableau(prestations: [
            $this->prestation(100000, StatutPrestation::CONFIRMEE),
        ])->synthese($this->periode());

        $parStatut = $synthese->pole(Pole::PRESTATION)->parStatut;

        // Tous les statuts de l'énumération sont présents : un statut absent
        // se lirait comme une donnée manquante.
        foreach (StatutPrestation::cases() as $statut) {
            $this->assertArrayHasKey($statut->value, $parStatut);
        }

        $this->assertSame(1, $parStatut[StatutPrestation::CONFIRMEE->value]);
        $this->assertSame(0, $parStatut[StatutPrestation::ANNULEE->value]);
    }

    public function testLaRepartitionEstOrdonneeDuPlusFrequentAuPlusRare(): void
    {
        $synthese = $this->tableau(prestations: [
            $this->prestation(1000, StatutPrestation::DEVIS),
            $this->prestation(1000, StatutPrestation::CONFIRMEE),
            $this->prestation(1000, StatutPrestation::CONFIRMEE),
            $this->prestation(1000, StatutPrestation::CONFIRMEE),
        ])->synthese($this->periode());

        $repartition = $synthese->pole(Pole::PRESTATION)->repartition();

        $this->assertSame(StatutPrestation::CONFIRMEE->value, $repartition[0]['statut']);
        $this->assertSame(3, $repartition[0]['nombre']);
        $this->assertSame(75, $repartition[0]['part']);
    }

    // ---------------------------------------------------------------------
    // Occupation du parc
    // ---------------------------------------------------------------------

    public function testLOccupationSeCompteEnVehiculesJours(): void
    {
        $vehicule = $this->vehicule('AA 1111 CI');
        $autre = $this->vehicule('BB 2222 CI');

        // Location du 2 à 8 h au 5 à 8 h, sur un parc de 2 véhicules observé
        // 10 jours.
        $reservation = $this->reservation(90000, StatutReservation::CONFIRMEE, $vehicule, '09-02', '09-05');

        $parc = $this->tableau(
            reservations: [$reservation],
            vehicules: [$vehicule, $autre],
        )->synthese($this->periode('09-01', '09-10'))->parc;

        $this->assertSame(2, $parc->vehicules);
        $this->assertSame(10, $parc->jours);
        $this->assertSame(20, $parc->capacite());

        // Quatre journées de calendrier sont touchées — les 2, 3, 4 et 5 —
        // alors que la facturation en retient trois. Les deux mesures sont
        // justes et ne mesurent pas la même chose : la facturation compte des
        // tranches de 24 h, l'occupation compte les journées pendant
        // lesquelles le véhicule n'était pas disponible. Il l'est d'autant
        // moins le matin du 5 qu'il n'est pas encore rentré.
        $this->assertSame(3, $reservation->getNombreDeJours(), 'Jours facturés.');
        $this->assertSame(4, $parc->joursLoues, 'Journées de calendrier immobilisées.');
        $this->assertSame(20, $parc->taux(), '4 sur 20.');
        $this->assertSame(16, $parc->joursLibres());
    }

    /**
     * Un véhicule immobilisé reste au dénominateur : l'écarter donnerait un
     * taux flatteur qui masquerait justement le problème.
     */
    public function testLesJoursDeMaintenanceRestentDansLaCapacite(): void
    {
        $roulant = $this->vehicule('AA 1111 CI');
        $atelier = $this->vehicule('BB 2222 CI')->setEtat(EtatVehicule::MAINTENANCE);

        $parc = $this->tableau(vehicules: [$roulant, $atelier])
            ->synthese($this->periode('09-01', '09-10'))->parc;

        $this->assertSame(20, $parc->capacite());
        $this->assertSame(10, $parc->joursMaintenance);
        $this->assertSame(50, $parc->tauxImmobilisation());
        $this->assertSame(0, $parc->taux());
        $this->assertSame(50, $parc->tauxDisponibilite());
    }

    public function testUnParcVideNaAucunTaux(): void
    {
        $parc = $this->tableau()->synthese($this->periode())->parc;

        $this->assertTrue($parc->parcVide());
        $this->assertSame(0, $parc->taux());
        $this->assertSame(0, $parc->capacite());
    }

    // ---------------------------------------------------------------------
    // Activité des agents
    // ---------------------------------------------------------------------

    public function testLaChargeDesCollecteursEstMesuree(): void
    {
        $awa = $this->agent(TypeAgent::COLLECTEUR, 'Kone', 'Awa');
        $jean = $this->agent(TypeAgent::COLLECTEUR, 'Yao', 'Jean');

        $synthese = $this->tableau(
            commandes: [
                $this->commande(25000, 2000, StatutCommandeMarche::LIVREE, $awa),
                $this->commande(30000, 2000, StatutCommandeMarche::EN_COURSE, $awa),
                $this->commande(15000, 1000, StatutCommandeMarche::LIVREE, $jean),
            ],
            agents: [$awa, $jean],
        )->synthese($this->periode());

        // Les plus sollicités d'abord : c'est le déséquilibre qu'on cherche.
        $this->assertCount(2, $synthese->collecteurs);
        $this->assertSame('Awa Kone', $synthese->collecteurs[0]->nomComplet());
        $this->assertSame(2, $synthese->collecteurs[0]->affectes);
        $this->assertSame(1, $synthese->collecteurs[0]->termines);
        $this->assertSame(1, $synthese->collecteurs[0]->enCours);
        $this->assertSame(55000, $synthese->collecteurs[0]->budgetManie);
        $this->assertSame(50, $synthese->collecteurs[0]->tauxAchevement());

        $this->assertSame(1, $synthese->collecteurs[1]->affectes);
        $this->assertSame(100, $synthese->collecteurs[1]->tauxAchevement());
    }

    public function testLesJoursDeConduiteExcluentLesCoursesAnnulees(): void
    {
        $chauffeur = $this->agent(TypeAgent::CHAUFFEUR, 'Yao', 'Jean');

        $synthese = $this->tableau(
            reservations: [
                $this->reservation(90000, StatutReservation::TERMINEE, chauffeur: $chauffeur),
                $this->reservation(60000, StatutReservation::ANNULEE, chauffeur: $chauffeur),
            ],
            agents: [$chauffeur],
        )->synthese($this->periode());

        $this->assertCount(1, $synthese->chauffeurs);
        $this->assertSame(2, $synthese->chauffeurs[0]->affectes);
        $this->assertSame(1, $synthese->chauffeurs[0]->termines);
        // 3 jours pour la course honorée, rien pour l'annulée.
        $this->assertSame(3, $synthese->chauffeurs[0]->joursDeConduite);
    }

    public function testUnAgentSansAffectationEstSignaleInactif(): void
    {
        $oisif = $this->agent(TypeAgent::COLLECTEUR, 'Sans', 'Course');

        $synthese = $this->tableau(agents: [$oisif])->synthese($this->periode());

        $this->assertTrue($synthese->collecteurs[0]->estInactif());
        $this->assertSame(0, $synthese->collecteurs[0]->affectes);
        $this->assertSame(100, $synthese->collecteurs[0]->tauxAchevement(), 'Rien à finir vaut tout fini.');
    }

    // ---------------------------------------------------------------------
    // Évolution mensuelle
    // ---------------------------------------------------------------------

    public function testLesMoisSansActiviteSontConserves(): void
    {
        $synthese = $this->tableau(prestations: [
            $this->prestation(1000, StatutPrestation::CONFIRMEE, new \DateTimeImmutable('2026-07-15')),
        ])->synthese(Periode::journees(
            new \DateTimeImmutable('2026-06-01'),
            new \DateTimeImmutable('2026-08-31'),
        ));

        $this->assertCount(3, $synthese->evolution, 'Juin, juillet, août — le creux doit se voir.');
        $this->assertSame('06/2026', $synthese->evolution[0]['libelle']);
        $this->assertSame(0, $synthese->evolution[0]['total']);
        $this->assertSame(1, $synthese->evolution[1]['total']);
        $this->assertSame(0, $synthese->evolution[2]['total']);
        $this->assertSame(1, $synthese->sommetDeLEvolution());
    }

    // ---------------------------------------------------------------------
    // Fabriques
    // ---------------------------------------------------------------------

    /**
     * @param list<CommandeMarche> $commandes
     * @param list<Prestation>     $prestations
     * @param list<Reservation>    $reservations
     * @param list<Vehicule>       $vehicules
     * @param list<Agent>          $agents
     */
    private function tableau(
        array $commandes = [],
        array $prestations = [],
        array $reservations = [],
        array $vehicules = [],
        array $agents = [],
    ): TableauDeBord {
        $depotCommandes = $this->createMock(CommandeMarcheRepository::class);
        $depotCommandes->method('findEntre')->willReturn($commandes);

        $depotPrestations = $this->createMock(PrestationRepository::class);
        $depotPrestations->method('findEntre')->willReturn($prestations);

        $depotReservations = $this->createMock(ReservationRepository::class);
        $depotReservations->method('findEntre')->willReturn($reservations);
        $depotReservations->method('findPourCalendrier')->willReturn(array_values(array_filter(
            $reservations,
            static fn (Reservation $r): bool => StatutReservation::ANNULEE !== $r->getStatut(),
        )));

        $depotVehicules = $this->createMock(VehiculeRepository::class);
        $depotVehicules->method('findPourAdministration')->willReturn($vehicules);

        $depotAgents = $this->createMock(AgentRepository::class);
        $depotAgents->method('findByType')->willReturnCallback(
            static fn (TypeAgent $type): array => array_values(array_filter(
                $agents,
                static fn (Agent $a): bool => $a->getType() === $type,
            ))
        );

        return new TableauDeBord(
            $depotCommandes,
            $depotPrestations,
            $depotReservations,
            $depotVehicules,
            $depotAgents,
            new MarcheFinanceService(),
            new CalendrierParc(),
        );
    }

    private function periode(string $du = '09-01', string $au = '09-30'): Periode
    {
        return Periode::journees(
            new \DateTimeImmutable('2026-'.$du),
            new \DateTimeImmutable('2026-'.$au),
        );
    }

    private function client(): Client
    {
        return (new Client())->setNom('Kouassi SARL')->setLieuHabitation('Abidjan');
    }

    private function commande(
        int $budget,
        int $frais,
        StatutCommandeMarche $statut = StatutCommandeMarche::NOUVELLE,
        ?Agent $collecteur = null,
    ): CommandeMarche {
        $commande = (new CommandeMarche($this->client(), new MontantFige($frais, 'Frais de service')))
            ->setListeCourses('Riz, huile')
            ->setBudgetConfie($budget)
            ->setStatut($statut)
        ;

        if (null !== $collecteur) {
            $commande->setAgentCollecteur($collecteur);
        }

        $commande->addDepense((new DepenseMarche())->setLibelle('Achat')->setMontant($budget));

        return $commande;
    }

    private function prestation(
        int $montant,
        StatutPrestation $statut,
        ?\DateTimeImmutable $date = null,
    ): Prestation {
        $prestation = (new Prestation(
            $this->client(),
            TypePrestation::AUDIOVISUEL,
            new MontantFige($montant, 'Reportage'),
        ))->setStatut($statut);

        if (null !== $date) {
            $reflexion = new \ReflectionProperty(Prestation::class, 'dateCreation');
            $reflexion->setValue($prestation, $date);
        }

        return $prestation;
    }

    private function reservation(
        int $montant,
        StatutReservation $statut,
        ?Vehicule $vehicule = null,
        string $du = '09-01',
        string $au = '09-04',
        ?Agent $chauffeur = null,
    ): Reservation {
        $reservation = (new Reservation(
            $vehicule ?? $this->vehicule(),
            $this->client(),
            new Periode(
                new \DateTimeImmutable('2026-'.$du.' 08:00'),
                new \DateTimeImmutable('2026-'.$au.' 08:00'),
            ),
            new MontantFige($montant, 'Location'),
        ))->setStatut($statut);

        if (null !== $chauffeur) {
            $reservation->setAvecChauffeur(true)->setChauffeur($chauffeur);
        }

        return $reservation;
    }

    private function vehicule(string $immatriculation = 'AB 1234 CI'): Vehicule
    {
        return (new Vehicule())
            ->setImmatriculation($immatriculation)
            ->setMarque('Toyota')
            ->setModele('Hilux')
            ->setCategorie(CategorieVehicule::PICKUP)
            ->setNombrePlaces(5)
        ;
    }

    private function agent(TypeAgent $type, string $nom, string $prenom): Agent
    {
        $user = (new User())
            ->setEmail(mb_strtolower($prenom.'.'.$nom).'@metho-services.fr')
            ->setNom($nom)
            ->setPrenom($prenom)
            ->setRoles([$type->roleAttendu()])
        ;

        return new Agent($user, $type);
    }
}
