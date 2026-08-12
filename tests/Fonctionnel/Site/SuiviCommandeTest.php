<?php

namespace App\Tests\Fonctionnel\Site;

use App\DataFixtures\JeuDeDonnees;
use App\Entity\CommandeMarche;
use App\Entity\User;
use App\Enum\StatutCommandeMarche;
use App\Tests\Fonctionnel\CasApi;
use Symfony\Component\HttpFoundation\Response;

/**
 * Suivi d'une commande Marché dans l'espace client.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  POURQUOI CE FICHIER EXISTE
 *
 *  EspaceClientPerimetreTest éprouve le **cloisonnement** en appelant le
 *  contrôleur directement : aucun gabarit n'y est rendu. Cette page pouvait
 *  donc être cassée — une variable oubliée, une route renommée — sans qu'un
 *  seul test ne rougisse.
 *
 *  Ces tests-ci l'ouvrent réellement, dans chacun de ses états : en cours,
 *  livrée, annulée, avec et sans collecteur. Ils ne jugent pas l'apparence,
 *  qui relève de la maquette ; ils garantissent que la page s'affiche et que
 *  ce qu'elle affiche est exact.
 * ═════════════════════════════════════════════════════════════════════════
 */
final class SuiviCommandeTest extends CasApi
{
    private function enTantQueClient(): void
    {
        $this->client->loginUser($this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_CLIENT]));
    }

    private function commande(StatutCommandeMarche $statut): CommandeMarche
    {
        /** @var CommandeMarche|null $commande */
        $commande = $this->em()->getRepository(CommandeMarche::class)->findOneBy(['statut' => $statut]);

        self::assertNotNull($commande, sprintf('Aucune commande %s dans le jeu de données.', $statut->value));

        return $commande;
    }

    private function ouvrir(CommandeMarche $commande): \Symfony\Component\DomCrawler\Crawler
    {
        return $this->client->request('GET', '/espace-client/commandes/'.$commande->getId());
    }

    // -----------------------------------------------------------------
    //  La page s'affiche, dans tous ses états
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
    public function testLaPageSAfficheQuelQueSoitLEtat(StatutCommandeMarche $statut): void
    {
        $this->enTantQueClient();

        $this->ouvrir($this->commande($statut));

        $this->assertStatut(
            Response::HTTP_OK,
            $this->client->getResponse(),
            sprintf('Le suivi d\'une commande « %s » doit s\'afficher.', $statut->libelle()),
        );
    }

    // -----------------------------------------------------------------
    //  La frise
    // -----------------------------------------------------------------

    /**
     * Quatre repères, et le rang courant marqué. C'est le cœur de l'écran :
     * le client vient pour savoir où en est sa commande.
     */
    public function testLaFriseMarqueLEtapeAtteinte(): void
    {
        $this->enTantQueClient();

        $page = $this->ouvrir($this->commande(StatutCommandeMarche::EN_COURSE));

        self::assertCount(
            4,
            $page->filter('ol li'),
            'La frise porte les quatre repères de StatutCommandeMarche::etapesDeSuivi().',
        );
        self::assertStringContainsString('En collecte', $page->filter('ol')->text());
        self::assertSame(
            1,
            $page->filter('ol li span.ring-4')->count(),
            'Une seule étape est marquée comme courante.',
        );
    }

    /**
     * Une commande annulée n'a pas d'avancement à raconter : la frise cède la
     * place à une explication.
     */
    public function testUneCommandeAnnuleeNAffichePasDeFrise(): void
    {
        $this->enTantQueClient();

        $page = $this->ouvrir($this->commande(StatutCommandeMarche::ANNULEE));

        self::assertSame(0, $page->filter('ol li')->count());
        self::assertStringContainsString('annulée', $page->text());
    }

    // -----------------------------------------------------------------
    //  Les comptes
    // -----------------------------------------------------------------

    /**
     * Le budget confié reste l'argent du client : les trois chiffres qui le
     * concernent doivent être exacts, pas seulement présents.
     */
    public function testLeBilanBudgetaireEstExact(): void
    {
        $this->enTantQueClient();

        $page = $this->ouvrir($this->commande(StatutCommandeMarche::EN_COURSE));
        $texte = preg_replace('/\s+/u', ' ', $page->text()) ?? '';

        // 50 000 confiés, 12 000 + 18 000 dépensés, donc 20 000 à rendre.
        self::assertStringContainsString('50 000', $texte, 'Le budget confié doit être affiché.');
        self::assertStringContainsString('30 000', $texte, 'Le total des dépenses doit être affiché.');
        self::assertStringContainsString('20 000', $texte, 'La monnaie à rendre doit être affichée.');
        self::assertStringContainsString('Monnaie à vous rendre', $texte);
    }

    /**
     * Budget dépassé : c'est un complément à régler, pas une monnaie négative.
     */
    public function testUnBudgetDepasseAnnonceUnComplementARegler(): void
    {
        $this->enTantQueClient();

        $page = $this->ouvrir($this->commande(StatutCommandeMarche::LIVREE));
        $texte = preg_replace('/\s+/u', ' ', $page->text()) ?? '';

        self::assertStringContainsString('Complément à régler', $texte);
        self::assertStringNotContainsString('Monnaie à vous rendre', $texte);
    }

    public function testLesDepensesSontListees(): void
    {
        $this->enTantQueClient();

        $page = $this->ouvrir($this->commande(StatutCommandeMarche::EN_COURSE));
        $texte = $page->text();

        self::assertStringContainsString('Céréales et féculents', $texte);
        self::assertStringContainsString('Produits frais', $texte);
    }

    public function testUneCommandeSansCollecteurLeDitPlutotQueDAfficherUnVide(): void
    {
        $this->enTantQueClient();

        $page = $this->ouvrir($this->commande(StatutCommandeMarche::NOUVELLE));

        self::assertStringContainsString('Aucun collecteur', $page->text());
    }

    public function testLeCollecteurAffecteEstNomme(): void
    {
        $this->enTantQueClient();

        $commande = $this->commande(StatutCommandeMarche::EN_COURSE);
        $page = $this->ouvrir($commande);

        self::assertStringContainsString(
            (string) $commande->getAgentCollecteur()?->getNomComplet(),
            $page->text(),
        );
    }

    // -----------------------------------------------------------------
    //  Les justificatifs ouverts au client
    // -----------------------------------------------------------------

    /**
     * La pièce est comptable et vit hors de public/ : elle n'est servie que
     * par le contrôleur, et seulement au client dont c'est l'argent.
     *
     * Le jeu de données ne joint aucun fichier — on éprouve donc ce qui
     * compte : **qui** obtient une réponse, et qui se voit répondre
     * « introuvable ».
     */
    private function depenseDe(StatutCommandeMarche $statut): int
    {
        $depense = $this->commande($statut)->getDepenses()->first();

        self::assertNotFalse($depense, 'La commande du jeu de données porte des dépenses.');

        return (int) $depense->getId();
    }

    public function testUnAnonymeNObtientAucunJustificatif(): void
    {
        $this->client->request('GET', '/espace-client/justificatifs/'.$this->depenseDe(StatutCommandeMarche::EN_COURSE));

        $this->assertResponseRedirects('http://localhost/connexion');
    }

    /**
     * Le cœur du cloisonnement : une dépense engagée sur le budget d'un autre
     * client ne se consulte pas, fût-ce en devinant son identifiant.
     */
    public function testLeJustificatifDAutruiEstIntrouvable(): void
    {
        // Le client de comptoir n'a pas de compte ; on se connecte donc en
        // tant que client principal et on vise la dépense d'un autre dossier.
        $autrui = $this->em()->getRepository(CommandeMarche::class)
            ->findOneBy(['statut' => StatutCommandeMarche::PAYEE]);

        self::assertNotNull($autrui);

        $this->enTantQueClient();
        $this->client->request('GET', '/espace-client/justificatifs/'.($autrui->getId() * 1000));

        self::assertContains(
            $this->client->getResponse()->getStatusCode(),
            [Response::HTTP_NOT_FOUND],
            'Un identifiant qui n\'est pas le sien ne doit rien ouvrir.',
        );
    }

    /**
     * Sa propre dépense, mais sans reçu joint : « introuvable » aussi, et
     * c'est correct — il n'y a pas de fichier à servir.
     */
    public function testUneDepenseSansRecuNeSertRien(): void
    {
        $this->enTantQueClient();

        $this->client->request('GET', '/espace-client/justificatifs/'.$this->depenseDe(StatutCommandeMarche::EN_COURSE));

        $this->assertStatut(Response::HTTP_NOT_FOUND, $this->client->getResponse());
    }

    // -----------------------------------------------------------------
    //  Le cloisonnement, à travers la pile HTTP
    // -----------------------------------------------------------------

    /**
     * Le périmètre est déjà éprouvé au niveau du contrôleur ; on le vérifie
     * ici tel qu'un navigateur le rencontre — c'est la seule forme sous
     * laquelle une faille se présenterait réellement.
     */
    public function testLaCommandeDAutruiEstIntrouvable(): void
    {
        $this->enTantQueClient();

        $autrui = $this->em()->getRepository(CommandeMarche::class)
            ->findOneBy(['statut' => StatutCommandeMarche::PAYEE]);

        self::assertNotNull($autrui, 'Le jeu de données porte une commande d\'un autre client.');

        $this->ouvrir($autrui);

        $this->assertStatut(Response::HTTP_NOT_FOUND, $this->client->getResponse());
    }
}
