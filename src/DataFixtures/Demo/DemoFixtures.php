<?php

namespace App\DataFixtures\Demo;

use App\Entity\Agent;
use App\Entity\Client;
use App\Entity\ClientTelephone;
use App\Entity\CommandeMarche;
use App\Entity\DepenseMarche;
use App\Entity\Formule;
use App\Entity\Livrable;
use App\Entity\MontantFige;
use App\Entity\PalierTarifaire;
use App\Entity\Periode;
use App\Entity\Prestation;
use App\Entity\Reservation;
use App\Entity\User;
use App\Entity\Vehicule;
use App\Enum\CategorieVehicule;
use App\Enum\Disponibilite;
use App\Enum\EtatVehicule;
use App\Enum\Pole;
use App\Enum\StatutCommandeMarche;
use App\Enum\StatutPrestation;
use App\Enum\StatutReservation;
use App\Enum\TypeAgent;
use App\Enum\TypePrestation;
use App\Enum\TypeTarif;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Jeu de démonstration, pour une base de développement.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  À NE PAS CONFONDRE AVEC LE JEU DE TESTS
 *
 *  Le groupe « test » (App\DataFixtures) est taillé pour les assertions : il
 *  contient le strict nécessaire, et chaque valeur y est citée par un test.
 *  Y ajouter un véhicule ferait échouer la suite.
 *
 *  Celui-ci vise l'inverse : remplir les écrans. Un parc qui occupe la grille
 *  des trois colonnes, un catalogue qui donne un vrai tableau tarifaire, des
 *  dossiers répartis sur tous les statuts pour que le back office et le
 *  tableau de bord aient quelque chose à montrer.
 *
 *      php bin/console doctrine:fixtures:load --group=demo
 *
 *  ⚠ La commande PURGE toutes les tables avant de charger. Elle n'a sa place
 *  que sur une base de développement.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * Les dates sont relatives au jour du chargement : la démonstration reste
 * cohérente quelle que soit la date à laquelle on la rejoue — des locations à
 * venir, des commandes récentes, un historique derrière.
 */
final class DemoFixtures extends Fixture implements FixtureGroupInterface
{
    /**
     * Mot de passe commun à tous les comptes de démonstration.
     *
     * Il est faible et publié : ces comptes n'ont de sens que sur un poste de
     * développement. Aucun d'eux ne doit exister ailleurs.
     */
    public const MOT_DE_PASSE = 'demo1234';

    public function __construct(
        private readonly UserPasswordHasherInterface $hasheur,
    ) {
    }

    /**
     * @return list<string>
     */
    public static function getGroups(): array
    {
        return ['demo'];
    }

    public function load(ObjectManager $manager): void
    {
        $agents = $this->chargerComptes($manager);
        $catalogue = $this->chargerCatalogue($manager);
        $parc = $this->chargerParc($manager);
        $clients = $this->chargerClients($manager);

        $manager->flush();

        $this->chargerCommandes($manager, $clients, $catalogue, $agents);
        $this->chargerPrestations($manager, $clients, $catalogue, $agents);
        $this->chargerReservations($manager, $clients, $catalogue, $parc, $agents);

        $manager->flush();
    }

    // -----------------------------------------------------------------
    //  Comptes
    // -----------------------------------------------------------------

