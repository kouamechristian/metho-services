<?php

namespace App\Tests\Fonctionnel\Site;

use App\DataFixtures\JeuDeDonnees;
use App\Entity\Client;
use App\Entity\User;
use App\Tests\Fonctionnel\CasApi;
use Symfony\Component\HttpFoundation\Response;

/**
 * Création d'un compte client depuis le site public.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  CE QUE CES TESTS GARDENT
 *
 *  L'inscription est le seul écran public qui crée un **compte de
 *  connexion**. Deux garanties y comptent plus que l'affichage :
 *
 *   • elle n'accorde que ROLE_CLIENT — aucun chemin ne doit permettre de se
 *     déclarer collaborateur depuis un formulaire ouvert à tous ;
 *   • elle crée le compte **et** sa fiche, ou ni l'un ni l'autre — un compte
 *     orphelin se connecterait sur un espace vide, sans rien pouvoir faire.
 *
 *  Le reste — pièges anti-robots, unicité de l'adresse — protège la première
 *  de ces deux garanties.
 * ─────────────────────────────────────────────────────────────────────────
 */
final class InscriptionTest extends CasApi
{
    /**
     * Chaque test part avec son quota d'inscriptions intact.
     *
     * CasApi donne déjà une adresse IP par test, ce qui suffit à les isoler
     * les uns des autres. Cela ne suffit pas à les isoler d'**eux-mêmes** :
     * le compteur du limiteur vit dans le cache, qui survit à la fin de
     * l'exécution. Une inscription réussie consomme un jeton sur trois, si
     * bien qu'à la quatrième exécution de la suite dans l'heure, ces tests se
     * mettraient à échouer sans qu'une seule ligne de code ait changé.
     *
     * Le compteur est donc remis à zéro ici : un test qui se relance est un
     * visiteur qui se présente pour la première fois.
     */
    protected function setUp(): void
    {
        parent::setUp();

        /** @var \Symfony\Component\RateLimiter\RateLimiterFactory $limiteur */
        $limiteur = static::getContainer()->get('limiter.inscription_publique');
        $limiteur->create($this->client->getServerParameter('REMOTE_ADDR'))->reset();
    }

    /**
     * Champs d'un formulaire d'inscription valide.
     *
     * L'horodatage est reculé : un envoi instantané est refusé par le piège
     * de temps de saisie de ProtectionAntiSpamType.
     *
     * @return array<string, string>
     */
    private function champsValides(string $email = 'nouvelle.cliente@exemple.ci'): array
    {
        return [
            'inscription[prenom]' => 'Awa',
            'inscription[nom]' => 'Kouassi',
            'inscription[email]' => $email,
            'inscription[telephone]' => '+225 07 88 77 66 55',
            'inscription[lieuHabitation]' => 'Cocody Angré, Abidjan',
            'inscription[motDePasse][first]' => 'motdepasse-solide',
            'inscription[motDePasse][second]' => 'motdepasse-solide',
            'inscription[antispam][ouvertureLe]' => (string) (time() - 30),
        ];
    }

    /**
     * @param array<string, string> $champs
     */
    private function soumettre(array $champs): void
    {
        $page = $this->client->request('GET', '/inscription');
        $formulaire = $page->filter('form')->form();

        foreach ($champs as $nom => $valeur) {
            $formulaire[$nom] = $valeur;
        }

        $this->client->submit($formulaire);
    }

    // -----------------------------------------------------------------
    //  La page
    // -----------------------------------------------------------------

    public function testLaPageEstOuverteAuxVisiteursAnonymes(): void
    {
        $this->client->request('GET', '/inscription');

        $this->assertStatut(
            Response::HTTP_OK,
            $this->client->getResponse(),
            'Un visiteur doit pouvoir atteindre le formulaire d\'inscription sans être connecté.',
        );
    }

    /**
     * Les trois protections des formulaires publics. Le pot de miel et
     * l'horodatage sont posés par ProtectionAntiSpamType, mais rien ne
     * garantit qu'un gabarit les rende : oubliés, ils désarment la protection
     * sans qu'aucune erreur ne le signale.
     */
    public function testLeFormulairePorteSesProtections(): void
    {
        $page = $this->client->request('GET', '/inscription');
        $formulaire = $page->filter('form');

        $this->assertGreaterThan(
            0,
            $formulaire->filter('input[name*="_token"]')->count(),
            'Le jeton CSRF doit être présent.',
        );

        $this->assertGreaterThan(
            0,
            $formulaire->filter('input[name*="complement"]')->count(),
            'Le pot de miel doit être présent.',
        );

        $this->assertGreaterThan(
            0,
            $formulaire->filter('input[name*="ouvertureLe"]')->count(),
            'L\'horodatage d\'ouverture doit voyager avec la soumission.',
        );
    }

