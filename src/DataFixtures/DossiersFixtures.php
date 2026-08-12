<?php

namespace App\DataFixtures;

use App\Entity\Agent;
use App\Entity\ArticleCommande;
use App\Entity\Client;
use App\Entity\CommandeMarche;
use App\Entity\DepenseMarche;
use App\Entity\Formule;
use App\Entity\Livrable;
use App\Entity\MontantFige;
use App\Entity\Periode;
use App\Entity\Prestation;
use App\Entity\Reservation;
use App\Entity\Vehicule;
use App\Enum\StatutArticle;
use App\Enum\StatutCommandeMarche;
use App\Enum\StatutPrestation;
use App\Enum\StatutReservation;
use App\Enum\TypePrestation;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;

/**
 * Dossiers des trois pôles : réservations, commandes Marché, prestations.
 *
 * Chaque dossier occupe un statut différent, et ce n'est pas un hasard : les
 * tests de workflow ont besoin d'un point de départ à chaque étape du cycle
 * de vie, sans avoir à parcourir toutes les transitions précédentes pour y
 * arriver.
 *
 * Les statuts sont posés directement, sans passer par le workflow. C'est
 * assumé : une fixture décrit un état, elle ne rejoue pas l'histoire qui y a
 * mené. Les transitions, elles, sont l'objet des tests — pas du jeu de
 * données.
 *
 * Les périodes sont exprimées en jours autour du pivot de JeuDeDonnees, afin
 * qu'un test puisse construire un créneau dont il sait avec certitude s'il
 * chevauche ceux du jeu.
 */
final class DossiersFixtures extends Fixture implements DependentFixtureInterface, FixtureGroupInterface
{
    /**
     * Jeu de la suite de tests : les assertions portent sur ses valeurs exactes.
     * Le jeu de démonstration vit à part, dans le groupe « demo ».
     *
     * @return list<string>
     */
    public static function getGroups(): array
    {
        return ['test'];
    }

    public function load(ObjectManager $manager): void
    {
        $principal = $this->getReference(JeuDeDonnees::CLIENT_PRINCIPAL, Client::class);
        $comptoir = $this->getReference(JeuDeDonnees::CLIENT_DE_COMPTOIR, Client::class);
        $collecteur = $this->getReference(JeuDeDonnees::AGENT_COLLECTEUR, Agent::class);
        $chauffeur = $this->getReference(JeuDeDonnees::AGENT_CHAUFFEUR, Agent::class);

        $this->chargerReservations($manager, $principal, $comptoir, $chauffeur);
        $this->chargerCommandes($manager, $principal, $comptoir, $collecteur);
        $this->chargerPrestations($manager, $principal);

        $manager->flush();
    }

    public function getDependencies(): array
    {
        return [
            ComptesFixtures::class,
            ClientsFixtures::class,
            CatalogueFixtures::class,
            ParcFixtures::class,
        ];
    }

    // -----------------------------------------------------------------
    //  Pôle Location
    // -----------------------------------------------------------------

    private function chargerReservations(
        ObjectManager $manager,
        Client $principal,
        Client $comptoir,
        Agent $chauffeur,
    ): void {
        $formule = $this->getReference(JeuDeDonnees::FORMULE_LOCATION_JOUR, Formule::class);
        $vehiculeReserve = $this->getReference(JeuDeDonnees::VEHICULE_RESERVE, Vehicule::class);
        $vehiculeLibre = $this->getReference(JeuDeDonnees::VEHICULE_LIBRE, Vehicule::class);

        // Réservation ferme : c'est elle qui immobilise VEHICULE_RESERVE.
        // Du jour +10 au jour +12 inclus, soit trois journées facturées.
        $ferme = new Reservation(
            $vehiculeReserve,
            $principal,
            Periode::journees(JeuDeDonnees::jour(10), JeuDeDonnees::jour(12)),
            $this->tarif($formule, 3 * JeuDeDonnees::TARIF_LOCATION_JOUR),
        );
        $ferme->setStatut(StatutReservation::CONFIRMEE);
        $ferme->setAvecChauffeur(true);
        $ferme->setChauffeur($chauffeur);
        $ferme->setMontantCaution(100_000);
        $this->addReference(JeuDeDonnees::RESERVATION_FERME, $ferme);
        $manager->persist($ferme);

        // Demande sur le même véhicule et le même créneau : elle n'immobilise
        // rien, et doit remonter comme concurrente et non comme conflit.
        $demande = new Reservation(
            $vehiculeReserve,
            $principal,
            Periode::journees(JeuDeDonnees::jour(10), JeuDeDonnees::jour(11)),
            $this->tarif($formule, 2 * JeuDeDonnees::TARIF_LOCATION_JOUR),
        );
        $this->addReference(JeuDeDonnees::RESERVATION_DEMANDE, $demande);
        $manager->persist($demande);

        // Dossier d'un autre client : témoin de cloisonnement pour l'espace
        // client. Sur le véhicule libre, à une période qui ne croise rien.
        $autrui = new Reservation(
            $vehiculeLibre,
            $comptoir,
            Periode::journees(JeuDeDonnees::jour(40), JeuDeDonnees::jour(41)),
            $this->tarif($formule, 2 * JeuDeDonnees::TARIF_LOCATION_JOUR),
        );
        $autrui->setStatut(StatutReservation::CONFIRMEE);
        $this->addReference(JeuDeDonnees::RESERVATION_AUTRUI, $autrui);
        $manager->persist($autrui);
    }

