<?php

namespace App\Tests\Fonctionnel\Site;

use App\DataFixtures\JeuDeDonnees;
use App\Entity\CommandeMarche;
use App\Entity\User;
use App\Enum\StatutCommandeMarche;
use App\Tests\Fonctionnel\CasApi;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fiche d'une commande Marché dans le back office.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  POURQUOI CE FICHIER EXISTE
 *
 *  CommandeMarcheParcoursTest parcourt le cycle de vie **par l'API** : il
 *  éprouve les guards, les statuts et les codes HTTP, et ne rend aucun
 *  gabarit. La fiche du back office — la page la plus dense de l'application,
 *  avec ses transitions, ses formulaires de dépense et ses téléversements —
 *  n'était donc ouverte par aucun test.
 *
 *  Ces tests l'ouvrent. Ils ne jugent pas la mise en page ; ils vérifient
 *  que chaque bloc d'action attendu est là, et que les habilitations
 *  décident bien de ce qui s'affiche.
 * ═════════════════════════════════════════════════════════════════════════
 */
final class DetailCommandeAdminTest extends CasApi
{
    private function enTantQue(string $email): void
    {
        $this->client->loginUser($this->trouver(User::class, ['email' => $email]));
    }

    private function commande(StatutCommandeMarche $statut): CommandeMarche
    {
        /** @var CommandeMarche|null $commande */
        $commande = $this->em()->getRepository(CommandeMarche::class)->findOneBy(['statut' => $statut]);

        self::assertNotNull($commande, sprintf('Aucune commande %s dans le jeu de données.', $statut->value));

        return $commande;
    }

    private function ouvrir(StatutCommandeMarche $statut): \Symfony\Component\DomCrawler\Crawler
    {
        return $this->client->request('GET', '/admin/marche/'.$this->commande($statut)->getId());
    }

    // -----------------------------------------------------------------
    //  La page s'affiche
    // -----------------------------------------------------------------

