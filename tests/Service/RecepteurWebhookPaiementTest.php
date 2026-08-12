<?php

namespace App\Tests\Service;

use App\Entity\Client;
use App\Entity\MontantFige;
use App\Entity\Paiement;
use App\Entity\Prestation;
use App\Enum\MoyenPaiement;
use App\Enum\StatutPaiement;
use App\Enum\TypePaiement;
use App\Enum\TypePrestation;
use App\Exception\SignatureWebhookInvalideException;
use App\Passerelle\EvenementPaiement;
use App\Passerelle\PaymentGatewayInterface;
use App\Passerelle\ResultatWebhook;
use App\Repository\PaiementRepository;
use App\Service\RecepteurWebhookPaiement;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;

/**
 * Les quatre gardes du traitement des notifications, chacune éprouvée sur le
 * scénario qu'elle est censée empêcher :
 *
 *  1. signature   → un tiers déclare ses règlements confirmés ;
 *  2. idempotence → l'opérateur retransmet, le règlement est compté deux fois ;
 *  3. relecture   → un callback non signé fait foi ;
 *  4. montant     → une transaction de 100 FCFA solde une facture de 100 000.
 */
class RecepteurWebhookPaiementTest extends TestCase
{
    // ---------------------------------------------------------------------
    // 1. Signature
    // ---------------------------------------------------------------------

    public function testUneNotificationNonSigneeNEstJamaisTraitee(): void
    {
        $paiements = $this->createMock(PaiementRepository::class);
        // La garde est en tête : le dépôt n'est même pas interrogé.
        $paiements->expects($this->never())->method('findOneBy');
        $paiements->expects($this->never())->method('save');

        $passerelle = $this->createMock(PaymentGatewayInterface::class);
        $passerelle->method('verifierSignature')
            ->willThrowException(new SignatureWebhookInvalideException('Signature invalide.'));

        $this->expectException(SignatureWebhookInvalideException::class);

        (new RecepteurWebhookPaiement($paiements, new NullLogger()))
            ->traiter($passerelle, new Request());
    }

    // ---------------------------------------------------------------------
    // 2. Idempotence
    // ---------------------------------------------------------------------

    public function testUneNotificationRetransmiseNEstAppliqueeQuUneFois(): void
    {
        $paiement = $this->paiement(50000);
        $recepteur = $this->recepteur($paiement, $enregistrements);
        $evenement = $this->evenement(StatutPaiement::CONFIRME, 50000);

        $this->assertSame(ResultatWebhook::CONFIRME, $recepteur->appliquer($paiement, $evenement));
        $this->assertSame(ResultatWebhook::DEJA_TRAITE, $recepteur->appliquer($paiement, $evenement));
        $this->assertSame(ResultatWebhook::DEJA_TRAITE, $recepteur->appliquer($paiement, $evenement));

        $this->assertSame(1, $enregistrements, 'Une seule écriture pour trois notifications.');
        $this->assertSame(StatutPaiement::CONFIRME, $paiement->getStatut());
    }

    /**
     * Le cas le plus coûteux : un échec arrivé après une confirmation ne doit
     * pas défaire un encaissement acquis.
     */
    public function testUnEchecTardifNeDefaitPasUnReglementDejaConfirme(): void
    {
        $paiement = $this->paiement(50000);
        $recepteur = $this->recepteur($paiement, $enregistrements);

        $recepteur->appliquer($paiement, $this->evenement(StatutPaiement::CONFIRME, 50000));
        $resultat = $recepteur->appliquer($paiement, $this->evenement(StatutPaiement::ECHOUE, 50000));

        $this->assertSame(ResultatWebhook::DEJA_TRAITE, $resultat);
        $this->assertSame(StatutPaiement::CONFIRME, $paiement->getStatut());
        $this->assertTrue($paiement->estEncaisse());
    }

