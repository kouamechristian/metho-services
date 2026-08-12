<?php

namespace App\Tests\Service;

use App\Entity\Client;
use App\Entity\CommandeMarche;
use App\Entity\DepenseMarche;
use App\Entity\MontantFige;
use App\Enum\StatutCommandeMarche;
use App\Exception\IncoherenceFinanciereException;
use App\Service\MarcheFinanceService;
use PHPUnit\Framework\TestCase;

/**
 * Le point critique couvert ici est la frontière entre l'argent du client et
 * celui de l'agence : aucun mouvement du budget confié ne doit jamais
 * ressortir en chiffre d'affaires.
 */
class MarcheFinanceServiceTest extends TestCase
{
    private MarcheFinanceService $finance;

    protected function setUp(): void
    {
        $this->finance = new MarcheFinanceService();
    }

    // ---------------------------------------------------------------------
    // Cas normal : budget exactement consommé
    // ---------------------------------------------------------------------

    public function testCasNormalBudgetExactementConsomme(): void
    {
        $commande = $this->commande(budget: 25000, frais: 2000, depenses: [10000, 9000, 6000]);
        $bilan = $this->finance->bilan($commande);

        $this->assertSame(25000, $bilan->totalDepenses);
        $this->assertSame(0, $bilan->monnaieARendre);
        $this->assertSame(0, $bilan->depassement);
        $this->assertTrue($bilan->budgetEntierementUtilise());
        $this->assertFalse($bilan->budgetDepasse());
        $this->assertTrue($bilan->estEquilibre());
    }

    public function testCasNormalLIdentiteDemandeeEstVerifiee(): void
    {
        $commande = $this->commande(budget: 25000, frais: 2000, depenses: [10000, 9000, 6000]);
        $bilan = $this->finance->bilan($commande);

        // budget confié = total dépenses + monnaie rendue
        $this->assertSame(
            $bilan->budgetConfie,
            $bilan->totalDepenses + $bilan->monnaieARendre,
        );
    }

    // ---------------------------------------------------------------------
    // Budget non entièrement utilisé : il reste de la monnaie à rendre
    // ---------------------------------------------------------------------

    public function testBudgetNonEntierementUtilise(): void
    {
        $commande = $this->commande(budget: 25000, frais: 2000, depenses: [6000, 9500, 2500, 1500]);
        $bilan = $this->finance->bilan($commande);

        $this->assertSame(19500, $bilan->totalDepenses);
        $this->assertSame(5500, $bilan->monnaieARendre);
        $this->assertSame(0, $bilan->depassement);
        $this->assertFalse($bilan->budgetEntierementUtilise());
        $this->assertTrue($bilan->estEquilibre());

        // budget confié = total dépenses + monnaie rendue
        $this->assertSame(25000, $bilan->totalDepenses + $bilan->monnaieARendre);
    }

    public function testSansAucuneDepenseToutLeBudgetEstRendu(): void
    {
        $commande = $this->commande(budget: 25000, frais: 2000, depenses: []);
        $bilan = $this->finance->bilan($commande);

        $this->assertSame(0, $bilan->totalDepenses);
        $this->assertSame(25000, $bilan->monnaieARendre);
        $this->assertTrue($bilan->estEquilibre());
    }

    // ---------------------------------------------------------------------
    // Dépassement de budget
    // ---------------------------------------------------------------------

    public function testDepassementDeBudget(): void
    {
        $commande = $this->commande(budget: 25000, frais: 2000, depenses: [19500, 9000]);
        $bilan = $this->finance->bilan($commande);

        $this->assertSame(28500, $bilan->totalDepenses);
        $this->assertSame(3500, $bilan->depassement);
        $this->assertTrue($bilan->budgetDepasse());
        $this->assertTrue($bilan->estEquilibre());
    }

