<?php

namespace App\Entity;

use App\Attribute\Auditable;
use App\Repository\PalierTarifaireRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Palier d'une formule tarifaire : un montant associé à une tranche.
 *
 * Exemple pour une prestation audiovisuelle facturée à la durée :
 *
 *   « 1 min »      bornes 0 → 60      12 000 FCFA
 *   « 1 min 30 »   bornes 61 → 90     17 000 FCFA
 *   « 3 min »      bornes 91 → 180    30 000 FCFA
 *
 * Les bornes sont exprimées dans l'unité naturelle du type de tarif
 * (secondes pour PAR_DUREE, rang de l'option pour PAR_OPTION) et servent à la
 * sélection automatique du palier par App\Service\Tarificateur. Un palier
 * purement descriptif peut les laisser vides : il sera alors choisi
 * explicitement plutôt que déduit d'une valeur.
 */
#[Auditable(libelle: 'Palier tarifaire')]
#[ORM\Entity(repositoryClass: PalierTarifaireRepository::class)]
#[ORM\Table(name: 'palier_tarifaire')]
#[ORM\Index(name: 'idx_palier_formule', columns: ['formule_id', 'position'])]
class PalierTarifaire
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Formule::class, inversedBy: 'paliers')]
    #[ORM\JoinColumn(name: 'formule_id', nullable: false, onDelete: 'CASCADE')]
    private ?Formule $formule = null;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank(message: 'Le libellé du palier est obligatoire.')]
    #[Assert\Length(max: 100)]
    private ?string $libelle = null;

    /**
     * Montant du palier en FCFA. Il prime sur le montant de base de la formule.
     */
    #[ORM\Column]
    #[Assert\NotNull(message: 'Le montant du palier est obligatoire.')]
    #[Assert\PositiveOrZero(message: 'Le montant ne peut pas être négatif.')]
    private ?int $montant = null;

    #[ORM\Column(nullable: true)]
    #[Assert\PositiveOrZero(message: 'La borne inférieure ne peut pas être négative.')]
    private ?int $valeurMin = null;

    #[ORM\Column(nullable: true)]
    #[Assert\PositiveOrZero(message: 'La borne supérieure ne peut pas être négative.')]
    private ?int $valeurMax = null;

    #[ORM\Column]
    private int $position = 0;

    #[ORM\Column]
    private bool $actif = true;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getFormule(): ?Formule
    {
        return $this->formule;
    }

    public function setFormule(?Formule $formule): static
    {
        $this->formule = $formule;

        return $this;
    }

    public function getLibelle(): ?string
    {
        return $this->libelle;
    }

    public function setLibelle(string $libelle): static
    {
        $this->libelle = $libelle;

        return $this;
    }

    public function getMontant(): ?int
    {
        return $this->montant;
    }

    public function setMontant(int $montant): static
    {
        $this->montant = $montant;

        return $this;
    }

    public function getValeurMin(): ?int
    {
        return $this->valeurMin;
    }

    public function setValeurMin(?int $valeurMin): static
    {
        $this->valeurMin = $valeurMin;

        return $this;
    }

    public function getValeurMax(): ?int
    {
        return $this->valeurMax;
    }

    public function setValeurMax(?int $valeurMax): static
    {
        $this->valeurMax = $valeurMax;

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): static
    {
        $this->position = $position;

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

    /**
     * Le palier couvre-t-il la valeur mesurée ? Une borne absente est
     * considérée comme ouverte de ce côté.
     */
    public function couvre(int $valeur): bool
    {
        if (null === $this->valeurMin && null === $this->valeurMax) {
            return false;
        }

        return (null === $this->valeurMin || $valeur >= $this->valeurMin)
            && (null === $this->valeurMax || $valeur <= $this->valeurMax);
    }

    #[Assert\Callback]
    public function validerBornes(ExecutionContextInterface $context): void
    {
        if (null !== $this->valeurMin && null !== $this->valeurMax && $this->valeurMax < $this->valeurMin) {
            $context->buildViolation('La borne supérieure doit être supérieure ou égale à la borne inférieure.')
                ->atPath('valeurMax')
                ->addViolation();

            return;
        }

        // Deux paliers qui se chevauchent rendraient la sélection automatique
        // ambiguë : le premier trouvé l'emporterait, silencieusement.
        if (null === $this->formule) {
            return;
        }

        foreach ($this->formule->getPaliers() as $autre) {
            if ($autre === $this || !$autre->isActif() || !$this->actif) {
                continue;
            }

            if ($this->chevauche($autre)) {
                $context->buildViolation(sprintf(
                    'Les bornes chevauchent celles du palier « %s ».',
                    $autre->getLibelle(),
                ))
                    ->atPath('valeurMin')
                    ->addViolation();

                return;
            }
        }
    }

    private function chevauche(self $autre): bool
    {
        // Un palier sans bornes n'entre pas dans la sélection automatique.
        if ((null === $this->valeurMin && null === $this->valeurMax)
            || (null === $autre->valeurMin && null === $autre->valeurMax)) {
            return false;
        }

        $debutA = $this->valeurMin ?? \PHP_INT_MIN;
        $finA = $this->valeurMax ?? \PHP_INT_MAX;
        $debutB = $autre->valeurMin ?? \PHP_INT_MIN;
        $finB = $autre->valeurMax ?? \PHP_INT_MAX;

        return $debutA <= $finB && $debutB <= $finA;
    }

    public function __toString(): string
    {
        return (string) $this->libelle;
    }
}
