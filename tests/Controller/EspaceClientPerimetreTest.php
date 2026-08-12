<?php

namespace App\Tests\Controller;

use App\Controller\Site\EspaceClientController;
use App\Entity\Client;
use App\Entity\CommandeMarche;
use App\Entity\DocumentCommercial;
use App\Entity\MontantFige;
use App\Entity\Periode;
use App\Entity\Prestation;
use App\Entity\Reservation;
use App\Entity\User;
use App\Entity\Vehicule;
use App\Enum\TypePrestation;
use App\Repository\ArticleCommandeRepository;
use App\Repository\ClientRepository;
use App\Repository\CommandeMarcheRepository;
use App\Repository\DocumentCommercialRepository;
use App\Repository\PaiementRepository;
use App\Repository\PrestationRepository;
use App\Repository\ReservationRepository;
use App\Security\Permission;
use App\Service\GenerateurPdf;
use App\Service\MarcheFinanceService;
use App\Service\SuiviReglements;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;

/**
 * Le point critique de l'espace client : **un identifiant deviné n'ouvre
 * rien.**
 *
 * L'espace se consulte par des URL de la forme `/espace-client/commandes/42`.
 * Rien n'empêche d'y écrire un autre nombre ; ce qui l'empêche, c'est que le
 * client est résolu depuis le **compte connecté**, jamais depuis l'URL, et que
 * tout dossier étranger est traité comme inexistant.
 *
 * Même exigence que du côté de l'API (voir App\Tests\Api\SecuriteApiTest) :
 * les deux portes donnent sur les mêmes dossiers, elles doivent se fermer
 * pareil.
 */
class EspaceClientPerimetreTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Le dossier d'autrui
    // ---------------------------------------------------------------------

    public function testUneCommandeDAutruiEstIntrouvable(): void
    {
        $controleur = $this->controleurDe($this->client(1));

        $this->expectException(NotFoundHttpException::class);
        $controleur->commande(
            new CommandeMarche($this->client(2), new MontantFige(2000, 'Frais')),
            new MarcheFinanceService(),
        );
    }

    public function testUnePrestationDAutruiEstIntrouvable(): void
    {
        $controleur = $this->controleurDe($this->client(1));

        $this->expectException(NotFoundHttpException::class);
        $controleur->prestation(new Prestation($this->client(2), TypePrestation::INFOGRAPHIE), $this->suivi(), $this->documents());
    }

    public function testUneReservationDAutruiEstIntrouvable(): void
    {
        $controleur = $this->controleurDe($this->client(1));

        $this->expectException(NotFoundHttpException::class);
        $controleur->reservation(new Reservation(new Vehicule(), $this->client(2), new Periode()), $this->suivi(), $this->documents());
    }

    /**
     * Le plus sensible des quatre : un document porte les montants, l'adresse
     * et le téléphone du client. Le télécharger ne demande qu'une URL.
     */
    public function testUnDocumentDAutruiNestPasTelechargeable(): void
    {
        $controleur = $this->controleurDe($this->client(1));

        $this->expectException(NotFoundHttpException::class);
        $controleur->document($this->document($this->client(2)), new GenerateurPdf($this->createMock(Environment::class), []));
    }

    /**
     * Le message ne distingue pas « inexistant » de « pas à vous » : les
     * distinguer permettrait de sonder l'existence des dossiers d'autrui, un
     * numéro après l'autre.
     */
    public function testLeRefusNeRevelePasQueLeDossierExiste(): void
    {
        $controleur = $this->controleurDe($this->client(1));

        try {
            $controleur->prestation(new Prestation($this->client(2), TypePrestation::INFOGRAPHIE), $this->suivi(), $this->documents());
            self::fail('Le dossier d\'un tiers devait être refusé.');
        } catch (NotFoundHttpException $refus) {
            self::assertStringNotContainsStringIgnoringCase('autre', $refus->getMessage());
            self::assertStringNotContainsStringIgnoringCase('interdit', $refus->getMessage());
            self::assertStringContainsStringIgnoringCase('introuvable', $refus->getMessage());
        }
    }

    // ---------------------------------------------------------------------
    // Les cas limites du rattachement
    // ---------------------------------------------------------------------

    public function testUnDossierSansClientNestOuvertAPersonne(): void
    {
        $controleur = $this->controleurDe($this->client(1));

        $this->expectException(NotFoundHttpException::class);
        $controleur->prestation(new Prestation(null, TypePrestation::INFOGRAPHIE), $this->suivi(), $this->documents());
    }

    /**
     * Un compte connecté sans fiche client n'a aucun dossier : il ne doit pas
     * pour autant se voir ouvrir ceux qui n'ont pas de propriétaire.
     */
    public function testUnCompteSansFicheNouvreRien(): void
    {
        $controleur = $this->controleurDe(client: null);

        $this->expectException(NotFoundHttpException::class);
        $controleur->prestation(new Prestation($this->client(2), TypePrestation::INFOGRAPHIE), $this->suivi(), $this->documents());
    }

    // ---------------------------------------------------------------------
    // La forme même du contrôleur
    // ---------------------------------------------------------------------

    /**
     * Aucune action ne doit accepter un identifiant de client : le jour où
     * l'une d'elles le ferait, le périmètre se déciderait depuis l'URL.
     */
    public function testAucuneActionNAcceptePasDIdentifiantDeClient(): void
    {
        foreach ($this->actions() as $action) {
            foreach ($action->getParameters() as $parametre) {
                self::assertNotSame(
                    Client::class,
                    (string) $parametre->getType(),
                    sprintf('%s() ne doit pas recevoir de client depuis la requête.', $action->getName()),
                );
                self::assertNotSame(
                    'clientId',
                    $parametre->getName(),
                    sprintf('%s() ne doit pas recevoir d\'identifiant de client.', $action->getName()),
                );
            }
        }
    }

    public function testToutLEspaceExigeLHabilitationDedieee(): void
    {
        $attributs = (new \ReflectionClass(EspaceClientController::class))->getAttributes(IsGranted::class);

        self::assertCount(1, $attributs, 'L\'habilitation se pose sur la classe, pas action par action.');
        self::assertSame(Permission::ESPACE_CLIENT_ACCESS, $attributs[0]->newInstance()->attribute);
    }

    /**
     * L'espace est un lieu de consultation. Une écriture qui s'y glisserait
     * échapperait aux machines à états du back office.
     */
    public function testLEspaceNeFaitQueLire(): void
    {
        foreach ($this->actions() as $action) {
            foreach ($action->getAttributes(Route::class) as $route) {
                self::assertSame(
                    ['GET'],
                    $route->newInstance()->getMethods(),
                    sprintf('%s() doit rester en lecture seule.', $action->getName()),
                );
            }
        }
    }

    // =====================================================================
    // Montage
    // =====================================================================

    /**
     * Dépendances d'affichage des deux fiches — solde du dossier et pièces
     * émises. Aucun test d'ici ne va jusqu'à s'en servir : le périmètre est
     * refusé avant. Elles ne sont là que pour satisfaire les signatures.
     */
    private function suivi(): SuiviReglements
    {
        // `final` : on l'instancie pour de bon, sur des dépôts simulés. Aucune
        // de ses méthodes n'est appelée — le périmètre refuse avant.
        return new SuiviReglements(
            $this->createMock(PaiementRepository::class),
            new MarcheFinanceService(),
            $this->createMock(CommandeMarcheRepository::class),
            $this->createMock(PrestationRepository::class),
            $this->createMock(ReservationRepository::class),
        );
    }

    private function documents(): DocumentCommercialRepository
    {
        return $this->createMock(DocumentCommercialRepository::class);
    }

    /**
     * Le contrôleur, monté sur un compte connecté dont la fiche client est
     * celle passée en argument.
     */
    private function controleurDe(?Client $client): EspaceClientController
    {
        $clients = $this->createMock(ClientRepository::class);
        $clients->method('findOneByUser')->willReturn($client);

        $jeton = $this->createMock(TokenInterface::class);
        $jeton->method('getUser')->willReturn(new User());

        $stockage = $this->createMock(TokenStorageInterface::class);
        $stockage->method('getToken')->willReturn($jeton);

        $conteneur = $this->createMock(ContainerInterface::class);
        $conteneur->method('has')->willReturnCallback(
            static fn (string $service): bool => 'security.token_storage' === $service,
        );
        $conteneur->method('get')->willReturn($stockage);

        // Le dépôt d'articles ne sert qu'à l'estimation de la liste de
        // courses, et aucune des actions éprouvées ici ne va jusque-là : le
        // périmètre est refusé avant.
        $controleur = new EspaceClientController(
            $clients,
            $this->createMock(ArticleCommandeRepository::class),
        );
        $controleur->setContainer($conteneur);

        return $controleur;
    }

    /**
     * @return list<\ReflectionMethod>
     */
    private function actions(): array
    {
        return array_values(array_filter(
            (new \ReflectionClass(EspaceClientController::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
            static fn (\ReflectionMethod $m): bool => [] !== $m->getAttributes(Route::class),
        ));
    }

    private function client(int $id): Client
    {
        $client = (new Client())->setNom('Client '.$id)->setLieuHabitation('Abidjan');

        // L'identité d'une fiche tient à sa clé primaire, que Doctrine seul
        // renseigne d'ordinaire.
        $cle = new \ReflectionProperty(Client::class, 'id');
        $cle->setValue($client, $id);

        return $client;
    }

    private function document(Client $client): DocumentCommercial
    {
        $document = new DocumentCommercial();
        $proprietaire = new \ReflectionProperty(DocumentCommercial::class, 'client');
        $proprietaire->setValue($document, $client);

        return $document;
    }
}
