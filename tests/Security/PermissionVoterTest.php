<?php

namespace App\Tests\Security;

use App\Entity\User;
use App\Security\Permission;
use App\Security\PermissionVoter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Yaml\Yaml;

/**
 * Vérifie le comportement du voter d'habilitations, et surtout que
 * docs/permissions.md décrit exactement ce que le code applique.
 *
 * La hiérarchie des rôles est lue dans le vrai security.yaml : le test porte
 * donc sur la configuration réellement déployée, pas sur une copie.
 */
class PermissionVoterTest extends TestCase
{
    private const DOC = __DIR__.'/../../docs/permissions.md';
    private const SECURITY_CONFIG = __DIR__.'/../../config/packages/security.yaml';

    /**
     * Ordre des colonnes de la matrice dans docs/permissions.md.
     */
    private const COLONNES_DOC = [
        'ADM' => User::ROLE_ADMIN,
        'SUP' => User::ROLE_SUPERVISEUR,
        'AGC' => User::ROLE_AGENT_COLLECTEUR,
        'CHF' => User::ROLE_CHAUFFEUR,
        'CPT' => User::ROLE_COMPTABLE,
        'CLI' => User::ROLE_CLIENT,
    ];

    private PermissionVoter $voter;

    protected function setUp(): void
    {
        $config = Yaml::parseFile(self::SECURITY_CONFIG);
        $this->voter = new PermissionVoter(new RoleHierarchy($config['security']['role_hierarchy']));
    }

    public function testLaDocumentationListeExactementLesPermissionsDuCode(): void
    {
        $documentees = array_keys($this->matriceDocumentee());

        sort($documentees);
        $attendues = Permission::all();
        sort($attendues);

        $this->assertSame(
            $attendues,
            $documentees,
            'docs/permissions.md et App\Security\Permission ne listent pas les mêmes permissions.',
        );
    }

    public function testLaDocumentationDecritExactementLesDecisionsDuVoter(): void
    {
        $ecarts = [];

        foreach ($this->matriceDocumentee() as $permission => $cellules) {
            foreach ($cellules as $role => $documenteCommeAccorde) {
                $reel = $this->accorde($permission, [$role]);

                if ($reel !== $documenteCommeAccorde) {
                    $ecarts[] = sprintf(
                        '%s / %s : documenté « %s », voter « %s »',
                        $permission,
                        $role,
                        $documenteCommeAccorde ? 'accordé' : 'refusé',
                        $reel ? 'accordé' : 'refusé',
                    );
                }
            }
        }

        $this->assertSame([], $ecarts, "La documentation diverge du voter :\n".implode("\n", $ecarts));
    }

    public function testAdministrateurDisposeDeToutesLesPermissions(): void
    {
        foreach (Permission::all() as $permission) {
            $this->assertTrue(
                $this->accorde($permission, [User::ROLE_ADMIN]),
                sprintf('L\'administrateur devrait disposer de %s.', $permission),
            );
        }
    }

    public function testClientNAccedePasAuBackOffice(): void
    {
        $this->assertFalse($this->accorde(Permission::BACKOFFICE_ACCESS, [User::ROLE_CLIENT]));
        $this->assertTrue($this->accorde(Permission::ESPACE_CLIENT_ACCESS, [User::ROLE_CLIENT]));
    }

    public function testTousLesRolesInternesAccedentAuBackOffice(): void
    {
        $internes = [
            User::ROLE_ADMIN,
            User::ROLE_SUPERVISEUR,
            User::ROLE_AGENT_COLLECTEUR,
            User::ROLE_CHAUFFEUR,
            User::ROLE_COMPTABLE,
        ];

        foreach ($internes as $role) {
            $this->assertTrue(
                $this->accorde(Permission::BACKOFFICE_ACCESS, [$role]),
                sprintf('%s devrait accéder au back office.', $role),
            );
        }
    }

    public function testSuperviseurConsulteLaFacturationSansPouvoirLaValider(): void
    {
        $this->assertTrue($this->accorde(Permission::FACTURE_VIEW, [User::ROLE_SUPERVISEUR]));
        $this->assertFalse($this->accorde(Permission::FACTURE_VALIDATE, [User::ROLE_SUPERVISEUR]));
        $this->assertFalse($this->accorde(Permission::PAIEMENT_RECORD, [User::ROLE_SUPERVISEUR]));
    }

    public function testAgentCollecteurNeValidePasSaPropreCollecte(): void
    {
        $this->assertTrue($this->accorde(Permission::COLLECTE_RECORD, [User::ROLE_AGENT_COLLECTEUR]));
        $this->assertFalse($this->accorde(Permission::COLLECTE_VALIDATE, [User::ROLE_AGENT_COLLECTEUR]));
    }

