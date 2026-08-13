<?php

namespace App\Tests\Fonctionnel\Site;

use App\DataFixtures\JeuDeDonnees;
use App\Entity\User;
use App\Service\CatalogueApplicationsMobiles;
use App\Tests\Fonctionnel\CasApi;
use Symfony\Component\HttpFoundation\Response;

/**
 * Distribution des applications Android : page publique et écran du back office.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  CE QUE CES TESTS ATTRAPENT
 *
 *  Les binaires ne sont pas versionnés : sur une installation fraîche — celle
 *  d'un poste qui vient de cloner, celle de l'intégration continue — le
 *  répertoire `public/apk/` est vide. Les deux écrans doivent donc s'afficher
 *  **sans** binaire, et le dire, plutôt que de tomber en erreur ou de proposer
 *  un lien qui rendrait 404.
 *
 *  Le cas inverse — un binaire présent — est éprouvé avec un faux APK déposé
 *  le temps du test : ce qui compte n'est pas son contenu mais que le lien
 *  affiché désigne bien le fichier servi.
 * ─────────────────────────────────────────────────────────────────────────
 */
final class ApplicationsMobilesTest extends CasApi
{
    /** Fichiers déposés par un test, à retirer quoi qu'il advienne. */
    private array $deposes = [];

    protected function tearDown(): void
    {
        foreach ($this->deposes as $chemin) {
            if (is_file($chemin)) {
                unlink($chemin);
            }
        }

        $this->deposes = [];

        parent::tearDown();
    }

    // -----------------------------------------------------------------
    //  Page publique
    // -----------------------------------------------------------------

    /**
     * L'adresse est publique, et c'est le point : on l'envoie par message à un
     * client ou à une nouvelle recrue, qui n'a pas encore de compte.
     */
    public function testLaPagePubliqueSAfficheSansEtreConnecte(): void
    {
        $this->client->request('GET', '/telechargements');

        $this->assertStatut(Response::HTTP_OK, $this->client->getResponse());
    }

    /**
     * Aucun binaire déposé : la page doit l'annoncer, et surtout ne proposer
     * aucun téléchargement — un lien vers un fichier absent rendrait 404.
     */
    public function testSansBinaireLaPageNAffichePasDeLien(): void
    {
        $page = $this->client->request('GET', '/telechargements');

        $this->assertSame(
            0,
            $page->filter('a[href$=".apk"]')->count(),
            'Aucun lien de téléchargement ne doit être proposé sans binaire.',
        );

        $this->assertStringContainsString(
            'Bientôt disponibles',
            $this->client->getResponse()->getContent() ?: '',
        );
    }

    /** Un binaire déposé : le lien apparaît, et il désigne le fichier servi. */
    public function testLeLienDeTelechargementDesigneLeFichierServi(): void
    {
        $this->deposerFauxApk('client');

        $page = $this->client->request('GET', '/telechargements');

        $lien = $page->filter('a[href$="metho-client.apk"]');

        $this->assertGreaterThan(0, $lien->count(), 'Le lien de téléchargement doit apparaître.');

        // `download` impose le nom du fichier enregistré. Sans lui, certains
        // navigateurs mobiles inventent un nom sans extension, et
        // l'installateur Android refuse alors d'ouvrir le fichier.
        $this->assertSame('metho-client.apk', $lien->first()->attr('download'));

        // L'adresse doit pointer sous /apk/, servi par le serveur web, et non
        // sous /telechargements/, qui est la page elle-même.
        $this->assertStringContainsString('/apk/metho-client.apk', (string) $lien->first()->attr('href'));
    }

    // -----------------------------------------------------------------
    //  Back office
    // -----------------------------------------------------------------

    /**
     * L'écran est ouvert à tout le personnel : un chauffeur doit pouvoir
     * installer l'application ou transmettre le lien sans passer par un
     * administrateur.
     */
    public function testToutLePersonnelAtteintLEcranDuBackOffice(): void
    {
        $this->client->loginUser($this->personnel(JeuDeDonnees::EMAIL_CHAUFFEUR));
        $this->client->request('GET', '/admin/applications-mobiles');

        $this->assertStatut(Response::HTTP_OK, $this->client->getResponse());
    }

    /** Un client n'a rien à faire dans le back office, ici comme ailleurs. */
    public function testUnClientNAtteintPasLEcranDuBackOffice(): void
    {
        $this->client->loginUser($this->personnel(JeuDeDonnees::EMAIL_CLIENT));
        $this->client->request('GET', '/admin/applications-mobiles');

        $this->assertStatut(Response::HTTP_FORBIDDEN, $this->client->getResponse());
    }

    /**
     * Sans binaire, l'écran s'affiche quand même : il annonce l'application
     * comme non publiée et rappelle la commande qui la produirait. Une page
     * vide laisserait croire à un écran cassé.
     */
    public function testSansBinaireLEcranAnnonceLaPublicationManquante(): void
    {
        $this->client->loginUser($this->personnel(JeuDeDonnees::EMAIL_ADMIN));
        $this->client->request('GET', '/admin/applications-mobiles');

        $this->assertStatut(Response::HTTP_OK, $this->client->getResponse());
        $this->assertStringContainsString(
            'Pas encore publiée',
            $this->client->getResponse()->getContent() ?: '',
        );
    }

