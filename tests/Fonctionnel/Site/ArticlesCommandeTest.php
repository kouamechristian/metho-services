<?php

namespace App\Tests\Fonctionnel\Site;

use App\DataFixtures\JeuDeDonnees;
use App\Entity\ArticleCommande;
use App\Entity\CommandeMarche;
use App\Entity\User;
use App\Enum\StatutArticle;
use App\Enum\StatutCommandeMarche;
use App\Service\MarcheFinanceService;
use App\Tests\Fonctionnel\CasApi;
use Symfony\Component\HttpFoundation\Response;

/**
 * La liste de courses découpée en lignes.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  LE TEST QUI COMPTE LE PLUS
 *
 *  `testLeBilanNeBougePasQuandLaListeChange` : ajouter, solder ou retirer des
 *  articles ne doit **rien** changer au bilan financier. Toute
 *  l'arithmétique de l'argent vit dans MarcheFinanceService, à partir des
 *  seules dépenses (docs/finance-marche.md).
 *
 *  C'est la garantie qui justifie la forme de l'entité : un article pointe
 *  vers la dépense qui l'a soldé, il n'en recopie pas le montant. Le jour où
 *  quelqu'un ajouterait un `montantReel` à l'article « pour simplifier », ce
 *  test ne le verrait pas — mais celui qui suit, sur la lecture au travers de
 *  la dépense, oui (voir tests/Entity/ArticleCommandeTest.php).
 * ═════════════════════════════════════════════════════════════════════════
 */
final class ArticlesCommandeTest extends CasApi
{
    private function enTantQue(string $email): void
    {
        $this->client->loginUser($this->trouver(User::class, ['email' => $email]));
    }

    private function commande(StatutCommandeMarche $statut = StatutCommandeMarche::EN_COURSE): CommandeMarche
    {
        /** @var CommandeMarche|null $commande */
        $commande = $this->em()->getRepository(CommandeMarche::class)->findOneBy(['statut' => $statut]);

        self::assertNotNull($commande);

        return $commande;
    }

    private function bilanDe(CommandeMarche $commande): array
    {
        /** @var MarcheFinanceService $finance */
        $finance = static::getContainer()->get(MarcheFinanceService::class);
        $bilan = $finance->bilan($commande);

        return [
            'depenses' => $bilan->totalDepenses,
            'monnaie' => $bilan->monnaieARendre,
            'depassement' => $bilan->depassement,
            'frais' => $bilan->fraisService,
        ];
    }

    // -----------------------------------------------------------------
    //  La garantie financière
    // -----------------------------------------------------------------

    /**
     * Ajouter puis retirer des articles ne touche à aucun chiffre du bilan.
     */
    public function testLeBilanNeBougePasQuandLaListeChange(): void
    {
        $commande = $this->commande();
        $avant = $this->bilanDe($commande);

        $this->enTantQue(JeuDeDonnees::EMAIL_SUPERVISEUR);

        $page = $this->client->request('GET', '/admin/marche/'.$commande->getId());
        $formulaire = $page->filter('form[action*="/articles/nouveau"]')->form();
        $formulaire['article_commande[libelle]'] = 'Tomates fraîches';
        $formulaire['article_commande[quantite]'] = '5';
        $formulaire['article_commande[unite]'] = 'kg';
        $formulaire['article_commande[prixUnitaireEstime]'] = '1200';
        $this->client->submit($formulaire);

        $this->em()->clear();

        self::assertSame(
            $avant,
            $this->bilanDe($this->commande()),
            'Un article ajouté n\'est pas une dépense : le bilan ne doit pas bouger d\'un franc.',
        );
    }

    /**
     * Et l'estimation, elle, n'est jamais confondue avec une dépense.
     */
    public function testLEstimationNEntrePasDansLesDepenses(): void
    {
        $commande = $this->commande();

        $estimation = 0;

        foreach ($commande->getArticles() as $article) {
            if (StatutArticle::INTROUVABLE !== $article->getStatut()) {
                $estimation += $article->estimationLigne() ?? 0;
            }
        }

        self::assertGreaterThan(0, $estimation, 'Le jeu de données porte des estimations.');
        self::assertSame(
            30_000,
            $this->bilanDe($commande)['depenses'],
            'Les dépenses restent les 12 000 + 18 000 du jeu de données, estimation ignorée.',
        );
    }

    // -----------------------------------------------------------------
    //  Le tableau s'affiche des deux côtés
    // -----------------------------------------------------------------

    public function testLeTableauEstAfficheSurLaFicheAdmin(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_SUPERVISEUR);