    // -----------------------------------------------------------------
    //  Pôle Marché
    // -----------------------------------------------------------------

    private function chargerCommandes(
        ObjectManager $manager,
        Client $principal,
        Client $comptoir,
        Agent $collecteur,
    ): void {
        $formule = $this->getReference(JeuDeDonnees::FORMULE_FRAIS_MARCHE, Formule::class);

        // Commande neuve : point de départ du parcours nominal.
        $nouvelle = $this->commande($principal, $formule, 30_000, 'Riz 25 kg, huile 5 L, tomates');
        $this->addReference(JeuDeDonnees::COMMANDE_NOUVELLE, $nouvelle);
        $manager->persist($nouvelle);

        // Commande en cours de course, budget partiellement consommé :
        // 50 000 confiés, 30 000 dépensés, donc 20 000 de monnaie à rendre.
        $enCourse = $this->commande(
            $principal,
            $formule,
            JeuDeDonnees::BUDGET_EN_COURSE,
            'Provisions du mois',
        );
        $enCourse->setStatut(StatutCommandeMarche::EN_COURSE);
        $enCourse->setAgentCollecteur($collecteur);
        $cereales = $this->depense($manager, $enCourse, 'Céréales et féculents', 12_000);
        $this->depense($manager, $enCourse, 'Produits frais', 18_000);

        // La liste découpée en lignes : un article soldé par une dépense, un
        // encore à acheter, un introuvable au marché. Les trois états.
        $this->article($manager, $enCourse, 'Riz Papillon', 1, 'sac de 25 kg', 22_000, depense: $cereales);
        $this->article($manager, $enCourse, 'Huile Dinor', 2, 'bidon de 5 L', 7_200);
        $this->article(
            $manager,
            $enCourse,
            'Poisson braisé',
            3,
            prixUnitaire: 2_500,
            statut: StatutArticle::INTROUVABLE,
        );

        $this->addReference(JeuDeDonnees::COMMANDE_EN_COURSE, $enCourse);
        $manager->persist($enCourse);

        // Budget dépassé : 20 000 confiés, 25 000 dépensés. Le collecteur a
        // avancé 5 000, qui restent dus par le client — et la monnaie à rendre
        // est nulle, pas négative.
        $depassement = $this->commande(
            $principal,
            $formule,
            JeuDeDonnees::BUDGET_EN_DEPASSEMENT,
            'Matériel de chantier',
        );
        $depassement->setStatut(StatutCommandeMarche::LIVREE);
        $depassement->setAgentCollecteur($collecteur);
        $depassement->setDateLivraison(JeuDeDonnees::jour(-1));
        $this->depense($manager, $depassement, 'Ciment', 15_000);
        $this->depense($manager, $depassement, 'Ferraille', 10_000);
        $this->addReference(JeuDeDonnees::COMMANDE_EN_DEPASSEMENT, $depassement);
        $manager->persist($depassement);

        // Annulée : ne doit produire aucun revenu, malgré des frais figés.
        $annulee = $this->commande($principal, $formule, 15_000, 'Commande abandonnée');
        $annulee->setStatut(StatutCommandeMarche::ANNULEE);
        $this->addReference(JeuDeDonnees::COMMANDE_ANNULEE, $annulee);
        $manager->persist($annulee);

        // Témoin de cloisonnement.
        $autrui = $this->commande($comptoir, $formule, 80_000, 'Fournitures de bureau');
        $autrui->setStatut(StatutCommandeMarche::PAYEE);
        $this->addReference(JeuDeDonnees::COMMANDE_AUTRUI, $autrui);
        $manager->persist($autrui);
    }

    // -----------------------------------------------------------------
    //  Pôle Prestations
    // -----------------------------------------------------------------