    /**
     * Avec un binaire, l'écran affiche l'adresse absolue — celle qu'on recopie
     * dans un message — et le QR code qui l'encode.
     */
    public function testAvecBinaireLEcranDonneLAdresseEtSonQrCode(): void
    {
        $this->deposerFauxApk('collecteur');

        // Avec son manifeste : c'est le seul chemin qui rend la date et la
        // taille, donc le seul qui éprouve leur mise en forme.
        $this->deposer('applications.json', json_encode(['applications' => [[
            'application' => 'collecteur',
            'fichier' => 'metho-collecteur.apk',
            'version' => '1.0.0+1',
            'urlApi' => 'http://metho-services.31.207.39.182.nip.io',
            'empreinte' => str_repeat('ab', 32),
            'compileLe' => '2026-08-13T18:21:44+00:00',
        ]]], \JSON_THROW_ON_ERROR));

        $this->client->loginUser($this->personnel(JeuDeDonnees::EMAIL_ADMIN));
        $page = $this->client->request('GET', '/admin/applications-mobiles');

        $champ = $page->filter('input#lien-collecteur');

        $this->assertGreaterThan(0, $champ->count(), "Le champ d'adresse doit être présent.");
        $this->assertStringStartsWith('http://', (string) $champ->attr('value'));
        $this->assertStringEndsWith('/apk/metho-collecteur.apk', (string) $champ->attr('value'));

        // Le QR code est intégré à la page : il ne doit déclencher aucune
        // requête réseau, ce qu'un service externe imposerait.
        $this->assertGreaterThan(
            0,
            $page->filter('img[src^="data:image/svg+xml"]')->count(),
            'Le QR code doit être intégré à la page, sans appel externe.',
        );

        $contenu = $this->client->getResponse()->getContent() ?: '';

        $this->assertStringContainsString('1.0.0+1', $contenu, 'La version doit être affichée.');
        $this->assertStringContainsString('abababab', $contenu, "L'empreinte courte doit être affichée.");
        $this->assertStringContainsString('13 août 2026', $contenu, 'La date de publication doit être affichée.');
    }

    // -----------------------------------------------------------------
    //  Le catalogue
    // -----------------------------------------------------------------

    /**
     * Le manifeste est écrit par un script PowerShell, sur un autre poste. Un
     * fichier tronqué par un transfert interrompu ne doit pas emporter la
     * page : les applications s'affichent sans leurs métadonnées, et le
     * téléchargement continue de fonctionner.
     */
    public function testUnManifesteIllisibleNEmportePasLaPage(): void
    {
        $this->deposerFauxApk('client');
        $this->deposer('applications.json', '{"applications": [ {"appli');

        $catalogue = static::getContainer()->get(CatalogueApplicationsMobiles::class);
        $applications = $catalogue->toutes();

        $this->assertCount(2, $applications);
        $this->assertTrue($applications[0]->disponible, 'Le binaire présent reste téléchargeable.');
        $this->assertNull($applications[0]->version, 'Aucune métadonnée ne peut être lue.');

        $this->client->request('GET', '/telechargements');
        $this->assertStatut(Response::HTTP_OK, $this->client->getResponse());
    }

    /**
     * Le manifeste peut décrire un binaire effacé depuis — une publication
     * interrompue, un transfert partiel. C'est le disque qui fait foi, sans
     * quoi l'écran proposerait un lien mort.
     */
    public function testUnManifesteQuiDecritUnFichierAbsentNeLePropose(): void
    {
        $this->deposer('applications.json', json_encode(['applications' => [[
            'application' => 'client',
            'fichier' => 'metho-client.apk',
            'version' => '9.9.9',
        ]]], \JSON_THROW_ON_ERROR));

        $catalogue = static::getContainer()->get(CatalogueApplicationsMobiles::class);

        $this->assertFalse($catalogue->parCode('client')?->disponible);
        $this->assertFalse($catalogue->auMoinsUnePubliee());
    }

    // -----------------------------------------------------------------
    //  Utilitaires
    // -----------------------------------------------------------------

    /**
     * Dépose un fichier au nom attendu par le catalogue.
     *
     * Le contenu n'a aucune importance : rien, dans l'application, n'ouvre le
     * binaire — le serveur web le sert tel quel.
     */
    private function deposerFauxApk(string $code): void
    {
        $this->deposer("metho-$code.apk", 'APK de test');
    }

    private function deposer(string $nom, string $contenu): void
    {
        $repertoire = static::getContainer()->getParameter('app.telechargements_dir');
        \assert(\is_string($repertoire));

        if (!is_dir($repertoire)) {
            mkdir($repertoire, 0o777, true);
        }

        $chemin = $repertoire.\DIRECTORY_SEPARATOR.$nom;

        file_put_contents($chemin, $contenu);
        $this->deposes[] = $chemin;
    }

    private function personnel(string $email): User
    {
        return $this->trouver(User::class, ['email' => $email]);
    }
}
