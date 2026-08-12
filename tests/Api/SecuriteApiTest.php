<?php

namespace App\Tests\Api;

use App\Entity\Client;
use App\Entity\CommandeMarche;
use App\Entity\MontantFige;
use App\Entity\Prestation;
use App\Entity\Reservation;
use App\Entity\User;
use App\Enum\TypePrestation;
use App\Repository\AgentRepository;
use App\Repository\ClientRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * Le point critique de l'API : **un identifiant deviné n'ouvre rien.**
 *
 * Les habilitations disent ce qu'un compte a le droit de faire ; elles
 * s'évaluent sans objet et ne peuvent donc pas dire *sur quel dossier*. C'est
 * AccesApi qui porte cette seconde question, et c'est elle qui empêche un
 * client d'appeler `/api/marche/commandes/42` pour lire le dossier du voisin.
 */
class SecuriteApiTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Résolution du compte
    // ---------------------------------------------------------------------

    public function testUnAppelSansJetonEstRefuse(): void
    {
        $acces = $this->acces(utilisateur: null);

        $this->expectException(UnauthorizedHttpException::class);
        $acces->utilisateur();
    }

    public function testUnCompteSansFicheClientNaPasDEspaceClient(): void
    {
        $acces = $this->acces($this->utilisateur([User::ROLE_CHAUFFEUR]), client: null);

        $this->expectException(AccessDeniedHttpException::class);
        $this->expectExceptionMessageMatches('/aucune fiche client/');
        $acces->client();
    }

    public function testUnCompteSansFicheAgentNaPasDEspaceAgent(): void
    {
        $acces = $this->acces($this->utilisateur([User::ROLE_CLIENT]), agent: null);

        $this->expectException(AccessDeniedHttpException::class);
        $this->expectExceptionMessageMatches('/aucune fiche agent/');
        $acces->agent();
    }

    // ---------------------------------------------------------------------
    // Périmètre d'un client
    // ---------------------------------------------------------------------

    public function testUnClientAccedeASesPropresDossiers(): void
    {
        $client = $this->client(1, 'Kouassi SARL');
        $acces = $this->acces($this->utilisateur([User::ROLE_CLIENT]), client: $client);

        foreach ($this->dossiersDe($client) as $dossier) {
            $acces->exigerLAccesAu($dossier);
            $this->addToAssertionCount(1);
        }
    }

    /**
     * Le scénario qu'on cherche à rendre impossible : un client authentifié
     * qui incrémente un identifiant dans l'URL.
     */
    public function testUnClientNAccedePasAuDossierDUnAutre(): void
    {
        $moi = $this->client(1, 'Kouassi SARL');
        $voisin = $this->client(2, 'Traoré & Fils');
        $acces = $this->acces($this->utilisateur([User::ROLE_CLIENT]), client: $moi);

        foreach ($this->dossiersDe($voisin) as $dossier) {
            try {
                $acces->exigerLAccesAu($dossier);
                $this->fail(sprintf('Le dossier %s d\'autrui aurait dû être refusé.', $dossier::class));
            } catch (AccessDeniedHttpException $refus) {
                // Le même message que pour un dossier inexistant : distinguer
                // les deux permettrait de sonder l'existence des dossiers
                // d'autrui.
                $this->assertSame('Dossier introuvable.', $refus->getMessage());
            }
        }
    }

    public function testUnDossierSansClientEstRefuseAUnClient(): void
    {
        $acces = $this->acces($this->utilisateur([User::ROLE_CLIENT]), client: $this->client(1, 'Kouassi SARL'));

        $this->expectException(AccessDeniedHttpException::class);
        $acces->exigerLAccesAu(new Prestation());
    }

    /**
     * Le personnel passe : son périmètre est déjà borné par les habilitations
     * posées sur l'endpoint.
     */
    public function testLePersonnelAccedeAuxDossiersDeLAgence(): void
    {
        $acces = $this->acces(
            $this->utilisateur([User::ROLE_SUPERVISEUR]),
            client: null,
            personnel: true,
        );

        foreach ($this->dossiersDe($this->client(2, 'Traoré & Fils')) as $dossier) {
            $acces->exigerLAccesAu($dossier);
            $this->addToAssertionCount(1);
        }
    }

    // ---------------------------------------------------------------------
    // Périmètre d'un agent
    // ---------------------------------------------------------------------

    public function testUnAgentNAccedeQuAuxMissionsQuiLuiSontAffectees(): void
    {
        $moi = $this->agent(10);
        $collegue = $this->agent(11);
        $acces = $this->acces($this->utilisateur([User::ROLE_AGENT_COLLECTEUR]), agent: $moi);

        $acces->exigerLAffectation($moi);
        $this->addToAssertionCount(1);

        foreach ([$collegue, null] as $autre) {
            try {
                $acces->exigerLAffectation($autre);
                $this->fail('Une mission non affectée aurait dû être refusée.');
            } catch (AccessDeniedHttpException $refus) {
                $this->assertStringContainsString('pas affectée', $refus->getMessage());
            }
        }
    }

    // ---------------------------------------------------------------------
    // Fabriques
    // ---------------------------------------------------------------------

    private function acces(
        ?User $utilisateur = null,
        ?Client $client = null,
        ?\App\Entity\Agent $agent = null,
        bool $personnel = false,
    ): \App\Api\AccesApi {
        $securite = $this->createMock(Security::class);
        $securite->method('getUser')->willReturn($utilisateur);
        $securite->method('isGranted')->willReturnCallback(
            static fn (mixed $attribut): bool => 'BACKOFFICE_ACCESS' === $attribut && $personnel
        );

        $clients = $this->createMock(ClientRepository::class);
        $clients->method('findOneByUser')->willReturn($client);

        $agents = $this->createMock(AgentRepository::class);
        $agents->method('findOneByUser')->willReturn($agent);

        return new \App\Api\AccesApi($securite, $clients, $agents);
    }

    /**
     * Un dossier de chaque pôle : la règle d'accès doit valoir pour les trois.
     *
     * @return list<\App\Entity\Reglable>
     */
    private function dossiersDe(Client $client): array
    {
        return [
            (new CommandeMarche($client, new MontantFige(2000, 'Frais')))->setListeCourses('Riz'),
            new Prestation($client, TypePrestation::AUDIOVISUEL, new MontantFige(150000, 'Reportage')),
            (new Reservation())->setClient($client),
        ];
    }

    private function client(int $id, string $nom): Client
    {
        $client = (new Client())->setNom($nom)->setLieuHabitation('Abidjan');
        (new \ReflectionProperty(Client::class, 'id'))->setValue($client, $id);

        return $client;
    }

    private function agent(int $id): \App\Entity\Agent
    {
        $user = (new User())->setEmail('a'.$id.'@x.test')->setNom('N')->setPrenom('P');
        $user->setRoles([User::ROLE_AGENT_COLLECTEUR]);
        $agent = new \App\Entity\Agent($user, \App\Enum\TypeAgent::COLLECTEUR);
        (new \ReflectionProperty(\App\Entity\Agent::class, 'id'))->setValue($agent, $id);

        return $agent;
    }

    /**
     * @param list<string> $roles
     */
    private function utilisateur(array $roles): User
    {
        $user = (new User())->setEmail('u@x.test')->setNom('N')->setPrenom('P')->setRoles($roles);
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 99);

        return $user;
    }
}
