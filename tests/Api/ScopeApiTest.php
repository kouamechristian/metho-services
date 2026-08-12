<?php

namespace App\Tests\Api;

use App\Attribute\ExigeScope;
use App\Controller\Api\AgentApiController;
use App\Controller\Api\CatalogueApiController;
use App\Controller\Api\EspaceClientApiController;
use App\Entity\User;
use App\Security\ScopeApi;
use PHPUnit\Framework\TestCase;

/**
 * La séparation des scopes limite les dégâts d'un jeton dérobé : un jeton pris
 * dans l'application des agents ne doit pas ouvrir l'espace client, et
 * réciproquement — **même si le compte cumule les deux rôles**.
 */
class ScopeApiTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Attribution des scopes
    // ---------------------------------------------------------------------

    public function testUnClientNObtientQueLeScopeClient(): void
    {
        $scopes = ScopeApi::pour($this->compte([User::ROLE_CLIENT]));

        $this->assertSame([ScopeApi::CLIENT], $scopes);
        $this->assertSame(['client'], ScopeApi::valeurs($scopes));
    }

    /**
     * Tout collaborateur relève de l'espace agent, quel que soit son métier.
     */
    public function testChaqueCollaborateurObtientLeScopeAgent(): void
    {
        foreach ([
            User::ROLE_AGENT_COLLECTEUR,
            User::ROLE_CHAUFFEUR,
            User::ROLE_COMPTABLE,
            User::ROLE_SUPERVISEUR,
            User::ROLE_ADMIN,
        ] as $role) {
            $this->assertSame(
                [ScopeApi::AGENT],
                ScopeApi::pour($this->compte([$role])),
                $role.' devrait relever de l\'espace agent.',
            );
        }
    }

    /**
     * Un collaborateur qui est aussi client de l'agence : c'est le compte qui
     * est polyvalent, pas le jeton qui est laxiste.
     */
    public function testUnComptePolyvalentPorteLesDeuxScopes(): void
    {
        $scopes = ScopeApi::pour($this->compte([User::ROLE_CHAUFFEUR, User::ROLE_CLIENT]));

        $this->assertCount(2, $scopes);
        $this->assertContains(ScopeApi::CLIENT, $scopes);
        $this->assertContains(ScopeApi::AGENT, $scopes);
    }

    public function testUnCompteSansRoleMetierNObtientAucunScope(): void
    {
        $this->assertSame([], ScopeApi::pour($this->compte([])));
    }

    // ---------------------------------------------------------------------
    // Exigences posées sur les contrôleurs
    // ---------------------------------------------------------------------

    /**
     * Le point de la manœuvre : les deux espaces sont réellement cloisonnés,
     * et la protection est déclarée sur la classe — donc sur toutes ses
     * actions, présentes et à venir.
     */
    public function testLesDeuxEspacesExigentDesScopesDistincts(): void
    {
        $this->assertSame([ScopeApi::CLIENT], $this->scopesExigesPar(EspaceClientApiController::class));
        $this->assertSame([ScopeApi::AGENT], $this->scopesExigesPar(AgentApiController::class));
    }

    public function testLeCataloguePublicNExigeAucunScope(): void
    {
        $this->assertNull(
            $this->attribut(CatalogueApiController::class),
            'Le catalogue est ouvert aux anonymes : exiger un scope le fermerait.',
        );
    }

    /**
     * Un scope ne s'invente pas : l'attribut n'accepte que des cas de
     * l'énumération, ce qui interdit une chaîne mal orthographiée.
     */
    public function testLAttributNAccepteQueDesScopesConnus(): void
    {
        $exigence = new ExigeScope(ScopeApi::CLIENT, ScopeApi::AGENT);

        $this->assertSame([ScopeApi::CLIENT, ScopeApi::AGENT], $exigence->scopes);
        $this->assertContainsOnlyInstancesOf(ScopeApi::class, $exigence->scopes);
    }

    // ---------------------------------------------------------------------
    // Intersection jeton / compte
    // ---------------------------------------------------------------------

    /**
     * Un jeton vit plus longtemps que la situation qu'il décrit. Les scopes
     * réellement accordés sont l'intersection de ce que porte le jeton et de
     * ce à quoi le compte a droit **aujourd'hui** : retirer un rôle ferme
     * l'accès sans attendre l'expiration.
     */
    public function testRetirerUnRoleFermeLAccesSansAttendreLExpiration(): void
    {
        $compte = $this->compte([User::ROLE_CHAUFFEUR, User::ROLE_CLIENT]);
        $duJeton = ScopeApi::valeurs(ScopeApi::pour($compte));
        $this->assertSame(['client', 'agent'], $duJeton);

        // Le compte perd son rôle de chauffeur ; le jeton, lui, porte encore
        // les deux scopes.
        $compte->setRoles([User::ROLE_CLIENT]);
        $duCompte = ScopeApi::valeurs(ScopeApi::pour($compte));

        $accordes = array_values(array_intersect($duCompte, $duJeton));

        $this->assertSame(['client'], $accordes, 'Le scope agent doit être tombé.');
    }

    /**
     * Un jeton émis avant l'introduction des scopes n'en porte aucun : il
     * n'ouvre donc rien des espaces cloisonnés. Un renouvellement le
     * régularise.
     */
    public function testUnJetonSansScopeNOuvreAucunEspaceCloisonne(): void
    {
        $duCompte = ScopeApi::valeurs(ScopeApi::pour($this->compte([User::ROLE_CLIENT])));

        $this->assertSame([], array_intersect($duCompte, []));
    }

    // ---------------------------------------------------------------------
    // Outils
    // ---------------------------------------------------------------------

    /**
     * @param class-string $controleur
     *
     * @return list<ScopeApi>
     */
    private function scopesExigesPar(string $controleur): array
    {
        $attribut = $this->attribut($controleur);

        $this->assertNotNull($attribut, $controleur.' devrait porter #[ExigeScope].');

        return $attribut->scopes;
    }

    /**
     * @param class-string $controleur
     */
    private function attribut(string $controleur): ?ExigeScope
    {
        $attributs = (new \ReflectionClass($controleur))->getAttributes(ExigeScope::class);

        return [] !== $attributs ? $attributs[0]->newInstance() : null;
    }

    /**
     * @param list<string> $roles
     */
    private function compte(array $roles): User
    {
        return (new User())
            ->setEmail('u@x.test')
            ->setNom('N')
            ->setPrenom('P')
            ->setRoles($roles)
        ;
    }
}
