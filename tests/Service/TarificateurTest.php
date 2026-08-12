<?php

namespace App\Tests\Service;

use App\Entity\Formule;
use App\Entity\PalierTarifaire;
use App\Enum\Pole;
use App\Enum\TypeTarif;
use App\Exception\TarifNonConfigureException;
use App\Service\Tarificateur;
use PHPUnit\Framework\TestCase;

/**
 * Le point névralgique testé ici est la garantie d'historisation : un montant
 * figé ne doit jamais bouger, quoi qu'il advienne ensuite de la formule.
 */
class TarificateurTest extends TestCase
{
    private Tarificateur $tarificateur;

    protected function setUp(): void
    {
        $this->tarificateur = new Tarificateur();
    }

    public function testMontantDeBaseSansPalier(): void
    {
        $formule = $this->formule(15000);

        $this->assertSame(15000, $this->tarificateur->montantActuel($formule));
    }

    public function testLePalierPrimeSurLeMontantDeBase(): void
    {
        $formule = $this->formule(15000, TypeTarif::PAR_DUREE);
        $palier = $this->palier($formule, '1 min 30', 17000, 61, 90);

        $this->assertSame(17000, $this->tarificateur->montantActuel($formule, $palier));
    }

    public function testSelectionDuPalierParLaDuree(): void
    {
        $formule = $this->formule(15000, TypeTarif::PAR_DUREE);
        $this->palier($formule, '1 min', 12000, 0, 60);
        $this->palier($formule, '1 min 30', 17000, 61, 90);
        $this->palier($formule, '3 min', 30000, 91, 180);

        $this->assertSame(12000, $this->tarificateur->montantPourValeur($formule, 45));
        $this->assertSame(17000, $this->tarificateur->montantPourValeur($formule, 90));
        $this->assertSame(30000, $this->tarificateur->montantPourValeur($formule, 150));
    }

    public function testValeurHorsPalierRetombeSurLeMontantDeBase(): void
    {
        $formule = $this->formule(15000, TypeTarif::PAR_DUREE);
        $this->palier($formule, '1 min', 12000, 0, 60);

        $this->assertNull($this->tarificateur->palierPour($formule, 600));
        $this->assertSame(15000, $this->tarificateur->montantPourValeur($formule, 600));
    }

    public function testUnPalierDesactiveNEstPasSelectionne(): void
    {
        $formule = $this->formule(15000, TypeTarif::PAR_DUREE);
        $this->palier($formule, '1 min', 12000, 0, 60)->setActif(false);

        $this->assertNull($this->tarificateur->palierPour($formule, 30));
        $this->assertSame(15000, $this->tarificateur->montantPourValeur($formule, 30));
    }

    /**
     * Cœur de l'exigence : une commande déjà passée conserve son montant.
     */
    public function testUnMontantFigeSurvitAuChangementDeTarif(): void
    {
        $formule = $this->formule(15000);

        $fige = $this->tarificateur->figer($formule);
        $this->assertSame(15000, $fige->getMontant());

        // Le tarif augmente après coup.
        $formule->setMontant(25000);

        $this->assertSame(15000, $fige->getMontant(), 'Le montant figé ne doit pas suivre la formule.');
        $this->assertSame(25000, $this->tarificateur->montantActuel($formule));
    }

    public function testUnMontantFigeSurvitALaDesactivationDeLaFormule(): void
    {
        $formule = $this->formule(15000);
        $fige = $this->tarificateur->figer($formule);

        $formule->setActif(false);

        $this->assertSame(15000, $fige->getMontant());
    }

    public function testUnMontantFigeSurvitAuRenommageDeLaFormule(): void
    {
        $formule = $this->formule(15000);
        $fige = $this->tarificateur->figer($formule);

        $formule->setLibelle('Nouveau nom commercial');

        $this->assertSame('Reportage audiovisuel', $fige->getLibelle());
    }

    public function testLeLibelleFigeReprendLaFormuleEtLePalier(): void
    {
        $formule = $this->formule(15000, TypeTarif::PAR_DUREE);
        $palier = $this->palier($formule, '1 min 30', 17000, 61, 90);

        $this->assertSame(
            'Reportage audiovisuel — 1 min 30',
            $this->tarificateur->figer($formule, $palier)->getLibelle(),
        );
    }

    public function testUneFormuleDesactiveeNePeutPlusEtreAppliquee(): void
    {
        $formule = $this->formule(15000)->setActif(false);

        $this->expectException(TarifNonConfigureException::class);
        $this->tarificateur->figer($formule);
    }

