<?php

namespace App\DataFixtures;

use App\Entity\Formule;
use App\Entity\PalierTarifaire;
use App\Enum\Pole;
use App\Enum\TypeTarif;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Persistence\ObjectManager;

/**
 * Grille tarifaire.
 *
 * Une formule par pôle, plus une formule retirée du catalogue. Cette dernière
 * n'est pas un détail décoratif : elle vérifie deux règles opposées. Le
 * catalogue public ne doit plus la proposer ; les dossiers qui l'ont figée
 * doivent conserver son montant intact (voir docs/tarification.md).
 *
 * La formule « reportage » porte des paliers pour couvrir le tarif à la durée,
 * dont le calcul diffère du forfait.
 */
final class CatalogueFixtures extends Fixture implements FixtureGroupInterface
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
        // Frais de service du pôle Marché : un forfait, l'unique revenu de
        // l'agence sur une commande.
        $fraisMarche = $this->formule(
            'Frais de service — course simple',
            Pole::MARCHE,
            TypeTarif::FORFAIT,
            JeuDeDonnees::FRAIS_SERVICE,
        );
        $this->addReference(JeuDeDonnees::FORMULE_FRAIS_MARCHE, $fraisMarche);
        $manager->persist($fraisMarche);

        // Location facturée à la journée entamée.
        $locationJour = $this->formule(
            'Location berline — par jour',
            Pole::LOCATION,
            TypeTarif::PAR_JOUR,
            JeuDeDonnees::TARIF_LOCATION_JOUR,
        );
        $this->addReference(JeuDeDonnees::FORMULE_LOCATION_JOUR, $locationJour);
        $manager->persist($locationJour);

        // Reportage photo facturé à la durée : trois paliers contigus, dont
        // le dernier est ouvert (pas de borne haute).
        $reportage = $this->formule(
            'Reportage photo',
            Pole::PRESTATION,
            TypeTarif::PAR_DUREE,
            75_000,
        );

        // Les bornes d'un palier sont **inclusives des deux côtés** (voir
        // PalierTarifaire::couvre()). Deux paliers ne peuvent donc pas
        // partager une borne : 7 200 appartient au premier, le second démarre
        // à 7 201. Une grille qui se recouvrirait serait refusée à la
        // validation, et le catalogue deviendrait inutilisable.
        foreach ([
            ['Jusqu\'à 2 heures', 75_000, 0, 7_200, 1],
            ['De 2 à 5 heures', 120_000, 7_201, 18_000, 2],
            ['Journée entière', 200_000, 18_001, null, 3],
        ] as [$libelle, $montant, $min, $max, $position]) {
            $palier = new PalierTarifaire();
            $palier->setLibelle($libelle);
            $palier->setMontant($montant);
            $palier->setValeurMin($min);
            $palier->setValeurMax($max);
            $palier->setPosition($position);
            $reportage->addPalier($palier);
            $manager->persist($palier);
        }

        $this->addReference(JeuDeDonnees::FORMULE_REPORTAGE, $reportage);
        $manager->persist($reportage);

        // Retirée du catalogue : ne doit plus être proposée nulle part.
        $retiree = $this->formule(
            'Ancienne formule événementiel',
            Pole::PRESTATION,
            TypeTarif::FORFAIT,
            300_000,
        );
        $retiree->setActif(false);
        $this->addReference(JeuDeDonnees::FORMULE_RETIREE, $retiree);
        $manager->persist($retiree);

        $manager->flush();
    }

    private function formule(string $libelle, Pole $pole, TypeTarif $type, int $montant): Formule
    {
        $formule = new Formule();
        $formule->setLibelle($libelle);
        $formule->setPole($pole);
        $formule->setTypeTarif($type);
        $formule->setMontant($montant);

        return $formule;
    }
}