    /**
     * @return array{collecteurs: list<Agent>, chauffeurs: list<Agent>}
     */
    private function chargerComptes(ObjectManager $manager): array
    {
        foreach ([
            ['admin@metho-services.ci', 'Konan', 'Adjoua', User::ROLE_ADMIN],
            ['superviseur@metho-services.ci', 'Bamba', 'Ibrahim', User::ROLE_SUPERVISEUR],
            ['comptable@metho-services.ci', 'Yao', 'Mariam', User::ROLE_COMPTABLE],
        ] as [$email, $nom, $prenom, $role]) {
            $manager->persist($this->compte($email, $nom, $prenom, [$role]));
        }

        $collecteurs = [];

        foreach ([
            ['collecteur@metho-services.ci', 'Traoré', 'Seydou', Disponibilite::DISPONIBLE],
            ['collecteur2@metho-services.ci', 'Kouamé', 'Aya', Disponibilite::DISPONIBLE],
            ['collecteur3@metho-services.ci', 'Ouattara', 'Bakary', Disponibilite::EN_MISSION],
        ] as [$email, $nom, $prenom, $dispo]) {
            $user = $this->compte($email, $nom, $prenom, [User::ROLE_AGENT_COLLECTEUR]);
            $manager->persist($user);

            $agent = new Agent($user, TypeAgent::COLLECTEUR);
            $agent->setDisponibilite($dispo);
            $manager->persist($agent);

            $collecteurs[] = $agent;
        }

        $chauffeurs = [];

        foreach ([
            ['chauffeur@metho-services.ci', 'Coulibaly', 'Moussa', Disponibilite::DISPONIBLE],
            ['chauffeur2@metho-services.ci', 'Diarra', 'Fatou', Disponibilite::DISPONIBLE],
            ['chauffeur3@metho-services.ci', 'Sangaré', 'Karim', Disponibilite::CONGE],
        ] as [$email, $nom, $prenom, $dispo]) {
            $user = $this->compte($email, $nom, $prenom, [User::ROLE_CHAUFFEUR]);
            $manager->persist($user);

            $agent = new Agent($user, TypeAgent::CHAUFFEUR);
            $agent->setDisponibilite($dispo);
            $manager->persist($agent);

            $chauffeurs[] = $agent;
        }

        return ['collecteurs' => $collecteurs, 'chauffeurs' => $chauffeurs];
    }

    // -----------------------------------------------------------------
    //  Catalogue tarifaire
    // -----------------------------------------------------------------

    /**
     * @return array<string, Formule>
     */
    private function chargerCatalogue(ObjectManager $manager): array
    {
        $catalogue = [];

        // --- Pôle Marché : des frais de service forfaitaires -------------
        foreach ([
            ['marche_simple', 'Course simple', 2_000, 'Une adresse, un marché, livraison dans la journée.'],
            ['marche_famille', 'Course famille', 3_500, 'Gros volume, plusieurs étals, véhicule utilitaire.'],
            ['marche_express', 'Course express (2 h)', 5_000, 'Priorité absolue, livraison sous deux heures.'],
        ] as [$cle, $libelle, $montant, $description]) {
            $catalogue[$cle] = $this->formule($manager, $libelle, Pole::MARCHE, TypeTarif::FORFAIT, $montant, $description);
        }

        // --- Pôle Location : facturation à la journée entamée ------------
        foreach ([
            ['loc_berline', 'Berline — par jour', 35_000, 'Citadine climatisée, 5 places.'],
            ['loc_suv', 'SUV / 4x4 — par jour', 65_000, 'Tout-terrain, idéal hors d\'Abidjan.'],
            ['loc_minibus', 'Minibus — par jour', 90_000, 'Groupes et séminaires, jusqu\'à 30 places.'],
            ['loc_chauffeur', 'Supplément chauffeur — par jour', 20_000, 'Chauffeur de l\'agence, carburant non compris.'],
        ] as [$cle, $libelle, $montant, $description]) {
            $catalogue[$cle] = $this->formule($manager, $libelle, Pole::LOCATION, TypeTarif::PAR_JOUR, $montant, $description);
        }

        // --- Pôle Prestations --------------------------------------------
        $catalogue['presta_photo'] = $this->formule(
            $manager,
            'Reportage photo',
            Pole::PRESTATION,
            TypeTarif::PAR_DUREE,
            75_000,
            'Couverture photographique, fichiers retouchés livrés en ligne.',
        );

        // Bornes inclusives des deux côtés : deux paliers ne partagent jamais
        // une borne (voir PalierTarifaire::couvre()).
        foreach ([
            ['Jusqu\'à 2 heures', 75_000, 0, 7_200, 1],
            ['De 2 à 5 heures', 120_000, 7_201, 18_000, 2],
            ['Journée entière', 200_000, 18_001, null, 3],
        ] as [$libelle, $montant, $min, $max, $position]) {
            $this->palier($manager, $catalogue['presta_photo'], $libelle, $montant, $min, $max, $position);
        }

        $catalogue['presta_video'] = $this->formule(
            $manager,
            'Captation vidéo',
            Pole::PRESTATION,
            TypeTarif::PAR_DUREE,
            150_000,
            'Tournage multicaméra et montage.',
        );

        foreach ([
            ['Format court (≤ 3 min)', 150_000, 0, 180, 1],
            ['Format moyen (≤ 10 min)', 260_000, 181, 600, 2],
            ['Format long', 400_000, 601, null, 3],
        ] as [$libelle, $montant, $min, $max, $position]) {
            $this->palier($manager, $catalogue['presta_video'], $libelle, $montant, $min, $max, $position);
        }

        foreach ([
            ['presta_evenement', 'Couverture événementielle', 350_000, 'Équipe complète, régie et captation.'],
            ['presta_infographie', 'Infographie & identité visuelle', 120_000, 'Logo, chartes et supports imprimés.'],
        ] as [$cle, $libelle, $montant, $description]) {
            $catalogue[$cle] = $this->formule($manager, $libelle, Pole::PRESTATION, TypeTarif::FORFAIT, $montant, $description);
        }

        // Formule retirée du catalogue : elle ne doit plus être proposée, mais
        // les dossiers qui l'ont figée gardent son montant.
        $retiree = $this->formule(
            $manager,
            'Ancienne formule événementiel',
            Pole::PRESTATION,
            TypeTarif::FORFAIT,
            300_000,
            null,
        );
        $retiree->setActif(false);

        return $catalogue;
    }

