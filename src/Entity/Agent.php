<?php

namespace App\Entity;

use App\Enum\Disponibilite;
use App\Enum\TypeAgent;
use App\Repository\AgentRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Agent de terrain de l'agence : collecteur ou chauffeur.
 *
 * Contrairement au client, un agent est toujours adossé à un compte de
 * connexion — il travaille dans le back office (saisie de collectes, suivi
 * de courses). L'identité (nom, prénom, téléphone) est donc portée par le
 * User rattaché et n'est pas dupliquée ici.
 */
#[ORM\Entity(repositoryClass: AgentRepository::class)]
#[ORM\Table(name: 'agent')]
#[ORM\Index(name: 'idx_agent_affectation', columns: ['type', 'disponibilite'])]
class Agent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * Un compte ne peut correspondre qu'à un seul agent. La suppression du
     * compte emporte la fiche agent, qui n'a pas d'existence sans lui.
     */
    #[ORM\OneToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, unique: true, onDelete: 'CASCADE')]
    #[Assert\NotNull(message: 'Un agent doit être rattaché à un compte utilisateur.')]
    private ?User $user = null;

    #[ORM\Column(length: 20, enumType: TypeAgent::class)]
    private TypeAgent $type;

    #[ORM\Column(length: 20, enumType: Disponibilite::class)]
    private Disponibilite $disponibilite = Disponibilite::DISPONIBLE;

    public function __construct(?User $user = null, ?TypeAgent $type = null)
    {
        $this->user = $user;
        $this->type = $type ?? TypeAgent::COLLECTEUR;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getType(): TypeAgent
    {
        return $this->type;
    }

    public function setType(TypeAgent $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function getDisponibilite(): Disponibilite
    {
        return $this->disponibilite;
    }

    public function setDisponibilite(Disponibilite $disponibilite): static
    {
        $this->disponibilite = $disponibilite;

        return $this;
    }

    /**
     * Un agent n'est réellement affectable que si son compte est encore actif.
     */
    public function estAffectable(): bool
    {
        return $this->disponibilite->estAffectable() && true === $this->user?->isActif();
    }

    public function getNomComplet(): string
    {
        return $this->user?->getNomComplet() ?? '';
    }

    /**
     * Le type d'agent et le rôle du compte doivent concorder : un agent
     * déclaré chauffeur dont le compte ne porte pas ROLE_CHAUFFEUR n'aurait
     * accès à aucun des écrans de son métier.
     */
    #[Assert\Callback]
    public function validerCoherenceDuRole(ExecutionContextInterface $context): void
    {
        if (null === $this->user) {
            return;
        }

        $roleAttendu = $this->type->roleAttendu();

        if (!$this->user->hasRole($roleAttendu)) {
            $context->buildViolation(sprintf(
                'Le compte rattaché doit posséder le rôle %s pour un agent de type « %s ».',
                $roleAttendu,
                $this->type->libelle(),
            ))
                ->atPath('type')
                ->addViolation();
        }
    }

    public function __toString(): string
    {
        $nom = $this->getNomComplet();

        return '' !== $nom ? sprintf('%s — %s', $nom, $this->type->libelle()) : $this->type->libelle();
    }
}