    public function testUnPalierDesactiveNePeutPlusEtreApplique(): void
    {
        $formule = $this->formule(15000, TypeTarif::PAR_DUREE);
        $palier = $this->palier($formule, '1 min', 12000, 0, 60)->setActif(false);

        $this->expectException(TarifNonConfigureException::class);
        $this->tarificateur->figer($formule, $palier);
    }

    public function testUnPalierEtrangerEstRefuse(): void
    {
        $formule = $this->formule(15000, TypeTarif::PAR_DUREE);
        $autre = $this->formule(9000, TypeTarif::PAR_DUREE);
        $palier = $this->palier($autre, 'Palier voisin', 5000, 0, 10);

        $this->expectException(TarifNonConfigureException::class);
        $this->tarificateur->montantActuel($formule, $palier);
    }

    /**
     * Aucun repli silencieux sur zéro : un paramétrage incomplet doit être vu.
     */
    public function testAucunMontantConfigureLeveUneException(): void
    {
        $formule = (new Formule())
            ->setLibelle('Formule incomplète')
            ->setPole(Pole::PRESTATION)
            ->setTypeTarif(TypeTarif::FORFAIT)
        ;

        $this->expectException(TarifNonConfigureException::class);
        $this->tarificateur->montantActuel($formule);
    }

    public function testUnPalierSansBornesNEstJamaisSelectionneAutomatiquement(): void
    {
        $formule = $this->formule(15000, TypeTarif::PAR_OPTION);
        $this->palier($formule, 'Option sur devis', 40000, null, null);

        $this->assertNull($this->tarificateur->palierPour($formule, 1));
    }

    // ---------------------------------------------------------------------
    // Location : la formule « par jour » est la seule à se multiplier
    // ---------------------------------------------------------------------

    public function testUneFormuleParJourEstMultipliseParLaDuree(): void
    {
        $formule = $this->formule(30000, TypeTarif::PAR_JOUR);

        $this->assertSame(30000, $this->tarificateur->montantPourJours($formule, 1));
        $this->assertSame(90000, $this->tarificateur->montantPourJours($formule, 3));
    }

    public function testLeMontantFigeDUneLocationPorteLeTotalEtLaDuree(): void
    {
        $fige = $this->tarificateur->figerPourJours($this->formule(30000, TypeTarif::PAR_JOUR), 3);

        $this->assertSame(90000, $fige->getMontant());
        $this->assertStringContainsString('3 jours', $fige->getLibelle());
    }

    public function testUnForfaitNEstPasMultiplieParLaDuree(): void
    {
        $formule = $this->formule(50000, TypeTarif::FORFAIT);

        $this->assertSame(50000, $this->tarificateur->montantPourJours($formule, 4));
        $this->assertSame(50000, $this->tarificateur->figerPourJours($formule, 4)->getMontant());
    }

    /**
     * Pour une formule à paliers, la durée sert de valeur mesurée : c'est le
     * palier qui donne le prix, sans multiplication.
     */
    public function testUneFormuleAPaliersSelectionneLePalierCouvrantLaDuree(): void
    {
        $formule = $this->formule(20000, TypeTarif::PAR_OPTION);
        $this->palier($formule, 'Semaine', 120000, 7, 14);

        $this->assertSame(120000, $this->tarificateur->montantPourJours($formule, 7));
        $this->assertSame(20000, $this->tarificateur->montantPourJours($formule, 2));
    }

    public function testUneDureeNulleEstRefusee(): void
    {
        $this->expectException(TarifNonConfigureException::class);
        $this->tarificateur->montantPourJours($this->formule(30000, TypeTarif::PAR_JOUR), 0);
    }

    public function testUneFormuleDesactiveeNEstPasApplicableALaLocation(): void
    {
        $formule = $this->formule(30000, TypeTarif::PAR_JOUR)->setActif(false);

        $this->expectException(TarifNonConfigureException::class);
        $this->tarificateur->figerPourJours($formule, 2);
    }

    private function formule(int $montant, TypeTarif $type = TypeTarif::FORFAIT): Formule
    {
        return (new Formule())
            ->setLibelle('Reportage audiovisuel')
            ->setPole(Pole::PRESTATION)
            ->setTypeTarif($type)
            ->setMontant($montant)
        ;
    }

    private function palier(Formule $formule, string $libelle, int $montant, ?int $min, ?int $max): PalierTarifaire
    {
        $palier = (new PalierTarifaire())
            ->setLibelle($libelle)
            ->setMontant($montant)
            ->setValeurMin($min)
            ->setValeurMax($max)
        ;

        $formule->addPalier($palier);

        return $palier;
    }
}