    // -----------------------------------------------------------------
    //  Parc
    // -----------------------------------------------------------------

    /**
     * @return list<Vehicule>
     */
    private function chargerParc(ObjectManager $manager): array
    {
        $parc = [];

        foreach ([
            ['AA-101-CI', 'Toyota', 'Corolla', CategorieVehicule::BERLINE, 5, EtatVehicule::DISPONIBLE],
            ['AA-202-CI', 'Hyundai', 'Elantra', CategorieVehicule::BERLINE, 5, EtatVehicule::DISPONIBLE],
            ['BB-303-CI', 'Toyota', 'Land Cruiser Prado', CategorieVehicule::SUV, 7, EtatVehicule::DISPONIBLE],
            ['BB-404-CI', 'Nissan', 'X-Trail', CategorieVehicule::SUV, 5, EtatVehicule::DISPONIBLE],
            ['CC-505-CI', 'Toyota', 'Hilux', CategorieVehicule::PICKUP, 5, EtatVehicule::DISPONIBLE],
            ['DD-606-CI', 'Renault', 'Master', CategorieVehicule::UTILITAIRE, 3, EtatVehicule::DISPONIBLE],
            ['EE-707-CI', 'Hyundai', 'H1', CategorieVehicule::MINIBUS, 9, EtatVehicule::DISPONIBLE],
            ['EE-808-CI', 'Toyota', 'Coaster', CategorieVehicule::MINIBUS, 30, EtatVehicule::DISPONIBLE],
            // Immobilisé : n'apparaît sur aucune page publique.
            ['FF-909-CI', 'Peugeot', 'Partner', CategorieVehicule::UTILITAIRE, 3, EtatVehicule::MAINTENANCE],
        ] as [$immatriculation, $marque, $modele, $categorie, $places, $etat]) {
            $vehicule = new Vehicule();
            $vehicule->setImmatriculation($immatriculation);
            $vehicule->setMarque($marque);
            $vehicule->setModele($modele);
            $vehicule->setCategorie($categorie);
            $vehicule->setNombrePlaces($places);
            $vehicule->setEtat($etat);

            $manager->persist($vehicule);
            $parc[] = $vehicule;
        }

        return $parc;
    }

    // -----------------------------------------------------------------
    //  Clients
    // -----------------------------------------------------------------