    public function testLaMonnaieARendreNeDevientJamaisNegative(): void
    {
        $commande = $this->commande(budget: 25000, frais: 2000, depenses: [28500]);

        $this->assertSame(0, $this->finance->monnaieARendre($commande));
    }

    public function testEnCasDeDepassementLIdentiteIntegreLAvance(): void
    {
        $commande = $this->commande(budget: 25000, frais: 2000, depenses: [28500]);
        $bilan = $this->finance->bilan($commande);

        // budget confié + dépassement = total dépenses + monnaie à rendre
        $this->assertSame(
            $bilan->budgetConfie + $bilan->depassement,
            $bilan->totalDepenses + $bilan->monnaieARendre,
        );
    }

    // ---------------------------------------------------------------------
    // Le budget confié n'est jamais un revenu
    // ---------------------------------------------------------------------

    public function testLeChiffreAffairesNeRetientQueLesFraisDeService(): void
    {
        $commandes = [
            $this->commande(budget: 25000, frais: 2000, depenses: [25000]),
            $this->commande(budget: 800000, frais: 5000, depenses: [750000]),
            $this->commande(budget: 12000, frais: 1500, depenses: []),
        ];

        // 2 000 + 5 000 + 1 500 — et pas un franc des 837 000 confiés.
        $this->assertSame(8500, $this->finance->chiffreAffaires($commandes));
    }

    public function testUnBudgetEnormeNInfluencePasLeChiffreAffaires(): void
    {
        $modeste = $this->commande(budget: 1000, frais: 2000, depenses: [1000]);
        $colossal = $this->commande(budget: 50_000_000, frais: 2000, depenses: [50_000_000]);

        $this->assertSame(
            $this->finance->chiffreAffaires([$modeste]),
            $this->finance->chiffreAffaires([$colossal]),
            'Le budget confié ne doit avoir aucune influence sur le chiffre d\'affaires.',
        );
    }

    public function testUnBudgetEntierementDepenseNeDevientPasUnRevenu(): void
    {
        $commande = $this->commande(budget: 25000, frais: 2000, depenses: [25000]);
        $bilan = $this->finance->bilan($commande);

        $this->assertSame(0, $bilan->monnaieARendre);
        $this->assertSame(2000, $bilan->revenuAgence(), 'Un budget consommé reste l\'argent du client.');
        $this->assertSame(25000, $bilan->fondsClient());
    }

    public function testUneCommandeAnnuleeNeProduitAucunRevenu(): void
    {
        $commande = $this->commande(budget: 25000, frais: 2000, depenses: []);
        $commande->setStatut(StatutCommandeMarche::ANNULEE);

        $this->assertSame(0, $this->finance->revenuDe($commande));
        $this->assertSame(0, $this->finance->chiffreAffaires([$commande]));
    }

    public function testLeRevenuNeDependPasDuVolumeDesAchats(): void
    {
        $commande = $this->commande(budget: 100000, frais: 3000, depenses: [40000, 35000]);

        $this->assertSame(3000, $this->finance->revenuDe($commande));
    }

    public function testLesFondsClientsSontUnPassifDistinctDuChiffreAffaires(): void
    {
        $enCours = $this->commande(budget: 25000, frais: 2000, depenses: []);
        $enCours->setStatut(StatutCommandeMarche::PAYEE);

        $livree = $this->commande(budget: 40000, frais: 3000, depenses: [40000]);
        $livree->setStatut(StatutCommandeMarche::LIVREE);

        $commandes = [$enCours, $livree];

        // Seule la commande en cours immobilise encore des fonds clients.
        $this->assertSame(25000, $this->finance->fondsClientsDetenus($commandes));
        $this->assertSame(5000, $this->finance->chiffreAffaires($commandes));
    }

    // ---------------------------------------------------------------------
    // Contrôle de cohérence
    // ---------------------------------------------------------------------

    public function testLeControleDeCoherencePasseSurDesComptesJustes(): void
    {
        $commande = $this->commande(budget: 25000, frais: 2000, depenses: [19500]);

        $this->finance->verifierCoherence($commande, 5500);

        $this->addToAssertionCount(1);
    }