    public function testUneReferenceInconnueEstAcquitteeSansEcriture(): void
    {
        $paiements = $this->createMock(PaiementRepository::class);
        $paiements->method('findOneBy')->willReturn(null);
        $paiements->expects($this->never())->method('save');

        $resultat = (new RecepteurWebhookPaiement($paiements, new NullLogger()))
            ->traiter($this->passerelle($this->evenement(StatutPaiement::CONFIRME, 50000)), new Request());

        // Acquittée : la retransmettre n'y changerait rien.
        $this->assertSame(ResultatWebhook::INCONNU, $resultat);
        $this->assertFalse($resultat->exigeUneRetransmission());
        $this->assertTrue($resultat->estAnormal());
    }

    // ---------------------------------------------------------------------
    // 3. Relecture auprès de l'opérateur
    // ---------------------------------------------------------------------

    /**
     * Pour un opérateur dont le callback n'est qu'un déclencheur, c'est l'API
     * qui fait foi — même quand la charge utile annonce autre chose.
     */
    public function testUnOperateurNonSignantEstReluAupresDeSonApi(): void
    {
        $paiement = $this->paiement(50000);
        $paiements = $this->createMock(PaiementRepository::class);
        $paiements->method('findOneBy')->willReturn($paiement);

        $passerelle = $this->createMock(PaymentGatewayInterface::class);
        $passerelle->method('moyen')->willReturn(MoyenPaiement::MTN_MOMO);
        $passerelle->method('exigeUneConfirmationParStatut')->willReturn(true);
        // Le callback annonce une confirmation…
        $passerelle->method('interpreter')->willReturn($this->evenement(StatutPaiement::CONFIRME, 50000));
        // …mais l'API dit que la transaction a échoué : c'est elle qui tranche.
        $passerelle->expects($this->once())
            ->method('verifierStatut')
            ->willReturn(new EvenementPaiement(
                referenceInterne: 'ref-1',
                statut: StatutPaiement::ECHOUE,
                montant: 50000,
                codeEchec: 'PAYER_LIMIT_REACHED',
            ));

        $resultat = (new RecepteurWebhookPaiement($paiements, new NullLogger()))
            ->traiter($passerelle, new Request());

        $this->assertSame(ResultatWebhook::ECHOUE, $resultat);
        $this->assertSame(StatutPaiement::ECHOUE, $paiement->getStatut());
        $this->assertSame('PAYER_LIMIT_REACHED', $paiement->getCodeEchec());
    }

    public function testUnOperateurSignantEstCruSurParole(): void
    {
        $paiement = $this->paiement(50000);
        $paiements = $this->createMock(PaiementRepository::class);
        $paiements->method('findOneBy')->willReturn($paiement);

        $passerelle = $this->passerelle($this->evenement(StatutPaiement::CONFIRME, 50000));
        $passerelle->expects($this->never())->method('verifierStatut');

        $this->assertSame(
            ResultatWebhook::CONFIRME,
            (new RecepteurWebhookPaiement($paiements, new NullLogger()))->traiter($passerelle, new Request()),
        );
    }

    // ---------------------------------------------------------------------
    // 4. Concordance du montant
    // ---------------------------------------------------------------------

    public function testUnMontantDivergentNEcritRien(): void
    {
        $paiement = $this->paiement(100000);
        $recepteur = $this->recepteur($paiement, $enregistrements);

        $resultat = $recepteur->appliquer($paiement, $this->evenement(StatutPaiement::CONFIRME, 100));

        $this->assertSame(ResultatWebhook::MONTANT_DIVERGENT, $resultat);
        $this->assertSame(StatutPaiement::EN_ATTENTE, $paiement->getStatut());
        $this->assertSame(0, $enregistrements);
        $this->assertTrue($resultat->estAnormal());
    }

    public function testUnOperateurMuetSurLeMontantNEmpechePasLaConfirmation(): void
    {
        $paiement = $this->paiement(100000);
        $recepteur = $this->recepteur($paiement, $enregistrements);

        $resultat = $recepteur->appliquer($paiement, $this->evenement(StatutPaiement::CONFIRME, null));

        $this->assertSame(ResultatWebhook::CONFIRME, $resultat);
        $this->assertSame(1, $enregistrements);
    }

    // ---------------------------------------------------------------------
    // Transaction encore en cours
    // ---------------------------------------------------------------------

