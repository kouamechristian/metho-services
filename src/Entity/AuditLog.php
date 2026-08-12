<?php

namespace App\Entity;

use App\Enum\AuditAction;
use App\Repository\AuditLogRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une entrée du journal d'audit (« mouchard »).
 *
 * Les entrées sont écrites automatiquement par App\EventSubscriber\AuditSubscriber
 * et ne sont jamais modifiées ensuite : l'entité est déclarée en lecture seule
 * auprès de Doctrine et n'expose aucun mutateur.
 */
#[ORM\Entity(repositoryClass: AuditLogRepository::class, readOnly: true)]
#[ORM\Table(name: 'audit_log')]
#[ORM\Index(name: 'idx_audit_horodatage', columns: ['horodatage'])]
#[ORM\Index(name: 'idx_audit_entite', columns: ['entite_classe', 'entite_id'])]
#[ORM\Index(name: 'idx_audit_action', columns: ['action'])]
class AuditLog
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * Auteur de l'action. Null pour une action système (console, migration).
     * La suppression d'un compte ne doit pas effacer la trace : la colonne
     * passe alors à NULL et l'e-mail conservé ci-dessous prend le relais.
     */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $utilisateur = null;

    /**
     * Instantané de l'e-mail au moment de l'action : le journal reste lisible
     * même si le compte est renommé ou dissocié par la suite.
     */
    #[ORM\Column(length: 180, nullable: true)]
    private ?string $utilisateurEmail = null;

    #[ORM\Column(length: 20, enumType: AuditAction::class)]
    private AuditAction $action;

    #[ORM\Column(length: 255)]
    private string $entiteClasse;

    #[ORM\Column(length: 100)]
    private string $entiteLibelle;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $entiteId = null;

    /**
     * Représentation lisible de l'objet au moment de l'action (son __toString).
     * Indispensable pour les suppressions, où l'objet n'existe plus.
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $entiteDescription = null;

    /**
     * État avant l'action. Null pour une création.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $donneesAvant = null;

    /**
     * État après l'action. Null pour une suppression.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $donneesApres = null;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $adresseIp = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $horodatage;

    /**
     * @param array<string, mixed>|null $donneesAvant
     * @param array<string, mixed>|null $donneesApres
     */
    public function __construct(
        AuditAction $action,
        string $entiteClasse,
        string $entiteLibelle,
        ?string $entiteId = null,
        ?string $entiteDescription = null,
        ?array $donneesAvant = null,
        ?array $donneesApres = null,
        ?User $utilisateur = null,
        ?string $utilisateurEmail = null,
        ?string $adresseIp = null,
    ) {
        $this->action = $action;
        $this->entiteClasse = $entiteClasse;
        $this->entiteLibelle = $entiteLibelle;
        $this->entiteId = $entiteId;
        $this->entiteDescription = $entiteDescription;
        $this->donneesAvant = $donneesAvant;
        $this->donneesApres = $donneesApres;
        $this->utilisateur = $utilisateur;
        $this->utilisateurEmail = $utilisateurEmail;
        $this->adresseIp = $adresseIp;
        $this->horodatage = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUtilisateur(): ?User
    {
        return $this->utilisateur;
    }

    public function getUtilisateurEmail(): ?string
    {
        return $this->utilisateurEmail;
    }

    /**
     * Libellé de l'auteur pour l'affichage, y compris pour les actions système.
     */
    public function getAuteur(): string
    {
        if (null !== $this->utilisateur) {
            return $this->utilisateur->getNomComplet();
        }

        return $this->utilisateurEmail ?? 'Système (console)';
    }

    public function getAction(): AuditAction
    {
        return $this->action;
    }

    public function getEntiteClasse(): string
    {
        return $this->entiteClasse;
    }

    public function getEntiteLibelle(): string
    {
        return $this->entiteLibelle;
    }

    public function getEntiteId(): ?string
    {
        return $this->entiteId;
    }

    public function getEntiteDescription(): ?string
    {
        return $this->entiteDescription;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getDonneesAvant(): ?array
    {
        return $this->donneesAvant;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getDonneesApres(): ?array
    {
        return $this->donneesApres;
    }

    /**
     * Union ordonnée des champs présents avant et après, pour construire le
     * tableau comparatif de la fiche de détail.
     *
     * @return list<string>
     */
    public function getChampsConcernes(): array
    {
        $champs = array_keys(($this->donneesAvant ?? []) + ($this->donneesApres ?? []));
        sort($champs);

        return $champs;
    }

    public function getAdresseIp(): ?string
    {
        return $this->adresseIp;
    }

    public function getHorodatage(): \DateTimeImmutable
    {
        return $this->horodatage;
    }
}