    /**
     * @return list<Client>
     */
    private function chargerClients(ObjectManager $manager): array
    {
        $clients = [];

        // Deux clients disposent d'un espace en ligne ; les autres sont des
        // clients de comptoir, cas le plus courant.
        foreach ([
            ['Kouassi Awa', 'Cocody Angré 7e Tranche', '+225 07 01 02 03 04', 'client@metho-services.ci', 'Kouassi', 'Awa'],
            ['N\'Guessan Paul', 'Yopougon Selmer', '+225 07 05 06 07 08', 'client2@metho-services.ci', 'N\'Guessan', 'Paul'],
        ] as [$nom, $lieu, $tel, $email, $nomUser, $prenomUser]) {
            $user = $this->compte($email, $nomUser, $prenomUser, [User::ROLE_CLIENT]);
            $manager->persist($user);

            $client = $this->client($manager, $nom, $lieu, $tel);
            $client->setEmail($email);
            $client->setUser($user);

            $clients[] = $client;
        }

        foreach ([
            ['Entreprise Sikadi', 'Treichville Zone 3', '+225 27 21 30 40 50'],
            ['Diallo Mariam', 'Marcory Résidentiel', '+225 07 09 10 11 12'],
            ['Koffi Jean-Baptiste', 'Plateau, rue du Commerce', '+225 05 13 14 15 16'],
            ['Fondation Espoir CI', 'Cocody Riviera 3', '+225 27 22 33 44 55'],
            ['Touré Aminata', 'Abobo Baoulé', '+225 01 17 18 19 20'],
            ['Groupe Ivoire Négoce', 'Zone 4, Marcory', '+225 27 21 55 66 77'],
        ] as [$nom, $lieu, $tel]) {
            $clients[] = $this->client($manager, $nom, $lieu, $tel);
        }

        return $clients;
    }

    // -----------------------------------------------------------------
    //  Dossiers — pôle Marché
    // -----------------------------------------------------------------

    /**
     * @param list<Client>                                       $clients
     * @param array<string, Formule>                             $catalogue
     * @param array{collecteurs: list<Agent>, chauffeurs: list<Agent>} $agents
     */
    private function chargerCommandes(ObjectManager $manager, array $clients, array $catalogue, array $agents): void
    {
        $collecteur = $agents['collecteurs'][0];

        // Un dossier par statut : le tableau de bord et les listes filtrées du
        // back office ont ainsi tous quelque chose à afficher.
        $commandes = [
            [$clients[0], 'marche_simple', 25_000, 'Riz 25 kg, huile 5 L, tomates fraîches, oignons',
             StatutCommandeMarche::NOUVELLE, null, []],
            [$clients[1], 'marche_famille', 60_000, 'Provisions du mois : céréales, conserves, produits frais',
             StatutCommandeMarche::PAYEE, null, []],
            [$clients[2], 'marche_simple', 40_000, 'Fournitures de bureau et consommables',
             StatutCommandeMarche::AFFECTEE, $collecteur, []],
            [$clients[3], 'marche_famille', 50_000, 'Marché de Cocody : légumes, poisson, épices',
             StatutCommandeMarche::EN_COURSE, $collecteur, [['Légumes et féculents', 12_000], ['Poisson frais', 18_000]]],
            [$clients[4], 'marche_express', 30_000, 'Course urgente : pain, lait, produits d\'hygiène',
             StatutCommandeMarche::ACHATS_TERMINES, $collecteur, [['Épicerie', 21_500]]],
            [$clients[5], 'marche_simple', 15_000, 'Fruits de saison pour réception',
             StatutCommandeMarche::EN_LIVRAISON, $collecteur, [['Fruits', 13_000]]],
            [$clients[0], 'marche_famille', 80_000, 'Grand marché mensuel du foyer',
             StatutCommandeMarche::LIVREE, $collecteur, [['Céréales', 32_000], ['Viande', 28_000], ['Divers', 15_000]]],
            // Budget dépassé : le collecteur a avancé 5 000 FCFA.
            [$clients[6], 'marche_simple', 20_000, 'Matériel de chantier léger',
             StatutCommandeMarche::LIVREE, $collecteur, [['Ciment', 15_000], ['Ferraille', 10_000]]],
            [$clients[7], 'marche_simple', 18_000, 'Commande annulée par le client',
             StatutCommandeMarche::ANNULEE, null, []],
        ];

        foreach ($commandes as $index => [$client, $cle, $budget, $liste, $statut, $agent, $depenses]) {
            $formule = $catalogue[$cle];

            $commande = new CommandeMarche($client, $this->fige($formule));
            $commande->setBudgetConfie($budget);
            $commande->setListeCourses($liste);
            $commande->setLieuLivraison((string) $client->getLieuHabitation());
            $commande->setTelephone((string) $client->getTelephonePrincipal()?->getNumero());
            $commande->setStatut($statut);

            if (null !== $agent) {
                $commande->setAgentCollecteur($agent);
            }

            if (StatutCommandeMarche::LIVREE === $statut) {
                $commande->setDateLivraison($this->jour(-$index));
            }

            foreach ($depenses as [$libelle, $montant]) {
                $depense = new DepenseMarche($libelle, $montant);
                $commande->addDepense($depense);
                $manager->persist($depense);
            }

            $manager->persist($commande);
        }
    }

