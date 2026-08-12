<?php

namespace App\Entity;

use App\Attribute\Auditable;
use App\Repository\UserRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Compte de connexion à l'application : personnel de l'agence (back office)
 * ou client (espace client).
 *
 * Les habilitations réelles sont portées par les rôles ; la matrice complète
 * rôles / permissions est documentée dans docs/permissions.md.
 */
#[Auditable(libelle: 'Compte utilisateur', champsMasques: ['password'])]
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: '`user`')]
#[ORM\UniqueConstraint(name: 'uniq_user_email', columns: ['email'])]
// Nommée ici plutôt que déclarée par `unique: true` sur la colonne : Doctrine
// forgerait alors un nom du genre `UNIQ_8D93D64976F5C865`, que la migration ne
// porte pas — et `doctrine:schema:validate` resterait rouge sur un simple écart
// d'intitulé. Un contrôle qui échoue en permanence finit par n'être plus lu.
#[ORM\UniqueConstraint(name: 'uniq_user_google_id', columns: ['google_id'])]
#[UniqueEntity(fields: ['email'], message: 'Un compte existe déjà avec cette adresse e-mail.')]
class User implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    /**
     * Rôle technique porté par tout compte authentifié. Non attribuable.
     */
    public const ROLE_USER = 'ROLE_USER';

    /**
     * Rôle technique commun aux collaborateurs de l'agence : c'est lui qui
     * ouvre le back office. Non attribuable directement — il est hérité par
     * les rôles métier via la hiérarchie (config/packages/security.yaml).
     * Les clients ne le possèdent pas.
     */
    public const ROLE_PERSONNEL = 'ROLE_PERSONNEL';

    /**
     * Administration complète : comptes, paramètres, dépôt des marchés.
     */
    public const ROLE_ADMIN = 'ROLE_ADMIN';

    /**
     * Encadrement opérationnel des trois pôles : pilotage, création et
     * validation des dossiers, marchés, collectes et réservations.
     */
    public const ROLE_SUPERVISEUR = 'ROLE_SUPERVISEUR';

    /**
     * Agent de terrain : saisie des collectes rattachées aux prestations.
     */
    public const ROLE_AGENT_COLLECTEUR = 'ROLE_AGENT_COLLECTEUR';

    /**
     * Conducteur : consultation de la flotte et suivi de ses courses.
     */
    public const ROLE_CHAUFFEUR = 'ROLE_CHAUFFEUR';

    /**
     * Comptabilité : facturation, encaissements et rapports financiers.
     */
    public const ROLE_COMPTABLE = 'ROLE_COMPTABLE';

    /**
     * Client externe : espace client, hors back office.
     */
    public const ROLE_CLIENT = 'ROLE_CLIENT';

    /**
     * Rôles métier attribuables à un compte, avec leur libellé d'affichage.
     * ROLE_USER et ROLE_PERSONNEL en sont volontairement absents : ce sont
     * des rôles techniques, obtenus par héritage.
     *
     * @var array<string, string>
     */
    public const ROLES = [
        self::ROLE_ADMIN => 'Administrateur',
        self::ROLE_SUPERVISEUR => 'Superviseur',
        self::ROLE_AGENT_COLLECTEUR => 'Agent collecteur',
        self::ROLE_CHAUFFEUR => 'Chauffeur',
        self::ROLE_COMPTABLE => 'Comptable',
        self::ROLE_CLIENT => 'Client',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    #[Assert\NotBlank(message: 'L\'adresse e-mail est obligatoire.')]
    #[Assert\Email(message: 'L\'adresse e-mail « {{ value }} » n\'est pas valide.')]
    #[Assert\Length(max: 180)]
    private ?string $email = null;

    /**
     * Mot de passe hashé (jamais le mot de passe en clair).
     *
     * Nul pour un compte créé par Google : il n'y a alors aucun mot de passe
     * à choisir, donc aucun à stocker. Symfony refuse d'authentifier un compte
     * dont le mot de passe est nul (voir CheckCredentialsListener) : un tel
     * compte ne se connecte que par Google, et c'est exactement ce qu'on veut.
     * Il en obtiendra un le jour où il en définira un.
     */
    #[ORM\Column(nullable: true)]
    private ?string $password = null;

    /**
     * Identifiant Google du compte (« sub » du jeton d'identité), s'il est
     * relié à un compte Google.
     *
     * C'est le « sub » qui est conservé, et non l'adresse e-mail : une adresse
     * Google peut changer de titulaire ou être renommée, le « sub », lui, est
     * stable et propre à un compte. S'appuyer sur l'adresse reviendrait à
     * confier l'identité à une valeur qui bouge.
     */
    #[ORM\Column(length: 40, nullable: true)]
    #[Assert\Length(max: 40)]
    private ?string $googleId = null;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank(message: 'Le nom est obligatoire.')]
    #[Assert\Length(max: 100)]
    private ?string $nom = null;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank(message: 'Le prénom est obligatoire.')]
    #[Assert\Length(max: 100)]
    private ?string $prenom = null;

    #[ORM\Column(length: 20, nullable: true)]
    #[Assert\Length(max: 20)]
    private ?string $telephone = null;

    /**
     * Un compte inactif est conservé en base mais ne peut plus se connecter.
     */
    #[ORM\Column]
    private bool $actif = true;

    /**
     * @var list<string> Rôles métier attribués ; ROLE_USER est toujours ajouté
     *                   implicitement, et les rôles techniques sont obtenus
     *                   par héritage (role_hierarchy).
     */
    #[ORM\Column(type: Types::JSON)]
    #[Assert\Count(min: 1, minMessage: 'Au moins un rôle doit être attribué au compte.')]
    #[Assert\Choice(
        callback: 'rolesAttribuables',
        multiple: true,
        multipleMessage: 'Le rôle « {{ value }} » n\'existe pas.',
    )]
    private array $roles = [];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->appareils = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;

        return $this;
    }

    /**
     * Identifiant visuel qui représente l'utilisateur pour la sécurité.
     */
    public function getUserIdentifier(): string
    {
        return (string) $this->email;
    }

    /**
     * @return list<string> Rôles bruts, hors héritage (celui-ci est appliqué
     *                      par le composant Security via role_hierarchy).
     */
    public function getRoles(): array
    {
        $roles = $this->roles;
        // Tout compte authentifié dispose au minimum de ROLE_USER.
        $roles[] = self::ROLE_USER;

        return array_values(array_unique($roles));
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): static
    {
        $this->roles = array_values(array_unique($roles));

        return $this;
    }

    public function hasRole(string $role): bool
    {
        return in_array($role, $this->getRoles(), true);
    }

    /**
     * Libellés des rôles métier attribués au compte, pour l'affichage.
     *
     * @return list<string>
     */
    public function getLibellesRoles(): array
    {
        $libelles = [];
        foreach ($this->roles as $role) {
            $libelles[] = self::libelleRole($role);
        }

        return $libelles;
    }

    /**
     * Liste blanche des rôles attribuables — utilisée par la contrainte
     * Assert\Choice ci-dessus et par les formulaires d'administration.
     *
     * @return list<string>
     */
    public static function rolesAttribuables(): array
    {
        return array_keys(self::ROLES);
    }

    public static function libelleRole(string $role): string
    {
        return self::ROLES[$role] ?? $role;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): static
    {
        $this->password = $password;

        return $this;
    }

    /**
     * Le compte peut-il se connecter par mot de passe ?
     *
     * Faux pour un compte créé par Google et qui n'en a jamais défini : il ne
     * sert à rien de lui proposer un formulaire qui le refusera.
     */
    public function aUnMotDePasse(): bool
    {
        return null !== $this->password && '' !== $this->password;
    }

    public function getGoogleId(): ?string
    {
        return $this->googleId;
    }

    public function setGoogleId(?string $googleId): static
    {
        $this->googleId = $googleId;

        return $this;
    }

    /**
     * Le compte est-il relié à un compte Google ?
     */
    public function estRelieAGoogle(): bool
    {
        return null !== $this->googleId;
    }

    public function getNom(): ?string
    {
        return $this->nom;
    }

    public function setNom(string $nom): static
    {
        $this->nom = $nom;

        return $this;
    }

    public function getPrenom(): ?string
    {
        return $this->prenom;
    }

    public function setPrenom(string $prenom): static
    {
        $this->prenom = $prenom;

        return $this;
    }

    public function getNomComplet(): string
    {
        return trim($this->prenom.' '.$this->nom);
    }

    public function getTelephone(): ?string
    {
        return $this->telephone;
    }

    public function setTelephone(?string $telephone): static
    {
        $this->telephone = $telephone;

        return $this;
    }

    public function isActif(): bool
    {
        return $this->actif;
    }

    public function setActif(bool $actif): static
    {
        $this->actif = $actif;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Efface les données sensibles temporaires (mot de passe en clair, etc.).
     */
    public function eraseCredentials(): void
    {
        // Aucune donnée sensible temporaire n'est stockée sur l'entité.
    }

    /**
     * Comparé au compte rechargé depuis la base à chaque requête : toute
     * différence déconnecte immédiatement la session en cours. C'est ce qui
     * permet la prise en compte instantanée d'une désactivation, d'un
     * changement de mot de passe ou d'un retrait de rôle.
     *
     * Attention : implémenter cette interface remplace les contrôles par
     * défaut de Symfony, d'où la comparaison explicite du mot de passe,
     * des rôles et de l'identifiant.
     */
    public function isEqualTo(UserInterface $user): bool
    {
        if (!$user instanceof self) {
            return false;
        }

        return $this->password === $user->getPassword()
            && $this->email === $user->getUserIdentifier()
            && $this->actif === $user->isActif()
            && $this->getRoles() === $user->getRoles();
    }

    public function __toString(): string
    {
        return $this->getNomComplet();
    }

    /**
     * Appareils sur lesquels ce compte a ouvert l'application mobile.
     *
     * `orphanRemoval` : supprimer le compte retire ses appareils. Sans cela,
     * des jetons orphelins subsisteraient et Firebase continuerait de pousser
     * vers des téléphones dont plus personne ne répond.
     *
     * @var Collection<int, AppareilMobile>
     */
    #[ORM\OneToMany(mappedBy: 'user', targetEntity: AppareilMobile::class, orphanRemoval: true)]
    private Collection $appareils;

    /**
     * @return Collection<int, AppareilMobile>
     */
    public function getAppareils(): Collection
    {
        return $this->appareils;
    }
}
