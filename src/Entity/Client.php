<?php

namespace App\Entity;

use App\Repository\ClientRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Client de l'agence.
 *
 * Un client existe indépendamment de tout compte de connexion : la majorité
 * des clients sont enregistrés par le personnel et n'accèdent jamais à
 * l'application. Le rattachement à un User (ROLE_CLIENT) est facultatif et
 * n'ouvre que l'espace client.
 */
#[ORM\Entity(repositoryClass: ClientRepository::class)]
#[ORM\Table(name: 'client')]
#[ORM\Index(name: 'idx_client_nom', columns: ['nom'])]
class Client
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 150)]
    #[Assert\NotBlank(message: 'Le nom du client est obligatoire.')]
    #[Assert\Length(max: 150)]
    private ?string $nom = null;

    /**
     * Facultatif : beaucoup de clients ne communiquent qu'un numéro de
     * téléphone. Volontairement non unique — une même adresse peut servir
     * à plusieurs membres d'un même foyer ou d'une même structure.
     */
    #[ORM\Column(length: 180, nullable: true)]
    #[Assert\Email(message: 'L\'adresse e-mail « {{ value }} » n\'est pas valide.')]
    #[Assert\Length(max: 180)]
    private ?string $email = null;

    /**
     * Lieu d'habitation, qui tient également lieu d'adresse de livraison.
     * Si les deux venaient à différer, ajouter un second champ plutôt que
     * de surcharger celui-ci.
     */
    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: 'Le lieu d\'habitation / de livraison est obligatoire.')]
    #[Assert\Length(max: 255)]
    private ?string $lieuHabitation = null;

    /**
     * Compte de connexion associé, s'il en existe un.
     *
     * La suppression du compte ne doit pas emporter la fiche client : le lien
     * est simplement rompu (ON DELETE SET NULL).
     */
    #[ORM\OneToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: true, unique: true, onDelete: 'SET NULL')]
    private ?User $user = null;

    /**
     * @var Collection<int, ClientTelephone>
     */
    #[ORM\OneToMany(
        mappedBy: 'client',
        targetEntity: ClientTelephone::class,
        cascade: ['persist', 'remove'],
        orphanRemoval: true,
    )]
    #[Assert\Valid]
    #[Assert\Count(min: 1, minMessage: 'Au moins un numéro de téléphone est obligatoire.')]
    private Collection $telephones;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $dateCreation;

    public function __construct()
    {
        $this->telephones = new ArrayCollection();
        $this->dateCreation = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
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

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): static
    {
        $this->email = $email;

        return $this;
    }

    public function getLieuHabitation(): ?string
    {
        return $this->lieuHabitation;
    }

    public function setLieuHabitation(string $lieuHabitation): static
    {
        $this->lieuHabitation = $lieuHabitation;

        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function aUnCompte(): bool
    {
        return null !== $this->user;
    }

    /**
     * @return Collection<int, ClientTelephone>
     */
    public function getTelephones(): Collection
    {
        return $this->telephones;
    }

    public function addTelephone(ClientTelephone $telephone): static
    {
        if (!$this->telephones->contains($telephone)) {
            $this->telephones->add($telephone);
            $telephone->setClient($this);
        }

        return $this;
    }

    public function removeTelephone(ClientTelephone $telephone): static
    {
        // orphanRemoval se charge de la suppression en base.
        $this->telephones->removeElement($telephone);

        return $this;
    }

    /**
     * Numéro à appeler en priorité : celui marqué comme principal, à défaut
     * le premier enregistré.
     */
    public function getTelephonePrincipal(): ?ClientTelephone
    {
        foreach ($this->telephones as $telephone) {
            if ($telephone->isPrincipal()) {
                return $telephone;
            }
        }

        return $this->telephones->first() ?: null;
    }

    public function getDateCreation(): \DateTimeImmutable
    {
        return $this->dateCreation;
    }

    /**
     * Un compte rattaché à une fiche client doit être un compte client :
     * rattacher par erreur le compte d'un collaborateur lui ouvrirait
     * l'espace client avec les données d'un tiers.
     */
    #[Assert\Callback]
    public function validerRoleDuCompte(ExecutionContextInterface $context): void
    {
        if (null !== $this->user && !$this->user->hasRole(User::ROLE_CLIENT)) {
            $context->buildViolation('Le compte rattaché doit posséder le rôle client.')
                ->atPath('user')
                ->addViolation();
        }
    }

    public function __toString(): string
    {
        return (string) $this->nom;
    }
}
