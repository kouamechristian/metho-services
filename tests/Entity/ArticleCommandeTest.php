<?php

namespace App\Tests\Entity;

use App\Entity\ArticleCommande;
use App\Entity\DepenseMarche;
use App\Enum\StatutArticle;
use PHPUnit\Framework\TestCase;

/**
 * Une ligne de la liste de courses.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  CE QUE CES TESTS GARDENT
 *
 *  Une seule règle, et elle est structurelle : **un article ne porte aucune
 *  somme dépensée.** L'estimation est une prévision ; le montant réel est lu
 *  au travers de la dépense rattachée, jamais recopié.
 *
 *  Si un jour quelqu'un ajoutait un champ `montantReel` à l'entité pour
 *  « simplifier », le tableau afficherait un total que le bilan pourrait
 *  contredire — et personne ne saurait lequel croire. Ces tests décrivent la
 *  frontière.
 * ═════════════════════════════════════════════════════════════════════════
 */
final class ArticleCommandeTest extends TestCase
{
    private function article(int $quantite = 1, ?int $prixUnitaire = null): ArticleCommande
    {
        return (new ArticleCommande())
            ->setLibelle('Riz Papillon')
            ->setQuantite($quantite)
            ->setPrixUnitaireEstime($prixUnitaire)
        ;
    }

    // -----------------------------------------------------------------
    //  L'estimation
    // -----------------------------------------------------------------

    public function testLEstimationEstLeProduitDeLaQuantiteEtDuPrixUnitaire(): void
    {
        self::assertSame(21_600, $this->article(3, 7_200)->estimationLigne());
    }

    /**
     * Sans prix estimé, la case reste vide — et non à zéro, qu'on prendrait
     * pour une gratuité.
     */
    public function testSansPrixEstimeIlNYAPasDEstimation(): void
    {
        self::assertNull($this->article(3)->estimationLigne());
    }

    // -----------------------------------------------------------------
    //  Le montant réel : lu, jamais porté
    // -----------------------------------------------------------------

    public function testUnArticleSansDepenseNAAucunMontantReel(): void
    {
        self::assertNull($this->article(1, 5_000)->montantReel());
    }

    /**
     * Le montant vient de la dépense. Le modifier là se voit ici, ce qui est
     * la preuve qu'il n'existe qu'un seul chiffre.
     */
    public function testLeMontantReelEstLuAuTraversDeLaDepense(): void
    {
        $depense = new DepenseMarche('Céréales', 12_000);
        $article = $this->article(1, 22_000)->setDepense($depense);

        self::assertSame(12_000, $article->montantReel());

        $depense->setMontant(13_500);

        self::assertSame(
            13_500,
            $article->montantReel(),
            'L\'article lit la dépense : il ne recopie pas son montant.',
        );
    }

    /**
     * L'estimation et le réel ne se rejoignent pas, et c'est normal : l'une
     * est une prévision, l'autre un fait. Aucun code ne doit les confondre.
     */
    public function testLEstimationEtLeReelRestentDeuxChiffresDistincts(): void
    {
        $article = $this->article(1, 22_000)->setDepense(new DepenseMarche('Céréales', 12_000));

        self::assertSame(22_000, $article->estimationLigne());
        self::assertSame(12_000, $article->montantReel());
    }

    // -----------------------------------------------------------------
    //  Le statut suit la dépense
    // -----------------------------------------------------------------

    public function testUnArticleNeufResteAAcheter(): void
    {
        self::assertSame(StatutArticle::A_ACHETER, $this->article()->getStatut());
    }

    /**
     * « Acheté » se gagne en rattachant une dépense, jamais en cochant une
     * case : c'est ce qui empêche un article d'être déclaré payé sans qu'un
     * franc soit sorti.
     */
    public function testRattacherUneDepenseRendLArticleAchete(): void
    {
        $article = $this->article()->setDepense(new DepenseMarche('Céréales', 12_000));

        self::assertSame(StatutArticle::ACHETE, $article->getStatut());
    }

    public function testDetacherLaDepenseRemetLArticleAAcheter(): void
    {
        $article = $this->article()->setDepense(new DepenseMarche('Céréales', 12_000));

        $article->setDepense(null);

        self::assertSame(StatutArticle::A_ACHETER, $article->getStatut());
        self::assertNull($article->montantReel());
    }

    /**
     * « Introuvable » ne dit rien d'un paiement mais d'une absence au marché :
     * il survit au détachement d'une dépense qui n'a jamais existé.
     */
    public function testUnArticleIntrouvableLeResteApresUnDetachement(): void
    {
        $article = $this->article()->setStatut(StatutArticle::INTROUVABLE);

        $article->setDepense(null);

        self::assertSame(StatutArticle::INTROUVABLE, $article->getStatut());
    }

    // -----------------------------------------------------------------
    //  L'affichage de la quantité
    // -----------------------------------------------------------------

    public function testLaQuantiteSeLitAvecSonUnite(): void
    {
        $article = $this->article(4)->setUnite('régimes');

        self::assertSame('4 régimes', $article->quantiteLisible());
    }

    public function testSansUniteLaQuantiteSeLitSeule(): void
    {
        self::assertSame('3', $this->article(3)->quantiteLisible());
    }

    /**
     * Une unité vide n'est pas une unité : elle laisserait une espace en
     * suspens dans le tableau.
     */
    public function testUneUniteVideEstRamenéeANull(): void
    {
        self::assertSame('3', $this->article(3)->setUnite('   ')->quantiteLisible());
    }

    public function testUnePrecisionVideEstRamenéeANull(): void
    {
        self::assertNull($this->article()->setPrecision('  ')->getPrecision());
    }
}