    public function testUneTransactionEnCoursNeFaitRienAvancer(): void
    {
        $paiement = $this->paiement(50000);
        $recepteur = $this->recepteur($paiement, $enregistrements);

        $resultat = $recepteur->appliquer($paiement, $this->evenement(StatutPaiement::EN_ATTENTE, 50000));

        $this->assertSame(ResultatWebhook::EN_ATTENTE, $resultat);
        $this->assertSame(StatutPaiement::EN_ATTENTE, $paiement->getStatut());
        $this->assertSame(0, $enregistrements);
        $this->assertFalse($resultat->aModifieLeReglement());
    }

    // ---------------------------------------------------------------------
    // Écritures
    // ---------------------------------------------------------------------

    public function testUneConfirmationHorodateLaResolutionEtRetientLaReferenceOperateur(): void
    {
        $paiement = $this->paiement(50000);
        $recepteur = $this->recepteur($paiement, $enregistrements);

        $recepteur->appliquer($paiement, new EvenementPaiement(
            referenceInterne: 'ref-1',
            statut: StatutPaiement::CONFIRME,
            referenceOperateur: 'FT-4242',
            montant: 50000,
        ));

        $this->assertTrue($paiement->estEncaisse());
        $this->assertSame('FT-4242', $paiement->getReferenceTransaction());
        $this->assertNotNull($paiement->getDateResolution());
    }

    public function testUnEchecConserveLeMotifDeLOperateur(): void
    {
        $paiement = $this->paiement(50000);
        $recepteur = $this->recepteur($paiement, $enregistrements);

        $recepteur->appliquer($paiement, new EvenementPaiement(
            referenceInterne: 'ref-1',
            statut: StatutPaiement::ECHOUE,
            montant: 50000,
            codeEchec: 'Solde insuffisant',
        ));

        $this->assertSame(StatutPaiement::ECHOUE, $paiement->getStatut());
        $this->assertSame('Solde insuffisant', $paiement->getCodeEchec());
        $this->assertFalse($paiement->estEncaisse());
    }

    public function testAucunResultatNExigeUneRetransmission(): void
    {
        // Seule une panne de notre côté — donc une exception — doit faire
        // réessayer l'opérateur.
        foreach (ResultatWebhook::cases() as $resultat) {
            $this->assertFalse($resultat->exigeUneRetransmission(), $resultat->libelle());
        }
    }

    // ---------------------------------------------------------------------
    // Fabriques
    // ---------------------------------------------------------------------

    private function recepteur(Paiement $paiement, ?int &$enregistrements): RecepteurWebhookPaiement
    {
        $enregistrements = 0;

        $paiements = $this->createMock(PaiementRepository::class);
        $paiements->method('findOneBy')->willReturn($paiement);
        $paiements->method('save')->willReturnCallback(static function () use (&$enregistrements): void {
            ++$enregistrements;
        });

        return new RecepteurWebhookPaiement($paiements, new NullLogger());
    }

    private function passerelle(EvenementPaiement $evenement): PaymentGatewayInterface
    {
        $passerelle = $this->createMock(PaymentGatewayInterface::class);
        $passerelle->method('moyen')->willReturn(MoyenPaiement::WAVE);
        $passerelle->method('exigeUneConfirmationParStatut')->willReturn(false);
        $passerelle->method('interpreter')->willReturn($evenement);

        return $passerelle;
    }

    private function evenement(StatutPaiement $statut, ?int $montant): EvenementPaiement
    {
        return new EvenementPaiement(
            referenceInterne: 'ref-1',
            statut: $statut,
            montant: $montant,
        );
    }

    private function paiement(int $montant): Paiement
    {
        return (new Paiement(
            new Prestation(
                (new Client())->setNom('Kouassi SARL')->setLieuHabitation('Abidjan'),
                TypePrestation::AUDIOVISUEL,
                new MontantFige($montant, 'Reportage'),
            ),
            $montant,
            MoyenPaiement::WAVE,
            TypePaiement::ACOMPTE,
        ))->setReferenceInterne('ref-1');
    }
}