    /**
     * Un formulaire d'inscription sans chemin de retour vers la connexion
     * enferme dehors celui qui a déjà un compte et s'est trompé de page.
     */
    public function testLaPageMeneALaConnexion(): void
    {
        $page = $this->client->request('GET', '/inscription');

        $this->assertGreaterThan(
            0,
            $page->filter('a[href="/connexion"]')->count(),
            'La page doit proposer la connexion à qui possède déjà un compte.',
        );
    }

    /**
     * Le pendant : la page de connexion doit mener à l'inscription. C'est
     * elle que vise le bouton « Mon Compte » du site public — sans ce lien,
     * l'inscription n'est atteignable par aucune navigation.
     */
    public function testLaPageDeConnexionMeneALInscription(): void
    {
        $page = $this->client->request('GET', '/connexion');

        $this->assertGreaterThan(
            0,
            $page->filter('a[href="/inscription"]')->count(),
            'La page de connexion doit mener au formulaire d\'inscription.',
        );
    }

    public function testUnVisiteurDejaConnecteEstRenvoyeVersSonEspace(): void
    {
        $this->client->loginUser($this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_CLIENT]));

        $this->client->request('GET', '/inscription');

        $this->assertResponseRedirects(
            '/espace-client',
            null,
            'Quelqu\'un de déjà connecté n\'a pas de compte à créer.',
        );
    }

    // -----------------------------------------------------------------
    //  L'inscription elle-même
    // -----------------------------------------------------------------

    public function testUneInscriptionCreeLeCompteEtSaFicheClient(): void
    {
        $this->soumettre($this->champsValides());

        $this->assertResponseRedirects('/espace-client', null, 'L\'inscription doit mener à l\'espace client.');

        $this->em()->clear();

        $compte = $this->trouver(User::class, ['email' => 'nouvelle.cliente@exemple.ci']);
        $fiche = $this->trouver(Client::class, ['user' => $compte]);

        $this->assertSame('Awa', $compte->getPrenom());
        $this->assertSame('Kouassi', $compte->getNom());
        $this->assertTrue($compte->isActif(), 'Un compte tout juste créé doit pouvoir se connecter.');

        // Le nom de la fiche, faute de raison sociale, est le nom complet.
        $this->assertSame('Awa Kouassi', $fiche->getNom());
        $this->assertSame('Cocody Angré, Abidjan', $fiche->getLieuHabitation());
        $this->assertCount(
            1,
            $fiche->getTelephones(),
            'Le numéro saisi doit devenir le téléphone principal de la fiche.',
        );
    }

    /**
     * La garantie centrale : un formulaire ouvert à tous ne doit accorder que
     * ROLE_CLIENT, quoi qu'il reçoive. Le service ne lit aucun rôle transmis,
     * ce test le vérifie de bout en bout.
     */
    public function testUneInscriptionNAccordeQueLeRoleClient(): void
    {
        $this->soumettre($this->champsValides());
        $this->em()->clear();

        $compte = $this->trouver(User::class, ['email' => 'nouvelle.cliente@exemple.ci']);

        $this->assertSame(
            [User::ROLE_CLIENT, User::ROLE_USER],
            $compte->getRoles(),
            'L\'inscription ne doit accorder que ROLE_CLIENT.',
        );
    }

    /**
     * Inscription et connexion en un seul geste, comme le fait l'API en
     * délivrant ses jetons. Sans cela, la redirection vers l'espace client
     * renverrait aussitôt sur le formulaire de connexion.
     */
    public function testLInscritEstConnecteDansLaFoulee(): void
    {
        $this->soumettre($this->champsValides());

        $this->client->followRedirect();

        $this->assertStatut(
            Response::HTTP_OK,
            $this->client->getResponse(),
            'L\'inscrit doit atteindre son espace sans repasser par la connexion.',
        );
    }

    /**
     * Un compte qu'on ne peut pas quitter est un cul-de-sac.
     *
     * La règle `^/admin` du contrôle d'accès s'applique **avant** l'écouteur
     * de déconnexion : sans l'exception posée dans security.yaml, un client —
     * qui n'a pas BACKOFFICE_ACCESS — reçoit un 403 et reste connecté. Le
     * défaut ne se voyait pas tant que seul le personnel avait un compte.
     */
    public function testUnClientPeutSeDeconnecter(): void
    {
        $this->soumettre($this->champsValides());
        $this->client->followRedirect();

        $this->client->request('GET', '/deconnexion');

        $this->assertResponseRedirects('/connexion', null, 'La déconnexion doit aboutir.');

        // Et la session doit réellement être close : l'espace client renvoie
        // désormais sur la connexion.
        $this->client->request('GET', '/espace-client');

        $this->assertResponseRedirects(
            'http://localhost/connexion',
            null,
            'Une fois déconnecté, l\'espace client ne doit plus s\'ouvrir.',
        );
    }

    /**
     * Le lien qui rend la déconnexion atteignable. La maquette du site public
     * ne prévoyait qu'un bouton de compte : sans ce complément, la sortie
     * existe mais rien n'y mène.
     */
    public function testLeSiteAfficheUneSortieAuxVisiteursConnectes(): void
    {
        $this->soumettre($this->champsValides());
        $page = $this->client->followRedirect();

        $this->assertGreaterThan(
            0,
            $page->filter('a[href="/deconnexion"]')->count(),
            'Un visiteur connecté doit avoir un moyen visible de se déconnecter.',
        );
    }

    /**
     * Une entreprise commande sous sa raison sociale : c'est elle qui doit
     * figurer sur la fiche — et donc sur les devis et factures —, tandis que
     * le compte reste celui de la personne qui se connecte.
     */
    public function testLaRaisonSocialeDevientLeNomDeLaFiche(): void
    {
        $champs = $this->champsValides();
        $champs['inscription[nomClient]'] = 'Établissements Kouassi & Fils';

        $this->soumettre($champs);
        $this->em()->clear();

        $compte = $this->trouver(User::class, ['email' => 'nouvelle.cliente@exemple.ci']);
        $fiche = $this->trouver(Client::class, ['user' => $compte]);

        $this->assertSame('Établissements Kouassi & Fils', $fiche->getNom());
        $this->assertSame('Kouassi', $compte->getNom(), 'Le compte reste celui de la personne.');
    }

    // -----------------------------------------------------------------
    //  Ce qui est refusé
    // -----------------------------------------------------------------

    public function testUneAdresseDejaUtiliseeEstRefuseeSansRienCreer(): void
    {
        $avant = $this->em()->getRepository(User::class)->count([]);

        $this->soumettre($this->champsValides(JeuDeDonnees::EMAIL_CLIENT));

        $this->assertStatut(
            Response::HTTP_UNPROCESSABLE_ENTITY,
            $this->client->getResponse(),
            'Une adresse déjà prise doit renvoyer le formulaire, pas créer un doublon.',
        );

        $this->em()->clear();

        $this->assertSame(
            $avant,
            $this->em()->getRepository(User::class)->count([]),
            'Aucun compte ne doit être créé.',
        );

        $this->assertStringContainsString(
            'Un compte existe déjà pour cette adresse e-mail.',
            (string) $this->client->getResponse()->getContent(),
            'Le motif du refus doit être affiché au visiteur.',
        );
    }

    /**
     * Le seuil est celui d'InscriptionClient. Le formulaire le fait respecter
     * en amont pour éviter un aller-retour, mais le service resterait le
     * dernier mot : les deux doivent refuser la même chose.
     */
    public function testUnMotDePasseTropCourtEstRefuse(): void
    {
        $avant = $this->em()->getRepository(User::class)->count([]);

        $champs = $this->champsValides();
        $champs['inscription[motDePasse][first]'] = 'court';
        $champs['inscription[motDePasse][second]'] = 'court';

        $this->soumettre($champs);
        $this->em()->clear();

        $this->assertSame(
            $avant,
            $this->em()->getRepository(User::class)->count([]),
            'Un mot de passe trop court ne doit créer aucun compte.',
        );
    }

    public function testDeuxMotsDePasseDiscordantsSontRefuses(): void
    {
        $avant = $this->em()->getRepository(User::class)->count([]);

        $champs = $this->champsValides();
        $champs['inscription[motDePasse][second]'] = 'motdepasse-different';

        $this->soumettre($champs);
        $this->em()->clear();

        $this->assertSame(
            $avant,
            $this->em()->getRepository(User::class)->count([]),
            'Une confirmation discordante ne doit créer aucun compte.',
        );
    }

    /**
     * Les pièges ne sont pas décoratifs : un robot remplit tout ce qu'il
     * trouve, pot de miel compris.
     */
    public function testUneSoumissionDeRobotNeCreeAucunCompte(): void
    {
        $avant = $this->em()->getRepository(User::class)->count([]);

        $champs = $this->champsValides('robot@exemple.ci');
        $champs['inscription[antispam][complement]'] = 'https://spam.example';

        $this->soumettre($champs);
        $this->em()->clear();

        $this->assertSame(
            $avant,
            $this->em()->getRepository(User::class)->count([]),
            'Une soumission piégée ne doit créer aucun compte.',
        );
    }

    /**
     * Un refus des pièges ne signale aucun champ : la bannière ne doit donc
     * pas inviter à en corriger.
     *
     * ─────────────────────────────────────────────────────────────────────
     *  CE QUE CE TEST EMPÊCHE DE REVENIR
     *
     *  La bannière annonçait « Corrigez les points signalés ci-dessous »
     *  quelle que soit la cause, et le seul texte affiché en dessous répétait
     *  la bannière au mot près. Le visiteur cherchait un champ fautif qui
     *  n'existait pas — un cul-de-sac complet, signalé depuis le navigateur.
     * ─────────────────────────────────────────────────────────────────────
     */
    public function testUnRefusAntiRobotNInvitePasACorrigerDesChampsInexistants(): void
    {
        $champs = $this->champsValides();
        // Envoi instantané : ce que fait un robot, et ce que fait aussi un
        // visiteur dont le navigateur remplit tout d'un clic.
        $champs['inscription[antispam][ouvertureLe]'] = (string) time();

        $this->soumettre($champs);

        $page = (string) $this->client->getResponse()->getContent();

        self::assertStringNotContainsString(
            'Corrigez les points signalés',
            $page,
            'Aucun champ n\'est en cause : ne pas demander d\'en corriger.',
        );
        self::assertStringContainsString(
            'Renvoyez le formulaire',
            $page,
            'Le refus doit dire quoi faire.',
        );
    }

    /**
     * Ce qui rend le renvoi possible : l'horodatage d'ouverture est **conservé**
     * dans le formulaire réaffiché.
     *
     * S'il était régénéré, chaque renvoi repartirait de zéro et le visiteur
     * ne franchirait jamais le délai minimal — le refus deviendrait définitif.
     */
    public function testLHorodatageEstConserveDansLeFormulaireReaffiche(): void
    {
        $champs = $this->champsValides();
        $ouverture = (string) time();
        $champs['inscription[antispam][ouvertureLe]'] = $ouverture;

        $this->soumettre($champs);

        $reaffiche = $this->client->getCrawler()->filter('form')->form();

        self::assertSame(
            $ouverture,
            $reaffiche['inscription[antispam][ouvertureLe]']->getValue(),
            'Le renvoi doit être mesuré depuis l\'affichage initial, pas depuis le refus.',
        );
    }

    /**
     * Le second piège : personne ne remplit six champs en moins de trois
     * secondes.
     */
    public function testUneSoumissionInstantaneeNeCreeAucunCompte(): void
    {
        $avant = $this->em()->getRepository(User::class)->count([]);

        $champs = $this->champsValides('trop.rapide@exemple.ci');
        $champs['inscription[antispam][ouvertureLe]'] = (string) time();

        $this->soumettre($champs);
        $this->em()->clear();

        $this->assertSame(
            $avant,
            $this->em()->getRepository(User::class)->count([]),
            'Une soumission instantanée ne doit créer aucun compte.',
        );
    }

    /**
     * La limitation de débit est le seul rempart contre une campagne
     * délibérée : les pièges n'arrêtent que les robots ordinaires. Le quota
     * est de trois inscriptions par heure et par adresse IP.
     */
    public function testAuDelaDuQuotaLesInscriptionsSontRefusees(): void
    {
        // Le quota est intact : setUp() l'a remis à zéro.
        for ($tentative = 1; $tentative <= 3; ++$tentative) {
            $this->soumettre($this->champsValides(sprintf('quota%d@exemple.ci', $tentative)));

            $this->assertResponseRedirects(
                '/espace-client',
                null,
                sprintf('L\'inscription n° %d est dans le quota et doit aboutir.', $tentative),
            );

            // Les suivantes doivent partir d'un visiteur anonyme : le
            // contrôleur renvoie sur l'espace client quiconque est déjà
            // connecté, et le quota ne serait jamais atteint. La session est
            // jetée plutôt que fermée par la route de déconnexion — ce qui est
            // éprouvé ici, c'est le quota, pas le pare-feu.
            $this->client->getCookieJar()->clear();
        }

        $this->soumettre($this->champsValides('quota4@exemple.ci'));

        $this->assertStatut(
            Response::HTTP_TOO_MANY_REQUESTS,
            $this->client->getResponse(),
            'La quatrième inscription dépasse le quota horaire.',
        );

        $this->em()->clear();

        $this->assertNull(
            $this->em()->getRepository(User::class)->findOneBy(['email' => 'quota4@exemple.ci']),
            'Une inscription refusée pour dépassement de quota ne doit rien créer.',
        );
    }
}