    private function chargerPrestations(ObjectManager $manager, Client $principal): void
    {
        $formule = $this->getReference(JeuDeDonnees::FORMULE_REPORTAGE, Formule::class);

        $devis = new Prestation(
            $principal,
            TypePrestation::REPORTAGE_PHOTO,
            $this->tarif($formule, 75_000),
        );
        $devis->setDureeSecondes(7_200);
        $this->addReference(JeuDeDonnees::PRESTATION_DEVIS, $devis);
        $manager->persist($devis);

        // Déjà en réalisation, avec une date et un lieu : la livraison exige
        // que tous les livrables soient remis, ce qu'un test vérifie.
        $enRealisation = new Prestation(
            $principal,
            TypePrestation::COUVERTURE_MEDIATIQUE,
            $this->tarif($formule, 200_000),
        );
        $enRealisation->setStatut(StatutPrestation::EN_REALISATION);
        $enRealisation->setDatePrevue(JeuDeDonnees::jour(5));
        $enRealisation->setLieu('Palais de la Culture, Abidjan');
        // Volontairement **sans livrable** : les tests de parcours y déposent
        // les leurs pour éprouver la règle « on ne livre que tout remis ».
        // Un livrable préexistant la ferait échouer avant qu'ils commencent.
        $this->addReference(JeuDeDonnees::PRESTATION_EN_REALISATION, $enRealisation);
        $manager->persist($enRealisation);

        // Planifiée : le repère intermédiaire de la frise du client, et le
        // seul état où une date est connue sans que rien ne soit commencé.
        // Son livrable est annoncé mais pas encore produit : l'espace client
        // doit l'afficher « à venir » et refuser de le servir.
        $planifiee = new Prestation(
            $principal,
            TypePrestation::INFOGRAPHIE,
            $this->tarif($formule, 45_000),
        );
        $planifiee->setStatut(StatutPrestation::PLANIFIEE);
        $planifiee->setDatePrevue(JeuDeDonnees::jour(8));
        $planifiee->setLieu('Cocody, Abidjan');

        $aVenir = new Livrable('Affiche A2, fichier imprimeur');
        $planifiee->addLivrable($aVenir);
        $manager->persist($aVenir);

        $this->addReference(JeuDeDonnees::PRESTATION_PLANIFIEE, $planifiee);
        $manager->persist($planifiee);

        // Livrée, tous livrables remis : le dernier repère de la frise, et le
        // seul dossier depuis lequel le client peut réellement télécharger.
        $livree = new Prestation(
            $principal,
            TypePrestation::REPORTAGE_PHOTO,
            $this->tarif($formule, 120_000),
        );
        $livree->setStatut(StatutPrestation::LIVREE);
        $livree->setDatePrevue(JeuDeDonnees::jour(-6));
        $livree->setLieu('Riviera Golf, Abidjan');

        foreach (['Sélection HD, 120 photos' => 'selection-hd.zip', 'Tirages, planche contact' => 'planche.pdf'] as $description => $fichier) {
            $piece = (new Livrable($description))
                ->setFichier('2026/08/'.$fichier)
                ->marquerLivre(JeuDeDonnees::jour(-2))
            ;
            $livree->addLivrable($piece);
            $manager->persist($piece);
        }

        $this->addReference(JeuDeDonnees::PRESTATION_LIVREE, $livree);
        $manager->persist($livree);
    }

    // -----------------------------------------------------------------
    //  Fabriques
    // -----------------------------------------------------------------

    private function commande(
        Client $client,
        Formule $formule,
        int $budget,
        string $listeCourses,
    ): CommandeMarche {
        $commande = new CommandeMarche($client, $this->tarif($formule, JeuDeDonnees::FRAIS_SERVICE));
        $commande->setBudgetConfie($budget);
        $commande->setListeCourses($listeCourses);
        $commande->setLieuLivraison($client->getLieuHabitation() ?? 'Abidjan');
        $commande->setTelephone('+225 07 00 00 00 01');

        return $commande;
    }

    private function depense(
        ObjectManager $manager,
        CommandeMarche $commande,
        string $libelle,
        int $montant,
    ): DepenseMarche {
        $depense = new DepenseMarche($libelle, $montant);
        $commande->addDepense($depense);
        $manager->persist($depense);

        return $depense;
    }

    /**
     * Une ligne de la liste de courses.
     *
     * `$depense` rattachée bascule l'article en « acheté » — c'est la seule
     * façon de l'y mettre, un article ne se déclare pas payé à la main (voir
     * App\Entity\ArticleCommande).
     */
    private function article(
        ObjectManager $manager,
        CommandeMarche $commande,
        string $libelle,
        int $quantite,
        ?string $unite = null,
        ?int $prixUnitaire = null,
        ?DepenseMarche $depense = null,
        ?StatutArticle $statut = null,
    ): ArticleCommande {
        $article = (new ArticleCommande())
            ->setLibelle($libelle)
            ->setQuantite($quantite)
            ->setUnite($unite)
            ->setPrixUnitaireEstime($prixUnitaire)
        ;

        $commande->addArticle($article);

        if (null !== $depense) {
            $article->setDepense($depense);
        } elseif (null !== $statut) {
            $article->setStatut($statut);
        }

        $manager->persist($article);

        return $article;
    }

    /**
     * Montant figé tel que le produirait le tarificateur : le lien vers la
     * formule est conservé, mais c'est bien la copie du montant qui fait foi.
     */
    private function tarif(Formule $formule, int $montant): MontantFige
    {
        return new MontantFige(
            $montant,
            (string) $formule->getLibelle(),
            $formule->getId(),
        );
    }
}
