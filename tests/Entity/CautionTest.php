<?php

namespace App\Tests\Entity;

use App\Entity\Caution;
use App\Entity\Reservation;
use App\Enum\StatutCaution;
use App\Enum\StatutReservation;
use PHPUnit\Framework\TestCase;

/**
 * La caution est l'argent du client, détenu le temps de la location. Le point
 * critique couvert ici est qu'aucune somme ne peut disparaître : ce qui est
 * consigné est toujours soit rendu, soit retenu avec un motif.
 */
class CautionTest extends TestCase
{
    public function testUneCautionDemandeeEstConsigneeParDefaut(): void
    {
        $caution = new Caution(50000);

        $this->assertTrue($caution->estDemandee());
        $this->assertSame(StatutCaution::CONSIGNEE, $caution->getStatut());
        $this->assertFalse($caution->estReglee());
        $this->assertSame(0, $caution->montantRestitue(), 'Rien n\'est rendu tant qu\'elle est consignée.');
    }

    public function testUneLocationPeutNeDemanderAucuneCaution(): void
    {
        $aucune = new Caution();

        $this->assertFalse($aucune->estDemandee());
        $this->assertNull($aucune->getStatut());
        $this->assertFalse($aucune->estReglee());
        $this->assertSame('aucune caution', (string) $aucune);
        // Un montant nul n'est pas une caution.
        $this->assertFalse((new Caution(0))->estDemandee());
    }

    public function testUneRestitutionRendLaTotalite(): void
    {
        $reglee = (new Caution(50000))->restituer();

        $this->assertSame(StatutCaution::RESTITUEE, $reglee->getStatut());
        $this->assertTrue($reglee->estReglee());
        $this->assertSame(50000, $reglee->montantRestitue());
        $this->assertNull($reglee->getMontantRetenu());
        $this->assertNotNull($reglee->getDateReglement());
    }

    public function testUneRetenueTotaleNeRendRien(): void
    {
        $retenue = (new Caution(50000))->retenir(null, 'Véhicule accidenté');

        $this->assertSame(StatutCaution::RETENUE, $retenue->getStatut());
        $this->assertSame(50000, $retenue->getMontantRetenu());
        $this->assertSame(0, $retenue->montantRestitue());
        $this->assertFalse($retenue->estPartielle());
        $this->assertSame('Véhicule accidenté', $retenue->getMotif());
    }

    public function testUneRetenuePartielleLaisseLeSoldeAuClient(): void
    {
        $retenue = (new Caution(50000))->retenir(20000, 'Carburant manquant');

        $this->assertSame(20000, $retenue->getMontantRetenu());
        $this->assertSame(30000, $retenue->montantRestitue());
        $this->assertTrue($retenue->estPartielle());
    }

    /**
     * Aucune somme ne se perd ni ne s'invente : retenu + rendu = consigné.
     */
    public function testLaSommeRetenueEtLaSommeRendueEpuisentLaCaution(): void
    {
        foreach ([0, 1, 12345, 49999, 50000] as $retenu) {
            $caution = (new Caution(50000))->retenir($retenu, 'Motif');

            $this->assertSame(
                50000,
                (int) $caution->getMontantRetenu() + $caution->montantRestitue(),
                sprintf('Retenue de %d : le compte doit être juste.', $retenu),
            );
        }
    }

    public function testUneRetenueNePeutPasDepasserLaCautionNiEtreNegative(): void
    {
        $this->assertSame(50000, (new Caution(50000))->retenir(80000)->getMontantRetenu());
        $this->assertSame(0, (new Caution(50000))->retenir(-10)->getMontantRetenu());
    }

    public function testChangerLeMontantRemetLaCautionAlEtatConsigne(): void
    {
        $reglee = (new Caution(50000))->restituer();
        $modifiee = $reglee->avecMontant(80000);

        $this->assertSame(80000, $modifiee->getMontant());
        $this->assertSame(StatutCaution::CONSIGNEE, $modifiee->getStatut());
        $this->assertNull($modifiee->getDateReglement());
        // L'objet-valeur est immuable : l'original n'a pas bougé.
        $this->assertSame(50000, $reglee->getMontant());
        $this->assertSame(StatutCaution::RESTITUEE, $reglee->getStatut());
    }

    public function testUnMontantInchangeConserveLEtatDeLaCaution(): void
    {
        $reglee = (new Caution(50000))->restituer();

        $this->assertSame($reglee, $reglee->avecMontant(50000));
    }

    // ---------------------------------------------------------------------
    // Règles portées par la réservation
    // ---------------------------------------------------------------------

    public function testLaCautionNEstSoldableQuUneFoisLaLocationClose(): void
    {
        $reservation = (new Reservation())->setMontantCaution(50000);

        foreach ([StatutReservation::DEMANDE, StatutReservation::CONFIRMEE, StatutReservation::EN_COURS] as $statut) {
            $reservation->setStatut($statut);
            $this->assertFalse(
                $reservation->cautionEstSoldable(),
                sprintf('Au statut « %s », la caution reste consignée.', $statut->libelle()),
            );
        }

        foreach ([StatutReservation::TERMINEE, StatutReservation::ANNULEE] as $statut) {
            $reservation->setStatut($statut);
            $this->assertTrue($reservation->cautionEstSoldable());
        }
    }

    public function testUneCautionDejaRegleeNEstPlusSoldable(): void
    {
        $reservation = (new Reservation())
            ->setMontantCaution(50000)
            ->setStatut(StatutReservation::TERMINEE)
        ;

        $this->assertTrue($reservation->cautionEstSoldable());

        $reservation->restituerCaution();
        $this->assertFalse($reservation->cautionEstSoldable(), 'Une caution ne se règle pas deux fois.');
    }

    public function testUneReservationSansCautionNARienASolder(): void
    {
        $reservation = (new Reservation())->setStatut(StatutReservation::TERMINEE);

        $this->assertFalse($reservation->aUneCaution());
        $this->assertFalse($reservation->cautionEstSoldable());
    }

    public function testLaRetenueEstReporteeSurLaReservation(): void
    {
        $reservation = (new Reservation())
            ->setMontantCaution(50000)
            ->setStatut(StatutReservation::TERMINEE)
        ;

        $reservation->retenirCaution(15000, 'Rétroviseur cassé');

        $this->assertSame(15000, $reservation->getCaution()->getMontantRetenu());
        $this->assertSame(35000, $reservation->getCaution()->montantRestitue());
        $this->assertSame('Rétroviseur cassé', $reservation->getCaution()->getMotif());
    }

    public function testLeNumeroDeContratEstStableEtLisible(): void
    {
        $reservation = new Reservation();
        $reflexion = new \ReflectionProperty(Reservation::class, 'id');
        $reflexion->setValue($reservation, 12);

        $this->assertSame(
            sprintf('CL-%s-00012', $reservation->getDateCreation()->format('Y')),
            $reservation->getNumeroContrat(),
        );
        $this->assertSame($reservation->getNumeroContrat(), $reservation->getNumeroContrat());
    }
}