    public function testLeControleDeCoherenceRefuseUneMonnaieRendueErronee(): void
    {
        $commande = $this->commande(budget: 25000, frais: 2000, depenses: [19500]);

        $this->expectException(IncoherenceFinanciereException::class);
        $this->expectExceptionMessageMatches('/5 000 FCFA remis.*5 500 FCFA attendus|écart/u');

        $this->finance->verifierCoherence($commande, 5000);
    }

    public function testLeControleDeCoherenceRefuseUneMonnaieRendueEnCasDeDepassement(): void
    {
        // Budget dépassé : il n'y a rien à rendre.
        $commande = $this->commande(budget: 25000, frais: 2000, depenses: [28500]);

        $this->expectException(IncoherenceFinanciereException::class);

        $this->finance->verifierCoherence($commande, 1000);
    }

    public function testLeControleSansMontantConstateValideLEquilibreInterne(): void
    {
        foreach ([[25000, [25000]], [25000, [19500]], [25000, [28500]], [0, []]] as [$budget, $depenses]) {
            $commande = $this->commande(budget: $budget, frais: 2000, depenses: $depenses);
            $this->finance->verifierCoherence($commande);
        }

        $this->addToAssertionCount(1);
    }

    // ---------------------------------------------------------------------
    // Coût client
    // ---------------------------------------------------------------------

    public function testLeCoutPourLeClientAjouteLesFraisAuxAchats(): void
    {
        $commande = $this->commande(budget: 25000, frais: 2000, depenses: [19500]);

        $this->assertSame(21500, $this->finance->coutTotalPourClient($commande));
    }

    // ---------------------------------------------------------------------
    // Montant à encaisser au comptoir
    //
    // À ne pas confondre avec le coût total : celui-ci regarde en arrière,
    // dépenses réelles à l'appui, quand le montant à encaisser regarde en
    // avant — ce que la caisse attend avant que le collecteur ne parte.
    // ---------------------------------------------------------------------

    public function testLeMontantAEncaisserAdditionneLeBudgetEtLesFrais(): void
    {
        $commande = $this->commande(budget: 25000, frais: 2000, depenses: []);

        $this->assertSame(27000, $this->finance->montantAEncaisser($commande));
    }

    /**
     * Le montant attendu à la caisse est fixé à l'engagement : il ne bouge pas
     * au fil des achats. Sans quoi la somme réclamée au client changerait
     * entre le moment où il la verse et celui où le collecteur revient.
     */
    public function testLeMontantAEncaisserNeDependPasDesDepensesEngagees(): void
    {
        $avant = $this->commande(budget: 25000, frais: 2000, depenses: []);
        $apres = $this->commande(budget: 25000, frais: 2000, depenses: [10000, 9000]);

        $this->assertSame(
            $this->finance->montantAEncaisser($avant),
            $this->finance->montantAEncaisser($apres),
        );
    }

    /**
     * Le montant à encaisser n'est pas un produit : seule la part « frais »
     * revient à l'agence, le budget lui revenant sous forme d'achats et de
     * monnaie rendue.
     */
    public function testLeMontantAEncaisserNEstPasUnChiffreAffaires(): void
    {
        $commande = $this->commande(budget: 25000, frais: 2000, depenses: [25000]);

        $this->assertSame(27000, $this->finance->montantAEncaisser($commande));
        $this->assertSame(2000, $this->finance->revenuDe($commande));
        $this->assertSame(2000, $this->finance->chiffreAffaires([$commande]));
    }

    // ---------------------------------------------------------------------
    // Total des dépenses
    // ---------------------------------------------------------------------

    public function testUneCommandeSansDepenseTotaliseZero(): void
    {
        $this->assertSame(0, $this->finance->totalDepenses(
            $this->commande(budget: 25000, frais: 2000, depenses: [])
        ));
    }