    /**
     * @return iterable<string, array{StatutCommandeMarche}>
     */
    public static function etatsDeCommande(): iterable
    {
        yield 'nouvelle' => [StatutCommandeMarche::NOUVELLE];
        yield 'en course' => [StatutCommandeMarche::EN_COURSE];
        yield 'livrée' => [StatutCommandeMarche::LIVREE];
        yield 'annulée' => [StatutCommandeMarche::ANNULEE];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('etatsDeCommande')]
    public function testLaFicheSAfficheQuelQueSoitLEtat(StatutCommandeMarche $statut): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_SUPERVISEUR);

        $this->ouvrir($statut);

        $this->assertStatut(
            Response::HTTP_OK,
            $this->client->getResponse(),
            sprintf('La fiche d\'une commande « %s » doit s\'afficher.', $statut->libelle()),
        );
    }

    // -----------------------------------------------------------------
    //  Ce que la fiche doit porter
    // -----------------------------------------------------------------

    /**
     * La même frise que dans l'espace client, rendue par le même gabarit
     * partagé. L'agence et le client doivent voir le même avancement : deux
     * dessins finiraient par diverger.
     */
    public function testLaFriseDAvancementEstLaMemeQueCoteClient(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_SUPERVISEUR);

        $page = $this->ouvrir(StatutCommandeMarche::EN_COURSE);

        self::assertCount(4, $page->filter('ol li'), 'Les quatre repères de etapesDeSuivi().');
        self::assertSame(
            1,
            $page->filter('ol li[aria-current="step"]')->count(),
            'Une seule étape est marquée comme courante.',
        );
        self::assertStringContainsString('En collecte', $page->filter('ol')->text());
    }

    public function testUneCommandeAnnuleeNAffichePasDeFrise(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_SUPERVISEUR);

        $page = $this->ouvrir(StatutCommandeMarche::ANNULEE);

        self::assertSame(0, $page->filter('ol li')->count());
        self::assertStringContainsString('annulée', mb_strtolower($page->text()));
    }

    public function testLaSituationFinanciereEstAffichee(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_SUPERVISEUR);

        $texte = preg_replace('/\s+/u', ' ', $this->ouvrir(StatutCommandeMarche::EN_COURSE)->text()) ?? '';

        self::assertStringContainsString('Budget confié', $texte);
        self::assertStringContainsString('50 000', $texte);
        self::assertStringContainsString('30 000', $texte);
        self::assertStringContainsString('Monnaie à rendre', $texte);
    }

    public function testLesDepensesEtLeurTotalSontAffiches(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_SUPERVISEUR);

        $page = $this->ouvrir(StatutCommandeMarche::EN_COURSE);

        self::assertStringContainsString('Céréales et féculents', $page->text());
        self::assertStringContainsString('Produits frais', $page->text());
        self::assertGreaterThan(0, $page->filter('tfoot')->count(), 'Le total des dépenses doit être récapitulé.');
    }

    public function testLaListeDeCoursesEtLaLivraisonSontAffichees(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_SUPERVISEUR);

        $texte = $this->ouvrir(StatutCommandeMarche::EN_COURSE)->text();

        self::assertStringContainsString('Provisions du mois', $texte);
        self::assertStringContainsString('Liste de courses', $texte);
        self::assertStringContainsString('Livraison', $texte);
    }

    /**
     * Les transitions ouvertes sont des boutons. Sans elles, la fiche n'est
     * qu'une page de lecture, et la commande n'avance plus.
     */
    public function testLesTransitionsOuvertesSontProposees(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_SUPERVISEUR);

        $page = $this->ouvrir(StatutCommandeMarche::EN_COURSE);

        $actions = $page->filter('form[action*="/transition/"]');

        self::assertGreaterThan(0, $actions->count(), 'Au moins une transition doit être proposée.');
        self::assertStringContainsString('Achats terminés', $page->text());
    }

    /**
     * Une commande livrée est terminée : plus aucune transition, et la fiche
     * doit le dire plutôt que d'afficher une zone d'action vide.
     */
    public function testUneCommandeTermineeNOffreAucuneAction(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_SUPERVISEUR);

        $page = $this->ouvrir(StatutCommandeMarche::LIVREE);

        self::assertSame(0, $page->filter('form[action*="/transition/"]')->count());
        self::assertStringContainsString('aucune action', mb_strtolower($page->text()));
    }

    public function testLAffectationDUnCollecteurEstProposeeQuandElleEstOuverte(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_SUPERVISEUR);

        // Le jeu de données porte une commande payée, en attente d'affectation.
        $page = $this->client->request(
            'GET',
            '/admin/marche/'.$this->commande(StatutCommandeMarche::PAYEE)->getId(),
        );

        self::assertGreaterThan(
            0,
            $page->filter('form[action*="/affecter"]')->count(),
            'Une commande payée doit proposer l\'affectation d\'un collecteur.',
        );
    }

    public function testLaSaisieDUneDepenseEstProposeeSurUneCommandeEnCours(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_SUPERVISEUR);

        $page = $this->ouvrir(StatutCommandeMarche::EN_COURSE);

        self::assertGreaterThan(
            0,
            $page->filter('form[action*="/depenses/nouvelle"]')->count(),
            'Le formulaire de saisie d\'une dépense doit être présent.',
        );
    }

    // -----------------------------------------------------------------
    //  Les habilitations décident de ce qui s'affiche
    // -----------------------------------------------------------------

    /**
     * Le comptable consulte les commandes, mais ne les exécute pas : ni
     * saisie de dépense, ni suppression. C'est la séparation des tâches, vue
     * depuis l'écran.
     */
    public function testLeComptableNeVoitPasLesActionsDExecution(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_COMPTABLE);

        $page = $this->ouvrir(StatutCommandeMarche::EN_COURSE);

        $this->assertStatut(Response::HTTP_OK, $this->client->getResponse());
        self::assertSame(
            0,
            $page->filter('form[action*="/depenses/nouvelle"]')->count(),
            'La saisie de dépense relève de l\'exécution, pas de la comptabilité.',
        );
    }

    public function testUnClientNAccedePasALaFiche(): void
    {
        $this->enTantQue(JeuDeDonnees::EMAIL_CLIENT);

        $this->ouvrir(StatutCommandeMarche::EN_COURSE);

        $this->assertStatut(Response::HTTP_FORBIDDEN, $this->client->getResponse());
    }
}