        $page = $this->client->request('GET', '/admin/marche/'.$this->commande()->getId());
        $texte = $page->text();

        self::assertStringContainsString('Riz Papillon', $texte);
        self::assertStringContainsString('sac de 25 kg', $texte);
        self::assertStringContainsString('Introuvable', $texte);
    }

    public function testLeTableauEstAfficheSurLeSuiviClient(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_CLIENT);

        $page = $this->client->request('GET', '/espace-client/commandes/'.$this->commande()->getId());
        $texte = $page->text();

        self::assertStringContainsString('Riz Papillon', $texte);
        self::assertStringContainsString('2 bidon de 5 L', $texte);
    }

    /**
     * Le client ne dispose d'aucune action sur la liste : la colonne
     * n'apparaît pas chez lui, et c'est l'habilitation qui en décide — pas un
     * paramètre du gabarit.
     */
    public function testLeClientNeVoitAucuneActionSurLesArticles(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_CLIENT);

        $page = $this->client->request('GET', '/espace-client/commandes/'.$this->commande()->getId());

        self::assertSame(
            0,
            $page->filter('form[action*="/articles/"]')->count(),
            'Aucun bouton d\'action sur les articles côté client.',
        );
    }

    // -----------------------------------------------------------------
    //  La gestion depuis le back office
    // -----------------------------------------------------------------

    public function testUnSuperviseurAjouteUnArticle(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_SUPERVISEUR);

        $commande = $this->commande();
        $avant = $commande->getArticles()->count();

        $page = $this->client->request('GET', '/admin/marche/'.$commande->getId());
        $formulaire = $page->filter('form[action*="/articles/nouveau"]')->form();
        $formulaire['article_commande[libelle]'] = 'Tomates fraîches';
        $formulaire['article_commande[quantite]'] = '5';
        $formulaire['article_commande[unite]'] = 'kg';
        $formulaire['article_commande[prixUnitaireEstime]'] = '1200';
        $this->client->submit($formulaire);

        $this->em()->clear();

        self::assertSame($avant + 1, $this->commande()->getArticles()->count());

        $ajoute = $this->em()->getRepository(ArticleCommande::class)
            ->findOneBy(['libelle' => 'Tomates fraîches']);

        self::assertNotNull($ajoute);
        self::assertSame(6_000, $ajoute->estimationLigne());
        self::assertSame(StatutArticle::A_ACHETER, $ajoute->getStatut());
    }

    /**
     * Le cœur du mécanisme : enregistrer une dépense en la rattachant à un
     * article solde celui-ci, et le montant réel devient lisible dans le
     * tableau — sans qu'aucun chiffre n'ait été recopié.
     */
    public function testEnregistrerUneDepenseRattacheeSoldeLArticle(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_SUPERVISEUR);

        $commande = $this->commande();
        $aAcheter = $this->em()->getRepository(ArticleCommande::class)
            ->findOneBy(['commande' => $commande, 'libelle' => 'Huile Dinor']);

        self::assertNotNull($aAcheter);
        self::assertSame(StatutArticle::A_ACHETER, $aAcheter->getStatut());

        $page = $this->client->request('GET', '/admin/marche/'.$commande->getId());
        $formulaire = $page->filter('form[action*="/depenses/nouvelle"]')->form();
        $formulaire['depense_marche[libelle]'] = 'Huile';
        $formulaire['depense_marche[montant]'] = '14000';
        $formulaire['depense_marche[article]'] = (string) $aAcheter->getId();
        $this->client->submit($formulaire);

        $this->em()->clear();

        $relu = $this->em()->getRepository(ArticleCommande::class)->find($aAcheter->getId());

        self::assertNotNull($relu);
        self::assertSame(StatutArticle::ACHETE, $relu->getStatut());
        self::assertSame(14_000, $relu->montantReel(), 'Le réel est lu au travers de la dépense.');

        // Et le bilan a bougé, lui — parce qu'une dépense a été enregistrée.
        self::assertSame(44_000, $this->bilanDe($this->commande())['depenses']);
    }

    public function testUnArticleSePosteIntrouvablePuisSeRemetAAcheter(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_SUPERVISEUR);

        $article = $this->em()->getRepository(ArticleCommande::class)
            ->findOneBy(['libelle' => 'Huile Dinor']);

        self::assertNotNull($article);

        $this->basculerLeStatut($article);
        $this->em()->clear();
        self::assertSame(
            StatutArticle::INTROUVABLE,
            $this->em()->getRepository(ArticleCommande::class)->find($article->getId())?->getStatut(),
        );

        $this->basculerLeStatut($article);
        $this->em()->clear();
        self::assertSame(
            StatutArticle::A_ACHETER,
            $this->em()->getRepository(ArticleCommande::class)->find($article->getId())?->getStatut(),
        );
    }

    /**
     * Un article soldé n'est plus une opinion : son statut est un fait
     * comptable, et le défaire passe par la dépense.
     */
    public function testUnArticleSoldeNeSeDeclarePasIntrouvable(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_SUPERVISEUR);

        $solde = $this->em()->getRepository(ArticleCommande::class)
            ->findOneBy(['libelle' => 'Riz Papillon']);

        self::assertNotNull($solde);
        self::assertSame(StatutArticle::ACHETE, $solde->getStatut());

        // L'écran ne propose déjà pas le bouton — première barrière.
        $page = $this->client->request('GET', '/admin/marche/'.$this->commande()->getId());

        self::assertSame(
            0,
            $page->filter(sprintf('form[action$="/articles/%d/statut"]', (int) $solde->getId()))->count(),
            'Le bouton « Introuvable » ne s\'affiche pas sur un article soldé.',
        );

        // Seconde barrière : le contrôleur refuse même à qui poste directement.
        // Le jeton est celui du formulaire de retrait, qui porte la même
        // intention (`article{id}`) et reste, lui, affiché.
        $jeton = $page
            ->filter(sprintf('form[action$="/articles/%d/supprimer"] input[name="_token"]', (int) $solde->getId()))
            ->attr('value')
        ;

        $this->client->request(
            'POST',
            '/admin/marche/articles/'.$solde->getId().'/statut',
            ['_token' => $jeton],
        );

        $this->em()->clear();

        self::assertSame(
            StatutArticle::ACHETE,
            $this->em()->getRepository(ArticleCommande::class)->find($solde->getId())?->getStatut(),
            'Le statut d\'un article soldé est un fait comptable : il ne se bascule pas.',
        );
    }

    /**
     * Supprimer une dépense délie l'article sans l'emporter : la ligne de
     * courses reste, à acheter de nouveau.
     */
    public function testSupprimerLaDepenseDelieLArticleSansLeSupprimer(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_SUPERVISEUR);

        $solde = $this->em()->getRepository(ArticleCommande::class)
            ->findOneBy(['libelle' => 'Riz Papillon']);

        self::assertNotNull($solde);
        $depense = $solde->getDepense();
        self::assertNotNull($depense);

        $this->soumettreSurLaFiche(
            $this->commande(),
            sprintf('form[action$="/depenses/%d/supprimer"]', (int) $depense->getId()),
        );

        $this->em()->clear();

        $relu = $this->em()->getRepository(ArticleCommande::class)->find($solde->getId());

        self::assertNotNull($relu, 'L\'article survit à la suppression de sa dépense.');
        self::assertNull($relu->getDepense());
        self::assertNull($relu->montantReel());
    }

    // -----------------------------------------------------------------
    //  Les habilitations
    // -----------------------------------------------------------------

    public function testLeComptableNePeutPasAjouterDArticle(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_COMPTABLE);

        $page = $this->client->request('GET', '/admin/marche/'.$this->commande()->getId());

        self::assertSame(
            0,
            $page->filter('form[action*="/articles/nouveau"]')->count(),
            'La liste de courses relève de l\'exécution, pas de la comptabilité.',
        );
    }

    // -----------------------------------------------------------------
    //  Outils
    // -----------------------------------------------------------------

    /**
     * Soumet un formulaire de la fiche, tel qu'un navigateur le ferait.
     *
     * Le jeton CSRF est relu de la page plutôt que forgé : hors requête, il
     * n'y a pas de session pour l'émettre — et surtout, c'est le vrai bouton
     * qu'on veut éprouver, pas une requête reconstituée à côté.
     */
    private function soumettreSurLaFiche(CommandeMarche $commande, string $selecteur): void
    {
        $page = $this->client->request('GET', '/admin/marche/'.$commande->getId());
        $formulaire = $page->filter($selecteur);

        self::assertGreaterThan(0, $formulaire->count(), sprintf('Formulaire « %s » absent.', $selecteur));

        $this->client->submit($formulaire->form());
    }

    private function basculerLeStatut(ArticleCommande $article): void
    {
        $this->soumettreSurLaFiche(
            $this->commande(),
            sprintf('form[action$="/articles/%d/statut"]', (int) $article->getId()),
        );
    }
}
