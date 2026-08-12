<?php

namespace App\Tests\Api;

use App\Attribute\ExigeScope;
use App\Entity\User;
use App\EventSubscriber\ScopeApiSubscriber;
use App\Security\ScopeApi;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * Le cloisonnement lui-même : un jeton présenté hors de son scope est refusé.
 *
 * C'est ce qui limite les dégâts d'un jeton dérobé — celui d'un agent perdu
 * sur un téléphone de terrain n'ouvre ni l'historique commercial, ni les
 * factures, ni les soldes des clients.
 */
class ScopeApiSubscriberTest extends TestCase
{
    public function testUnJetonDuBonScopePasse(): void
    {
        $this->verifier(
            scopesDuJeton: ['agent'],
            rolesDuCompte: [User::ROLE_CHAUFFEUR],
            exige: ScopeApi::AGENT,
        );

        $this->addToAssertionCount(1);
    }

    public function testUnJetonDAgentNOuvrePasLEspaceClient(): void
    {
        $this->expectException(AccessDeniedHttpException::class);
        $this->expectExceptionMessageMatches('/Espace client/');

        $this->verifier(
            scopesDuJeton: ['agent'],
            rolesDuCompte: [User::ROLE_CHAUFFEUR],
            exige: ScopeApi::CLIENT,
        );
    }

    public function testUnJetonDeClientNOuvrePasLEspaceAgent(): void
    {
        $this->expectException(AccessDeniedHttpException::class);
        $this->expectExceptionMessageMatches('/Espace agent/');

        $this->verifier(
            scopesDuJeton: ['client'],
            rolesDuCompte: [User::ROLE_CLIENT],
            exige: ScopeApi::AGENT,
        );
    }

    /**
     * Un compte polyvalent ouvre les deux espaces — c'est le compte qui est
     * polyvalent, pas le contrôle qui est laxiste.
     */
    public function testUnComptePolyvalentOuvreLesDeuxEspaces(): void
    {
        foreach ([ScopeApi::CLIENT, ScopeApi::AGENT] as $exige) {
            $this->verifier(
                scopesDuJeton: ['client', 'agent'],
                rolesDuCompte: [User::ROLE_CHAUFFEUR, User::ROLE_CLIENT],
                exige: $exige,
            );
            $this->addToAssertionCount(1);
        }
    }

    /**
     * Le point qui fait la différence entre un contrôle sérieux et un contrôle
     * décoratif : un jeton porte encore le scope agent, mais le compte a perdu
     * son rôle. L'intersection tranche, et l'accès tombe **sans attendre
     * l'expiration du jeton**.
     */
    public function testRetirerUnRoleFermeLAccesImmediatement(): void
    {
        $this->expectException(AccessDeniedHttpException::class);

        $this->verifier(
            scopesDuJeton: ['client', 'agent'],
            // Le rôle de chauffeur a été retiré depuis l'émission du jeton.
            rolesDuCompte: [User::ROLE_CLIENT],
            exige: ScopeApi::AGENT,
        );
    }

    /**
     * Un jeton émis avant l'introduction des scopes n'en porte aucun : il
     * n'ouvre rien des espaces cloisonnés. Un renouvellement le régularise.
     */
    public function testUnJetonSansScopeNOuvreRien(): void
    {
        $this->expectException(AccessDeniedHttpException::class);

        $this->verifier(
            scopesDuJeton: null,
            rolesDuCompte: [User::ROLE_CLIENT],
            exige: ScopeApi::CLIENT,
        );
    }

    /**
     * Une route sans exigence n'est pas concernée : le catalogue public reste
     * ouvert, y compris sans jeton du tout.
     */
    public function testUneRouteSansExigenceNEstPasConcernee(): void
    {
        $abonne = new ScopeApiSubscriber(
            $this->createMock(TokenStorageInterface::class),
            $this->createMock(JWTTokenManagerInterface::class),
            new NullLogger(),
        );

        $abonne($this->evenement(exige: null));
        $this->addToAssertionCount(1);
    }

    public function testUnAppelSansCompteAuthentifieNOuvreRien(): void
    {
        $stockage = $this->createMock(TokenStorageInterface::class);
        $stockage->method('getToken')->willReturn(null);

        $abonne = new ScopeApiSubscriber(
            $stockage,
            $this->createMock(JWTTokenManagerInterface::class),
            new NullLogger(),
        );

        $this->expectException(AccessDeniedHttpException::class);
        $abonne($this->evenement(ScopeApi::CLIENT));
    }

    // ---------------------------------------------------------------------
    // Outils
    // ---------------------------------------------------------------------

    /**
     * @param list<string>|null $scopesDuJeton null : jeton sans clé « scopes »
     * @param list<string>      $rolesDuCompte
     */
    private function verifier(?array $scopesDuJeton, array $rolesDuCompte, ScopeApi $exige): void
    {
        $compte = (new User())->setEmail('u@x.test')->setNom('N')->setPrenom('P')->setRoles($rolesDuCompte);

        $jeton = $this->createMock(TokenInterface::class);
        $jeton->method('getUser')->willReturn($compte);

        $stockage = $this->createMock(TokenStorageInterface::class);
        $stockage->method('getToken')->willReturn($jeton);

        $jwt = $this->createMock(JWTTokenManagerInterface::class);
        $jwt->method('decode')->willReturn(
            null === $scopesDuJeton ? ['username' => 'u@x.test'] : ['scopes' => $scopesDuJeton]
        );

        $abonne = new ScopeApiSubscriber($stockage, $jwt, new NullLogger());
        $abonne($this->evenement($exige));
    }

    private function evenement(?ScopeApi $exige): ControllerEvent
    {
        $evenement = new ControllerEvent(
            $this->createMock(HttpKernelInterface::class),
            static fn (): string => 'action',
            new Request(),
            HttpKernelInterface::MAIN_REQUEST,
        );

        if (null !== $exige) {
            $evenement->setController($evenement->getController(), [ExigeScope::class => [new ExigeScope($exige)]]);
        }

        return $evenement;
    }
}