    // -----------------------------------------------------------------
    //  Dossiers — pôle Prestations
    // -----------------------------------------------------------------

    /**
     * @param list<Client>                                       $clients
     * @param array<string, Formule>                             $catalogue
     * @param array{collecteurs: list<Agent>, chauffeurs: list<Agent>} $agents
     */
    private function chargerPrestations(ObjectManager $manager, array $clients, array $catalogue, array $agents): void
    {
        $agent = $agents['collecteurs'][1];

        $prestations = [
            [$clients[0], TypePrestation::REPORTAGE_PHOTO, 'presta_photo', 75_000, StatutPrestation::DEVIS,
             null, null, 7_200, []],
            [$clients[3], TypePrestation::AUDIOVISUEL, 'presta_video', 260_000, StatutPrestation::CONFIRMEE,
             null, null, 540, []],
            [$clients[5], TypePrestation::COUVERTURE_MEDIATIQUE, 'presta_evenement', 350_000, StatutPrestation::PLANIFIEE,
             $this->jour(12), 'Palais de la Culture, Treichville', null, []],
            [$clients[1], TypePrestation::REPORTAGE_PHOTO, 'presta_photo', 200_000, StatutPrestation::EN_REALISATION,
             $this->jour(2), 'Hôtel Ivoire, Cocody', 21_600, ['Sélection retouchée']],
            [$clients[6], TypePrestation::INFOGRAPHIE, 'presta_infographie', 120_000, StatutPrestation::LIVREE,
             $this->jour(-6), null, null, ['Logo vectoriel', 'Charte graphique']],
            [$clients[2], TypePrestation::EVENEMENTIEL, 'presta_evenement', 350_000, StatutPrestation::FACTUREE,
             $this->jour(-20), 'Sofitel Abidjan', null, ['Aftermovie', 'Reportage photo']],
            [$clients[7], TypePrestation::COMMUNICATION, 'presta_infographie', 120_000, StatutPrestation::ANNULEE,
             null, null, null, []],
        ];

        foreach ($prestations as [$client, $type, $cle, $montant, $statut, $date, $lieu, $duree, $livrables]) {
            $formule = $catalogue[$cle];

            $prestation = new Prestation($client, $type, $this->fige($formule, $montant));
            $prestation->setStatut($statut);

            if (null !== $date) {
                $prestation->setDatePrevue($date);
            }

            if (null !== $lieu) {
                $prestation->setLieu($lieu);
            }

            if (null !== $duree) {
                $prestation->setDureeSecondes($duree);
            }

            foreach ($livrables as $description) {
                $livrable = new Livrable($description);

                // Un dossier livré ou facturé a forcément ses pièces remises.
                if (\in_array($statut, [StatutPrestation::LIVREE, StatutPrestation::FACTUREE], true)) {
                    $livrable->setDateLivraison($this->jour(-5));
                }

                $prestation->addLivrable($livrable);
                $manager->persist($livrable);
            }

            if (StatutPrestation::EN_REALISATION === $statut) {
                $prestation->setAgentAffecte($agent);
            }

            $manager->persist($prestation);
        }
    }

    // -----------------------------------------------------------------
    //  Dossiers — pôle Location
    // -----------------------------------------------------------------

