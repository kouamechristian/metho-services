<?php

namespace App\Entity;

use App\Attribute\Auditable;
use App\Repository\LivrableRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Élément remis au client au titre d'une prestation : montage vidéo, série
 * de photographies, maquette, dossier de presse…
 *
 * Seul le chemin du fichier est conservé. Contrairement aux justificatifs de
 * dépense, aucun stockage sécurisé n'est encore en place pour les livrables :
 * ils peuvent être volumineux (vidéo) et ne sont pas limités aux images. Le
 * dispositif décrit dans docs/justificatifs.md est le modèle à reprendre le
 * moment venu.
 */
#[Auditable(libelle: 'Livrable')]
#[ORM\Entity(repositoryClass: LivrableRepository::class)]
#[ORM\Table(name: 'livrable')]
#[ORM\Index(name: 'idx_livrable_prestation', columns: ['prestation_id'])]
class Livrable
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Prestation::class, inversedBy: 'livrables')]
    #[ORM\JoinColumn(name: 'prestation_id', nullable: false, onDelete: 'CASCADE')]
    private ?Prestation $prestation = null;

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank(message: 'La description du livrable est obligatoire.')]
    private ?string $description = null;

    /**
     * Chemin du fichier remis, relatif au répertoire de stockage des
     * livrables. Nul tant que le fichier n'a pas été déposé.
     */
    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    private ?string $fichier = null;

    /**
     * Date de remise effective au client. Nulle tant que le livrable est
     * attendu.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $dateLivraison = null;

    public function __construct(?string $description = null)
    {
        $this->description = $description;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPrestation(): ?Prestation
    {
        return $this->prestation;
    }

    public function setPrestation(?Prestation $prestation): static
    {
        $this->prestation = $prestation;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getFichier(): ?string
    {
        return $this->fichier;
    }

    public function setFichier(?string $fichier): static
    {
        $this->fichier = $fichier;

        return $this;
    }

    public function aUnFichier(): bool
    {
        return null !== $this->fichier && '' !== $this->fichier;
    }

    public function getDateLivraison(): ?\DateTimeImmutable
    {
        return $this->dateLivraison;
    }

    public function setDateLivraison(?\DateTimeImmutable $dateLivraison): static
    {
        $this->dateLivraison = $dateLivraison;

        return $this;
    }

    /**
     * Un livrable est remis dès lors qu'il porte une date de livraison.
     */
    public function estLivre(): bool
    {
        return null !== $this->dateLivraison;
    }

    /**
     * Marque la remise au client, à l'instant présent par défaut.
     */
    public function marquerLivre(?\DateTimeImmutable $date = null): static
    {
        $this->dateLivraison = $date ?? new \DateTimeImmutable();

        return $this;
    }

    #[Assert\Callback]
    public function validerCoherence(ExecutionContextInterface $context): void
    {
        if (null !== $this->dateLivraison
            && null !== $this->prestation
            && $this->dateLivraison < $this->prestation->getDateCreation()) {
            $context->buildViolation('La date de livraison ne peut pas précéder la création de la prestation.')
                ->atPath('dateLivraison')
                ->addViolation();
        }
    }

    public function __toString(): string
    {
        $description = (string) $this->description;

        return mb_strlen($description) > 60 ? mb_substr($description, 0, 57).'…' : $description;
    }
}
