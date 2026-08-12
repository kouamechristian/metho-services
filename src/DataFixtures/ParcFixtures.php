<?php

namespace App\DataFixtures;

use App\Entity\Vehicule;
use App\Enum\CategorieVehicule;
use App\Enum\EtatVehicule;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Persistence\ObjectManager;

/**
 * Parc de véhicules.
 *
 * Trois véhicules, chacun pour une raison :
 *
 *  • VEHICULE_LIBRE ne porte aucune réservation — il est le témoin positif,
 *    disponible sur n'importe quelle période ;
 *  • VEHICULE_RESERVE porte la réservation ferme du jeu, et doit être refusé
 *    sur ce créneau mais accepté ailleurs ;
 *  • VEHICULE_EN_MAINTENANCE est immobilisé indépendamment de toute
 *    réservation : aucune période ne le rend engageable.
 *
 * Aucun véhicule n'est laissé à l'état LOUE : cet état décrit le présent et
 * ne dit rien des périodes à venir, ce sont les réservations qui les portent.
 */
final class ParcFixtures extends Fixture implements FixtureGroupInterface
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
        $libre = $this->vehicule(
            JeuDeDonnees::VEHICULE_LIBRE_IMMAT,
            'Toyota',
            'Corolla',
            CategorieVehicule::BERLINE,
            5,
        );
        $this->addReference(JeuDeDonnees::VEHICULE_LIBRE, $libre);
        $manager->persist($libre);

        $reserve = $this->vehicule(
            JeuDeDonnees::VEHICULE_RESERVE_IMMAT,
            'Toyota',
            'Hilux',
            CategorieVehicule::PICKUP,
            5,
        );
        $this->addReference(JeuDeDonnees::VEHICULE_RESERVE, $reserve);
        $manager->persist($reserve);

        $enMaintenance = $this->vehicule(
            JeuDeDonnees::VEHICULE_MAINTENANCE_IMMAT,
            'Hyundai',
            'H1',
            CategorieVehicule::MINIBUS,
            9,
        );
        $enMaintenance->setEtat(EtatVehicule::MAINTENANCE);
        $this->addReference(JeuDeDonnees::VEHICULE_EN_MAINTENANCE, $enMaintenance);
        $manager->persist($enMaintenance);

        $manager->flush();
    }

    private function vehicule(
        string $immatriculation,
        string $marque,
        string $modele,
        CategorieVehicule $categorie,
        int $places,
    ): Vehicule {
        $vehicule = new Vehicule();
        $vehicule->setImmatriculation($immatriculation);
        $vehicule->setMarque($marque);
        $vehicule->setModele($modele);
        $vehicule->setCategorie($categorie);
        $vehicule->setNombrePlaces($places);

        return $vehicule;
    }
}