    public function testLesDepensesSAdditionnentDansLOrdreOuEllesSontSaisies(): void
    {
        $commande = $this->commande(budget: 50000, frais: 2000, depenses: [1, 2, 3, 4, 5]);

        $this->assertSame(15, $this->finance->totalDepenses($commande));
    }

    // ---------------------------------------------------------------------
    // Le bilan sépare les deux natures d'argent, et ne les additionne jamais
    // ---------------------------------------------------------------------

    /**
     * `fondsClient()` et `revenuAgence()` répondent à deux questions
     * distinctes — ce que l'agence doit, et ce qu'elle gagne. La structure
     * n'offre volontairement aucun accesseur qui en ferait la somme.
     */
    public function testLeBilanDistingueLesFondsDuClientDuRevenuDeLAgence(): void
    {
        $bilan = $this->finance->bilan(
            $this->commande(budget: 25000, frais: 2000, depenses: [19500])
        );

        $this->assertSame(25000, $bilan->fondsClient());
        $this->assertSame(2000, $bilan->revenuAgence());

        // Le seul total que la structure accepte de calculer est le coût pour
        // le client, et il part des dépenses **réelles** — non du budget
        // confié. Les 5 500 FCFA non dépensés n'y figurent pas.
        $this->assertSame(21500, $bilan->coutTotalPourClient());
        $this->assertNotSame(
            $bilan->fondsClient() + $bilan->revenuAgence(),
            $bilan->coutTotalPourClient(),
        );
    }

    /**
     * Les frais de service ne transitent pas par le budget du client : ils
     * n'apparaissent donc jamais dans l'équation d'équilibre, quel que soit
     * leur montant.
     */
    public function testLesFraisDeServiceNEntrentPasDansLEquilibreDesComptes(): void
    {
        foreach ([0, 2000, 999_999] as $frais) {
            $bilan = $this->finance->bilan(
                $this->commande(budget: 25000, frais: $frais, depenses: [19500])
            );

            $this->assertTrue(
                $bilan->estEquilibre(),
                sprintf('Des frais de %d FCFA ne doivent pas déséquilibrer les comptes.', $frais),
            );
        }
    }

    /**
     * Cas limite : un budget nul est légitime — le client ne confie rien et ne
     * paie que le service. Rien ne doit alors être dû dans un sens ou l'autre.
     */
    public function testUnBudgetNulEstUnCasValideEtEquilibre(): void
    {
        $bilan = $this->finance->bilan($this->commande(budget: 0, frais: 2000, depenses: []));

        $this->assertSame(0, $bilan->monnaieARendre);
        $this->assertSame(0, $bilan->depassement);
        $this->assertTrue($bilan->estEquilibre());
        $this->assertSame(2000, $bilan->revenuAgence());
    }

    /**
     * Sans commande, le pôle ne produit rien : la somme d'un ensemble vide
     * vaut zéro, et non une erreur.
     */
    public function testLeChiffreAffairesDUnEnsembleVideEstNul(): void
    {
        $this->assertSame(0, $this->finance->chiffreAffaires([]));
        $this->assertSame(0, $this->finance->fondsClientsDetenus([]));
    }

    /**
     * @param list<int> $depenses
     */
    private function commande(int $budget, int $frais, array $depenses): CommandeMarche
    {
        $commande = new CommandeMarche(
            (new Client())->setNom('Client de test')->setLieuHabitation('Abidjan'),
            new MontantFige($frais, 'Frais de service marché'),
        );

        $commande
            ->setListeCourses('Liste de test')
            ->setBudgetConfie($budget)
            ->setLieuLivraison('Abidjan')
            ->setTelephone('0102030405')
        ;

        foreach ($depenses as $index => $montant) {
            $commande->addDepense(new DepenseMarche(sprintf('Poste %d', $index + 1), $montant));
        }

        return $commande;
    }
}
