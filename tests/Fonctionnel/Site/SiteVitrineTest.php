<?php

namespace App\Tests\Fonctionnel\Site;

use App\DataFixtures\JeuDeDonnees;
use App\Tests\Fonctionnel\CasApi;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pages publiques du site vitrine.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  CE QUE CES TESTS ATTRAPENT
 *
 *  Un gabarit Twig ne se compile pas au déploiement : une route mal nommée
 *  dans un `path()`, une macro renommée, une variable absente ne se voient
 *  qu'en ouvrant la page. `lint:twig` valide la syntaxe, pas les
 *  destinations — `path('app_route_qui_nexiste_pas')` passe le lint et casse
 *  à l'affichage.
 *
 *  Ces tests ouvrent donc réellement chaque page publique. Ils ne jugent pas
 *  l'apparence, qui relève de la maquette ; ils garantissent que la coquille
 *  reprise de celle-ci reste branchée sur des routes qui existent.
 * ─────────────────────────────────────────────────────────────────────────
 */
final class SiteVitrineTest extends CasApi
{
    /**
     * Toutes les pages ouvertes à un visiteur anonyme.
     *
     * @return iterable<string, array{string}>
     */
    public static function pagesPubliques(): iterable
    {
        yield 'accueil' => ['/'];
        yield 'pôle Marché' => ['/marche'];
        yield 'pôle Prestations' => ['/prestations'];
        yield 'pôle Location' => ['/location'];
        yield 'demande de commande' => ['/demandes/commande'];
        yield 'demande de prestation' => ['/demandes/prestation'];
        yield 'demande de réservation' => ['/demandes/reservation'];
        yield 'applications mobiles' => ['/telechargements'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pagesPubliques')]
    public function testChaquePagePubliqueSAfficheSansErreur(string $chemin): void
    {
        $this->client->request('GET', $chemin);

        $this->assertStatut(
            Response::HTTP_OK,
            $this->client->getResponse(),
            sprintf('La page %s ne s\'affiche pas.', $chemin),
        );
    }

    // -----------------------------------------------------------------
    //  La coquille reprise de la maquette
    // -----------------------------------------------------------------

    /**
     * L'en-tête et le pied de page viennent de la maquette et sont partagés
     * par toutes les pages publiques : s'ils cassent, tout le site casse.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('pagesPubliques')]
    public function testChaquePagePorteLEnTeteEtLePiedDeLaMaquette(string $chemin): void
    {
        $page = $this->client->request('GET', $chemin);

        // La barre collante de la maquette. Il existe un second `<nav>` sur la
        // page — celui du panneau mobile — d'où le sélecteur sur `sticky`.
        $this->assertSame(
            1,
            $page->filter('nav.sticky')->count(),
            'La barre de navigation de la maquette doit être présente, et une seule fois.',
        );

        $this->assertGreaterThan(
            0,
            $page->filter('footer')->count(),
            'Le pied de page de la maquette doit être présent.',
        );

        // Les quatre liens de la maquette mènent aux quatre pages réelles.
        foreach (['/', '/marche', '/prestations', '/location'] as $destination) {
            $this->assertGreaterThan(
                0,
                $page->filter(sprintf('nav a[href="%s"]', $destination))->count(),
                sprintf('Le lien de navigation vers %s manque.', $destination),
            );
        }
    }

    /**
     * La maquette d'accueil n'affiche la navigation qu'au-dessus de `md` et ne
     * prévoit rien en dessous. La barre basse, reprise de la maquette du pôle
     * Marché, comble ce manque : sans elle, un visiteur sur téléphone
     * n'atteint aucun pôle.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('pagesPubliques')]
    public function testUneBarreDeNavigationBasseCouvreLeMobile(string $chemin): void
    {
        $page = $this->client->request('GET', $chemin);

        $barre = $page->filter('nav.md\\:hidden.fixed');

        $this->assertSame(1, $barre->count(), 'La barre de navigation mobile doit être présente.');
        $this->assertSame(5, $barre->filter('a')->count(), 'Elle porte les cinq entrées de la maquette.');
    }

    /**
     * La barre basse est `fixed` : sans réserve en pied, elle recouvrirait la
     * fin de chaque page sur téléphone.
     */
    public function testLeContenuMenageUneReservePourLaBarreBasse(): void
    {
        $page = $this->client->request('GET', '/');

        $this->assertSame(
            1,
            $page->filter('main.pb-20')->count(),
            'Le contenu doit dégager la barre basse sous md.',
        );
    }

    /**
     * Sur chaque page de pôle, la barre basse doit désigner le pôle courant :
     * c'est le seul repère de position dont dispose un visiteur sur téléphone.
     */
    public function testLaBarreBasseDesigneLePoleCourant(): void
    {
        foreach ([
            '/' => 'Accueil',
            '/marche' => 'Marché',
            '/prestations' => 'Prestations',
            '/location' => 'Location',
        ] as $chemin => $libelle) {
            $page = $this->client->request('GET', $chemin);

            $courant = $page->filter('nav.fixed a[aria-current="page"]');

            $this->assertSame(1, $courant->count(), sprintf('%s : une seule entrée active attendue.', $chemin));
            $this->assertStringContainsString($libelle, $courant->text());
        }
    }

    // -----------------------------------------------------------------
    //  Le bouton « Mon Compte »
    // -----------------------------------------------------------------

    /**
     * La maquette porte un bouton « Mon Compte » sans destination. Pour un
     * visiteur, il mène à la connexion.
     */
    public function testLeBoutonDeCompteMeneALaConnexionPourUnVisiteur(): void
    {
        $page = $this->client->request('GET', '/');

        $bouton = $page->filter('nav a[href="/connexion"]');

        $this->assertGreaterThan(0, $bouton->count());
        $this->assertStringContainsString('Mon Compte', $bouton->text());
    }

    /**
     * Une fois connecté, le même bouton mène là où il y a quelque chose à
     * voir : le dossier du client, et non le formulaire de connexion.
     */
    public function testLeBoutonDeCompteMeneALEspaceUneFoisConnecte(): void
    {
        $this->client->loginUser($this->utilisateurClient());

        $page = $this->client->request('GET', '/');

        $bouton = $page->filter('nav a[href="/espace-client"]');

        $this->assertGreaterThan(0, $bouton->count(), 'Un client connecté doit être mené à son espace.');
        $this->assertStringContainsString('Mon Espace', $bouton->text());
    }

    // -----------------------------------------------------------------
    //  Les appels à l'action de la page d'accueil
    // -----------------------------------------------------------------

    /**
     * Les boutons de la maquette pointent tous vers `#`. Ceux de la page
     * d'accueil doivent mener aux formulaires et au catalogue réels — c'est
     * la seule chose que l'intégration change à la maquette.
     */
    public function testLesBoutonsDeLAccueilMenentAuxPagesReelles(): void
    {
        $page = $this->client->request('GET', '/');

        foreach ([
            '/demandes/commande' => 'Commander maintenant',
            '/location' => 'Voir le catalogue',
        ] as $destination => $libelle) {
            $this->assertGreaterThan(
                0,
                $page->filter(sprintf('a[href="%s"]', $destination))->count(),
                sprintf('Le bouton « %s » doit mener à %s.', $libelle, $destination),
            );
        }

        // Le bouton « Découvrir nos services » reste une ancre interne.
        $this->assertGreaterThan(0, $page->filter('a[href="#poles"]')->count());
        $this->assertGreaterThan(0, $page->filter('#poles')->count(), 'L\'ancre visée doit exister.');
    }

    /**
     * Les trois pôles de la maquette sont bien les trois pôles de l'agence.
     */
    public function testLaPageDAccueilPresenteLesTroisPoles(): void
    {
        $page = $this->client->request('GET', '/');
        $texte = $page->text();

        foreach (['Pôle Marché', 'Pôle Prestations', 'Pôle Location'] as $pole) {
            $this->assertStringContainsString($pole, $texte);
        }
    }

    /**
     * Le conteneur `.vitrine` rétablit l'échelle d'arrondis de la maquette.
     * Sans lui, la page s'affiche avec les rayons du back office — plus ronds
     * que ceux dessinés (voir assets/styles/app.css).
     */
    public function testLesPagesReprisesDUneMaquettePortentSonConteneur(): void
    {
        foreach (['/', '/marche'] as $chemin) {
            $page = $this->client->request('GET', $chemin);

            $this->assertSame(1, $page->filter('.vitrine')->count(), sprintf('%s doit porter `.vitrine`.', $chemin));
        }
    }

    // -----------------------------------------------------------------
    //  Page du pôle Marché
    // -----------------------------------------------------------------

    /**
     * Les sections de la maquette Marché, et les ancres que ses boutons
     * visent. Une ancre morte ne casse rien de visible : elle ne fait
     * simplement rien au clic, et personne ne s'en aperçoit avant longtemps.
     */
    public function testLaPageMarcheReprendLesSectionsDeLaMaquette(): void
    {
        $page = $this->client->request('GET', '/marche');

        foreach (['#how-it-works', '#categories', '#tarifs'] as $ancre) {
            $this->assertSame(
                1,
                $page->filter($ancre)->count(),
                sprintf('La section %s de la maquette doit exister.', $ancre),
            );

            $this->assertGreaterThan(
                0,
                $page->filter(sprintf('a[href="%s"]', $ancre))->count(),
                sprintf('Aucun lien ne mène à %s.', $ancre),
            );
        }
    }

    /**
     * Les quatre catégories de la maquette sont illustratives — le pôle Marché
     * ne tient aucun catalogue d'articles. Chacune mène donc au formulaire de
     * commande, seul endroit où le client dicte sa liste.
     */
    public function testLesCategoriesMenentAuFormulaireDeCommande(): void
    {
        $page = $this->client->request('GET', '/marche');

        $cartes = $page->filter('#categories a[href="/demandes/commande"]');

        $this->assertSame(4, $cartes->count(), 'Les quatre catégories de la maquette doivent être présentes.');
    }

    /**
     * Tous les appels à l'action de la page mènent au dépôt de commande. La
     * maquette les laisse sur `#` : c'est le seul point que l'intégration
     * change.
     */
    public function testTousLesAppelsALActionMenentAuDepotDeCommande(): void
    {
        $page = $this->client->request('GET', '/marche');

        // Quatre cartes de catégorie, « Commander ce panier » et le bouton
        // final : six chemins vers le dépôt depuis le contenu de la maquette.
        $this->assertSame(
            6,
            $page->filter('.vitrine a[href="/demandes/commande"]')->count(),
            'Les boutons de la maquette doivent tous mener au formulaire.',
        );

        $this->assertSame(
            0,
            $page->filter('.vitrine a[href="#"]')->count(),
            'Aucun lien de la maquette ne doit rester sur « # ».',
        );
    }

    /**
     * Les flèches du carrousel : la maquette les dessine sans les brancher.
     * Le repère `data-defilement` est ce que lit assets/vitrine.js pour leur
     * donner un effet.
     */
    public function testLesFlechesDuCarrouselSontBranchees(): void
    {
        $page = $this->client->request('GET', '/marche');

        $this->assertSame(2, $page->filter('button[data-defilement]')->count());
        $this->assertSame(1, $page->filter('[data-carrousel]')->count());
    }

    // -----------------------------------------------------------------
    //  Page du pôle Prestations
    // -----------------------------------------------------------------

    /**
     * Le formulaire de la maquette ne part nulle part : ni action, ni méthode,
     * et un script qui simule l'envoi. Celui qui est rendu doit être le vrai —
     * donc pointer vers la route qui dépose réellement la demande.
     */
    public function testLeFormulaireDeDevisViseLaRouteQuiDeposeLaDemande(): void
    {
        $page = $this->client->request('GET', '/prestations');

        $formulaire = $page->filter('#devis form');

        $this->assertSame(1, $formulaire->count(), 'La carte de devis doit porter un formulaire.');
        $this->assertSame('/demandes/prestation', $formulaire->attr('action'));
        $this->assertSame('post', mb_strtolower((string) $formulaire->attr('method')));
    }

    /**
     * Un formulaire public sans jeton CSRF ni piège anti-robots serait une
     * porte ouverte. Les deux voyagent avec le formulaire réel : ce test
     * vérifie qu'ils sont bien rendus ici aussi.
     */
    public function testLeFormulaireDeDevisPorteSesProtections(): void
    {
        $page = $this->client->request('GET', '/prestations');
        $formulaire = $page->filter('#devis form');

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
     * Le test qui compte : une demande déposée depuis la carte de la maquette
     * doit créer un vrai dossier. La maquette se contentait d'afficher
     * « Demande envoyée ! » sans rien transmettre — un tel formulaire perdrait
     * en silence toutes les demandes reçues.
     */
    public function testUneDemandeDeposeeDepuisLaMaquetteCreeUnDossier(): void
    {
        $avant = $this->em()->getRepository(\App\Entity\Prestation::class)->count([]);

        $page = $this->client->request('GET', '/prestations');
        $formulaire = $page->filter('#devis form')->form();

        $formule = $this->trouver(\App\Entity\Formule::class, ['libelle' => 'Reportage photo']);

        $formulaire['demande_prestation[nom]'] = 'Bakayoko Salimata';
        $formulaire['demande_prestation[telephone]'] = '+225 07 11 22 33 44';
        $formulaire['demande_prestation[type]'] = 'reportage_photo';
        $formulaire['demande_prestation[formule]'] = (string) $formule->getId();
        $formulaire['demande_prestation[precisions]'] = 'Baptême, une centaine d\'invités.';

        // Un envoi instantané est refusé : c'est le piège de temps de saisie.
        // On recule donc l'horodatage, comme le ferait quelqu'un qui prend
        // quelques secondes à remplir le formulaire.
        $formulaire['demande_prestation[antispam][ouvertureLe]'] = (string) (time() - 30);

        $this->client->submit($formulaire);

        $this->assertStatut(
            Response::HTTP_OK,
            $this->client->getResponse(),
            'Le dépôt depuis la page Prestations doit aboutir.',
        );

        $this->em()->clear();

        $this->assertSame(
            $avant + 1,
            $this->em()->getRepository(\App\Entity\Prestation::class)->count([]),
            'La demande doit avoir créé une prestation.',
        );

        $this->assertStringContainsString(
            'devis',
            mb_strtolower($this->client->getResponse()->getContent() ?: ''),
            'Le visiteur doit recevoir sa confirmation de devis.',
        );
    }

    /**
     * Le pendant du test précédent : les pièges ne sont pas décoratifs. Une
     * soumission qui remplit le pot de miel — ce que fait un robot, qui
     * remplit tout ce qu'il trouve — ne doit créer aucun dossier.
     */
    public function testUneSoumissionDeRobotEstRefuseeDepuisLaMaquette(): void
    {
        $avant = $this->em()->getRepository(\App\Entity\Prestation::class)->count([]);

        $page = $this->client->request('GET', '/prestations');
        $formulaire = $page->filter('#devis form')->form();

        $formule = $this->trouver(\App\Entity\Formule::class, ['libelle' => 'Reportage photo']);

        $formulaire['demande_prestation[nom]'] = 'Robot';
        $formulaire['demande_prestation[telephone]'] = '+225 07 00 00 00 00';
        $formulaire['demande_prestation[type]'] = 'reportage_photo';
        $formulaire['demande_prestation[formule]'] = (string) $formule->getId();
        $formulaire['demande_prestation[antispam][ouvertureLe]'] = (string) (time() - 30);
        // Le champ que personne ne voit, et que seul un robot remplit.
        $formulaire['demande_prestation[antispam][complement]'] = 'https://spam.example';

        $this->client->submit($formulaire);

        $this->em()->clear();

        $this->assertSame(
            $avant,
            $this->em()->getRepository(\App\Entity\Prestation::class)->count([]),
            'Une soumission piégée ne doit créer aucun dossier.',
        );
    }

    /**
     * L'apparition au défilement laisse `visible` dans le HTML : c'est ce qui
     * garantit que le contenu s'affiche même si le script ne s'exécute pas
     * (voir assets/vitrine.js). Sans cette classe, `.reveal-on-scroll` vaut
     * `opacity: 0` — donc une page blanche.
     */
    public function testLesBlocsARevelerSontVisiblesSansJavaScript(): void
    {
        $page = $this->client->request('GET', '/prestations');

        $aReveler = $page->filter('.reveal-on-scroll');

        $this->assertGreaterThan(0, $aReveler->count());
        $this->assertSame(
            $aReveler->count(),
            $page->filter('.reveal-on-scroll.visible')->count(),
            'Chaque bloc à révéler doit naître visible.',
        );
    }

    // -----------------------------------------------------------------
    //  Page du pôle Location
    // -----------------------------------------------------------------

    /**
     * Le module « Réservation Rapide » de la maquette ne mène nulle part.
     * Celui-ci doit interroger la vraie recherche de disponibilité — en GET,
     * pour que le créneau cherché reste dans l'URL et donc partageable.
     */
    public function testLeModuleDeReservationViseLaRechercheDeDisponibilite(): void
    {
        $page = $this->client->request('GET', '/location');

        $formulaire = $page->filter('#reserver form');

        $this->assertSame(1, $formulaire->count());
        $this->assertSame('/demandes/reservation', $formulaire->attr('action'));
        $this->assertSame('get', mb_strtolower((string) $formulaire->attr('method')));
    }

    /**
     * Le test qui compte : une recherche lancée depuis la maquette doit
     * réellement chercher, et rendre des véhicules libres sur la période.
     */
    public function testUneRechercheLanceeDepuisLaMaquetteRendDesVehiculesLibres(): void
    {
        $page = $this->client->request('GET', '/location');
        $recherche = $page->filter('#reserver form')->form();

        $recherche['du'] = JeuDeDonnees::jour(60)->format('Y-m-d\TH:i');
        $recherche['au'] = JeuDeDonnees::jour(62)->format('Y-m-d\TH:i');

        $resultat = $this->client->submit($recherche);

        $this->assertStatut(Response::HTTP_OK, $this->client->getResponse());

        $resultats = $resultat->text();

        // La page de résultats désigne les véhicules par leur modèle : elle ne
        // publie pas les immatriculations, qui relèvent de l'exploitation.
        $this->assertStringContainsString(
            'Toyota Corolla',
            $resultats,
            'La recherche doit proposer le véhicule libre.',
        );

        // Un véhicule immobilisé n'est jamais proposé, quelle que soit la date.
        $this->assertStringNotContainsString(
            'Hyundai H1',
            $resultats,
            'Un véhicule en maintenance ne doit pas être proposé.',
        );
    }

    /**
     * La flotte présentée est le parc réel, non les trois véhicules nommés de
     * la maquette : afficher une Mercedes que l'agence ne possède pas serait
     * une affirmation fausse sur son inventaire.
     */
    public function testLaFlotteAffichteEstLeParcReel(): void
    {
        $page = $this->client->request('GET', '/location');
        $texte = $page->filter('#flotte')->text();

        $this->assertStringContainsString(JeuDeDonnees::VEHICULE_LIBRE_IMMAT, $texte);
        $this->assertStringContainsString('Toyota Corolla', $texte);

        $this->assertStringNotContainsString(
            'Mercedes-Benz S-Class',
            $texte,
            'Les véhicules inventés par la maquette ne doivent pas être publiés.',
        );
    }

    /**
     * Un véhicule en maintenance relève de l'exploitation : il n'a rien à
     * faire sur une page publique, pas même sous une mention « indisponible ».
     */
    public function testLaFlottePubliqueTaitLesVehiculesImmobilises(): void
    {
        $page = $this->client->request('GET', '/location');

        $this->assertStringNotContainsString(
            JeuDeDonnees::VEHICULE_MAINTENANCE_IMMAT,
            $page->filter('#flotte')->text(),
        );
    }

    /**
     * Le prix d'appel vient de la grille tarifaire, jamais du véhicule : c'est
     * la formule qui porte le tarif (voir docs/tarification.md).
     */
    public function testLePrixDAppelVientDuCatalogue(): void
    {
        $page = $this->client->request('GET', '/location');

        $this->assertStringContainsString(
            number_format(JeuDeDonnees::TARIF_LOCATION_JOUR, 0, ',', '.'),
            $page->filter('#flotte')->text(),
            'Le tarif journalier publié doit être celui du catalogue.',
        );
    }

    // -----------------------------------------------------------------
    //  Les grilles tarifaires sont celles du catalogue
    // -----------------------------------------------------------------

    /**
     * La maquette Location annonçait des prix dégressifs par catégorie. Ils
     * n'existent pas dans le modèle : la grille publiée doit être celle des
     * formules, et rien d'autre.
     */
    public function testLaGrilleDeLocationEstCelleDuCatalogue(): void
    {
        $page = $this->client->request('GET', '/location');
        $grille = $page->filter('#tarifs')->text();

        $this->assertStringContainsString('Location berline — par jour', $grille);
        $this->assertStringContainsString(
            number_format(JeuDeDonnees::TARIF_LOCATION_JOUR, 0, ',', '.'),
            $grille,
        );

        // Les catégories et les paliers de durée inventés par la maquette ne
        // doivent plus paraître. Ce sont eux qu'on vérifie plutôt que les
        // montants : « 45.000 » se retrouverait par hasard dans « 245.000 »,
        // et le test échouerait sur une coïncidence de chiffres.
        foreach ([
            'Berlines Éco',
            'SUV Standard',
            'Luxe Premium',
            '1-3 Jours',
            '4-7 Jours',
            '8-15 Jours',
        ] as $invente) {
            $this->assertStringNotContainsString(
                $invente,
                $grille,
                sprintf('« %s » vient de la maquette et ne doit pas être publié.', $invente),
            );
        }
    }

    /**
     * Une location « par jour » se multiplie, sans dégressivité : les colonnes
     * d'exemple doivent donc valoir exactement le tarif fois la durée.
     */
    public function testLesExemplesDeDureeSontCalculesEtNonEcrits(): void
    {
        $page = $this->client->request('GET', '/location');
        $grille = $page->filter('#tarifs')->text();

        foreach ([3, 7] as $jours) {
            $this->assertStringContainsString(
                number_format(JeuDeDonnees::TARIF_LOCATION_JOUR * $jours, 0, ',', '.'),
                $grille,
                sprintf('L\'exemple à %d jours doit valoir le tarif multiplié.', $jours),
            );
        }
    }

    /**
     * La maquette Marché annonçait une commission de 15 % et des frais de
     * livraison. Le pôle ne facture ni l'une ni les autres : sa seule
     * rémunération est le forfait publié au catalogue.
     */
    public function testLaGrilleDuMarcheEstCelleDuCatalogue(): void
    {
        $page = $this->client->request('GET', '/marche');
        $grille = $page->filter('#tarifs')->text();

        $this->assertStringContainsString(
            number_format(JeuDeDonnees::FRAIS_SERVICE, 0, ',', '.'),
            $grille,
            'Les frais de service publiés doivent être ceux du catalogue.',
        );

        foreach (['15%', '15 %', '3.750', '1.500', '30.250'] as $invente) {
            $this->assertStringNotContainsString(
                $invente,
                $grille,
                sprintf('La mention « %s » de la maquette ne doit pas être publiée.', $invente),
            );
        }
    }

    /**
     * Le montant annoncé au visiteur doit être celui que la caisse réclamera.
     * Il est calculé par MarcheFinanceService, autorité unique sur les montants
     * du pôle — le site ne refait pas l'addition de son côté.
     */
    public function testLeTotalAnnonceEstCeluiQueLaCaisseReclamera(): void
    {
        $page = $this->client->request('GET', '/marche');
        $grille = $page->filter('#tarifs')->text();

        $commande = new \App\Entity\CommandeMarche(
            null,
            new \App\Entity\MontantFige(JeuDeDonnees::FRAIS_SERVICE, 'Frais de service'),
        );
        $commande->setBudgetConfie(25_000);

        $attendu = (new \App\Service\MarcheFinanceService())->montantAEncaisser($commande);

        $this->assertStringContainsString(
            number_format($attendu, 0, ',', '.'),
            $grille,
            'Le total affiché doit être celui de MarcheFinanceService.',
        );
    }

    /**
     * La séparation des deux natures d'argent doit rester lisible pour le
     * visiteur : le budget qu'il confie n'est pas ce que l'agence gagne.
     */
    public function testLaPageMarcheDistingueLeBudgetDesFraisDeService(): void
    {
        $page = $this->client->request('GET', '/marche');
        $grille = $page->filter('#tarifs')->text();

        $this->assertStringContainsString('Budget confié', $grille);
        $this->assertStringContainsString('Frais de service', $grille);
        $this->assertStringContainsString('rendu', $grille, 'Le reliquat rendu doit être annoncé.');
    }

    private function utilisateurClient(): \App\Entity\User
    {
        return $this->trouver(\App\Entity\User::class, ['email' => JeuDeDonnees::EMAIL_CLIENT]);
    }
}