    /**
     * @param list<Client>                                       $clients
     * @param array<string, Formule>                             $catalogue
     * @param list<Vehicule>                                     $parc
     * @param array{collecteurs: list<Agent>, chauffeurs: list<Agent>} $agents
     */
    private function chargerReservations(
        ObjectManager $manager,
        array $clients,
        array $catalogue,
        array $parc,
        array $agents,
    ): void {
        $chauffeur = $agents['chauffeurs'][0];

        // Les périodes sont espacées pour qu'aucune ne se chevauche sur un même
        // véhicule : le vérificateur de disponibilité refuserait la seconde.
        $reservations = [
            [$parc[0], $clients[0], 'loc_berline', 3, 5, StatutReservation::DEMANDE, false, null],
            [$parc[1], $clients[3], 'loc_berline', 8, 10, StatutReservation::CONFIRMEE, true, 100_000],
            [$parc[2], $clients[5], 'loc_suv', 12, 16, StatutReservation::CONFIRMEE, true, 200_000],
            [$parc[3], $clients[1], 'loc_suv', 20, 22, StatutReservation::DEMANDE, false, null],
            [$parc[4], $clients[6], 'loc_berline', -2, 1, StatutReservation::EN_COURS, false, 80_000],
            [$parc[6], $clients[4], 'loc_minibus', -12, -9, StatutReservation::TERMINEE, true, 150_000],
            [$parc[7], $clients[2], 'loc_minibus', -25, -22, StatutReservation::TERMINEE, false, 150_000],
            [$parc[5], $clients[7], 'loc_berline', 30, 32, StatutReservation::ANNULEE, false, null],
        ];

        foreach ($reservations as [$vehicule, $client, $cle, $du, $au, $statut, $avecChauffeur, $caution]) {
            $formule = $catalogue[$cle];
            $periode = Periode::journees($this->jour($du), $this->jour($au));
            $jours = $periode->nombreDeJours();

            $reservation = new Reservation(
                $vehicule,
                $client,
                $periode,
                $this->fige($formule, (int) $formule->getMontant() * $jours),
            );
            $reservation->setStatut($statut);
            $reservation->setAvecChauffeur($avecChauffeur);

            if ($avecChauffeur) {
                $reservation->setChauffeur($chauffeur);
            }

            if (null !== $caution) {
                $reservation->setMontantCaution($caution);
            }

            $manager->persist($reservation);
        }
    }

    // -----------------------------------------------------------------
    //  Fabriques
    // -----------------------------------------------------------------

    /**
     * @param list<string> $roles
     */
    private function compte(string $email, string $nom, string $prenom, array $roles): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setNom($nom);
        $user->setPrenom($prenom);
        $user->setTelephone('+225 07 00 00 00 00');
        $user->setRoles($roles);
        $user->setPassword($this->hasheur->hashPassword($user, self::MOT_DE_PASSE));

        return $user;
    }

    private function client(ObjectManager $manager, string $nom, string $lieu, string $telephone): Client
    {
        $client = new Client();
        $client->setNom($nom);
        $client->setLieuHabitation($lieu.', Abidjan');
        $client->addTelephone(new ClientTelephone($telephone, 'Principal', true));

        $manager->persist($client);

        return $client;
    }

    private function formule(
        ObjectManager $manager,
        string $libelle,
        Pole $pole,
        TypeTarif $type,
        int $montant,
        ?string $description,
    ): Formule {
        $formule = new Formule();
        $formule->setLibelle($libelle);
        $formule->setPole($pole);
        $formule->setTypeTarif($type);
        $formule->setMontant($montant);

        if (null !== $description) {
            $formule->setDescription($description);
        }

        $manager->persist($formule);

        return $formule;
    }

    private function palier(
        ObjectManager $manager,
        Formule $formule,
        string $libelle,
        int $montant,
        int $min,
        ?int $max,
        int $position,
    ): void {
        $palier = new PalierTarifaire();
        $palier->setLibelle($libelle);
        $palier->setMontant($montant);
        $palier->setValeurMin($min);
        $palier->setValeurMax($max);
        $palier->setPosition($position);

        $formule->addPalier($palier);
        $manager->persist($palier);
    }

    /**
     * Montant figé tel que le produirait le tarificateur : le lien vers la
     * formule est conservé, mais c'est la copie du montant qui fait foi.
     */
    private function fige(Formule $formule, ?int $montant = null): MontantFige
    {
        return new MontantFige(
            $montant ?? (int) $formule->getMontant(),
            (string) $formule->getLibelle(),
            $formule->getId(),
        );
    }

    private function jour(int $decalage): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('today midnight'))->modify(sprintf('%+d days', $decalage));
    }
}