    public function testCumulDeRolesDonneUnionDesPermissions(): void
    {
        $roles = [User::ROLE_CHAUFFEUR, User::ROLE_COMPTABLE];

        $this->assertTrue($this->accorde(Permission::COURSE_UPDATE_STATUS, $roles));
        $this->assertTrue($this->accorde(Permission::FACTURE_VALIDATE, $roles));
        // Reste hors du périmètre des deux rôles.
        $this->assertFalse($this->accorde(Permission::PARAMETRES_MANAGE, $roles));
    }

    public function testCompteDesactiveNObtientAucunePermission(): void
    {
        $admin = $this->utilisateur([User::ROLE_ADMIN])->setActif(false);

        foreach (Permission::all() as $permission) {
            $this->assertFalse(
                $this->vote($this->jeton($admin), $permission),
                sprintf('Un compte désactivé ne doit pas obtenir %s.', $permission),
            );
        }
    }

    public function testVisiteurAnonymeNObtientAucunePermission(): void
    {
        foreach (Permission::all() as $permission) {
            $this->assertFalse(
                $this->vote(new NullToken(), $permission),
                sprintf('Un visiteur anonyme ne doit pas obtenir %s.', $permission),
            );
        }
    }

    public function testChacunPeutModifierSaPropreFiche(): void
    {
        $chauffeur = $this->utilisateur([User::ROLE_CHAUFFEUR], 7);
        $autre = $this->utilisateur([User::ROLE_CHAUFFEUR], 8);
        $jeton = $this->jeton($chauffeur);

        $this->assertTrue($this->vote($jeton, Permission::USER_EDIT, $chauffeur));
        $this->assertFalse($this->vote($jeton, Permission::USER_EDIT, $autre));
    }

    public function testNulNePeutSeDesactiverSoiMeme(): void
    {
        $admin = $this->utilisateur([User::ROLE_ADMIN], 1);
        $autre = $this->utilisateur([User::ROLE_COMPTABLE], 2);
        $jeton = $this->jeton($admin);

        $this->assertFalse($this->vote($jeton, Permission::USER_TOGGLE_ACTIVE, $admin));
        $this->assertTrue($this->vote($jeton, Permission::USER_TOGGLE_ACTIVE, $autre));
    }

    public function testAttributInconnuNEstPasSupporte(): void
    {
        $jeton = $this->jeton($this->utilisateur([User::ROLE_ADMIN]));

        $this->assertSame(
            VoterInterface::ACCESS_ABSTAIN,
            $this->voter->vote($jeton, null, ['PERMISSION_INEXISTANTE']),
            'Le voter doit s\'abstenir sur un attribut qu\'il ne connaît pas.',
        );
    }

    /**
     * Extrait la matrice des tables de docs/permissions.md.
     *
     * Seules sont retenues les lignes dont toutes les cellules valent ✔ ou · ;
     * les autres tables du document (rôles, règles affinées…) sont ignorées.
     *
     * @return array<string, array<string, bool>> permission => [rôle => accordé]
     */
    private function matriceDocumentee(): array
    {
        $doc = file_get_contents(self::DOC);
        $this->assertNotFalse($doc, 'docs/permissions.md est introuvable.');

        $matrice = [];

        foreach (explode("\n", $doc) as $ligne) {
            if (1 !== preg_match('/^\|\s*`([A-Z_]+)`\s*\|(.+)\|\s*$/u', trim($ligne), $m)) {
                continue;
            }

            $cellules = array_map('trim', explode('|', $m[2]));

            if (count($cellules) !== count(self::COLONNES_DOC)) {
                continue;
            }
            if ([] !== array_diff($cellules, ['✔', '·'])) {
                continue;
            }

            $matrice[$m[1]] = array_combine(
                array_values(self::COLONNES_DOC),
                array_map(static fn (string $c): bool => '✔' === $c, $cellules),
            );
        }

        $this->assertNotEmpty($matrice, 'Aucune ligne de matrice n\'a pu être lue dans docs/permissions.md.');

        return $matrice;
    }

    /**
     * @param list<string> $roles
     */
    private function accorde(string $permission, array $roles): bool
    {
        return $this->vote($this->jeton($this->utilisateur($roles)), $permission);
    }

    private function vote(TokenInterface $token, string $permission, mixed $subject = null): bool
    {
        return VoterInterface::ACCESS_GRANTED === $this->voter->vote($token, $subject, [$permission]);
    }

    /**
     * @param list<string> $roles
     */
    private function utilisateur(array $roles, int $id = 1): User
    {
        $user = (new User())
            ->setEmail('test@metho-services.fr')
            ->setNom('Test')
            ->setPrenom('Compte')
            ->setRoles($roles)
        ;

        // L'identifiant est normalement attribué par Doctrine.
        $reflexion = new \ReflectionProperty(User::class, 'id');
        $reflexion->setValue($user, $id);

        return $user;
    }

    private function jeton(User $user): TokenInterface
    {
        return new UsernamePasswordToken($user, 'main', $user->getRoles());
    }
}
