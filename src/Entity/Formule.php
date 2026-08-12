<?php

namespace App\Entity;

use App\Attribute\Auditable;
use App\Enum\Pole;
use App\Enum\TypeTarif;
use App\Repository\FormuleRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\Criteria;
use Doctrine\Common\Collections\Order;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Formule tarifaire paramétrable.
 *
 * Aucun montant n'est écrit en dur dans l'application : tous les prix
 * proviennent de cette table, alimentée depuis le back office.
 *
 * Le montant porté ici est le **montant de base**. Si la formule possède des
 * paliers, celui du palier retenu prime sur le montant de base ; ce dernier
 * sert alors de valeur de repli lorsqu'aucun palier ne correspond.
 *
 * Toute évolution du montant est historisée (voir TarifHistorique) : le prix
 * en vigueur à une date passée reste consultable.
 */
#[Auditable(libelle: 'Formule tarifaire')]
#[ORM\Entity(repositoryClass: FormuleRepository::class)]
#[ORM\Table(name: 'formule')]
#[ORM\UniqueConstraint(name: 'uniq_formule_libelle_pole', columns: ['libelle', 'pole'])]
#[ORM\Index(name: 'idx_formule_pole', columns: ['pole', 'actif'])]
#[UniqueEntity(
    fields: ['libelle', 'pole'],
    message: 'Une formule porte déjà ce libellé pour ce pôle.',
    errorPath: 'libelle',
)]
class Formule
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 150)]
    #[Assert\NotBlank(message: 'Le libellé de la formule est obligatoire.')]
    #[Assert\Length(max: 150)]
    private ?string $libelle = null;

    #[ORM\Column(length: 20, enumType: Pole::class)]
    #[Assert\NotNull(message: 'Le pôle est obligatoire.')]
    private ?Pole $pole = null;

    #[ORM\Column(length: 20, enumType: TypeTarif::class)]
    #[Assert\NotNull(message: 'Le type de tarif est obligatoire.')]
    private ?TypeTarif $typeTarif = null;

    /**
     * Montant de base en FCFA. Le franc CFA n'ayant pas de subdivision en
     * usage, les montants sont des entiers — aucun risque d'arrondi flottant.
     */
    #[ORM\Column]
    #[Assert\NotNull(message: 'Le montant est obligatoire.')]
    #[Assert\PositiveOrZero(message: 'Le montant ne peut pas être négatif.')]
    private ?int $montant = null;

    /**
     * Une formule désactivée reste en base — elle est nécessaire à la lecture
     * de l'historique — mais ne peut plus être appliquée à une commande.
     */
    #[ORM\Column]
    private bool $actif = true;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    /**
     * @var Collection<int, PalierTarifaire>
     */
    #[ORM\OneToMany(
        mappedBy: 'formule',
        targetEntity: PalierTarifaire::class,
        cascade: ['persist', 'remove'],
        orphanRemoval: true,
    )]
    #[ORM\OrderBy(['position' => 'ASC', 'id' => 'ASC'])]
    #[Assert\Valid]
    private Collection $paliers;

    public function __construct()
    {
        $this->paliers = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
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

    public function getPole(): ?Pole
    {
        return $this->pole;
    }

    public function setPole(Pole $pole): static
    {
        $this->pole = $pole;

        return $this;
    }

    public function getTypeTarif(): ?TypeTarif
    {
        return $this->typeTarif;
    }

    public function setTypeTarif(TypeTarif $typeTarif): static
    {
        $this->typeTarif = $typeTarif;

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

    public function isActif(): bool
    {
        return $this->actif;
    }

    public function setActif(bool $actif): static
    {
        $this->actif = $actif;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    /**
     * @return Collection<int, PalierTarifaire>
     */
    public function getPaliers(): Collection
    {
        return $this->paliers;
    }

    /**
     * @return Collection<int, PalierTarifaire>
     */
    public function getPaliersActifs(): Collection
    {
        return $this->paliers->matching(
            Criteria::create()
                ->where(Criteria::expr()->eq('actif', true))
                ->orderBy(['position' => Order::Ascending])
        );
    }

    public function addPalier(PalierTarifaire $palier): static
    {
        if (!$this->paliers->contains($palier)) {
            $this->paliers->add($palier);
            $palier->setFormule($this);
        }

        return $this;
    }

    public function removePalier(PalierTarifaire $palier): static
    {
        $this->paliers->removeElement($palier);

        return $this;
    }

    public function accepteDesPaliers(): bool
    {
        return true === $this->typeTarif?->acceptePaliers();
    }

    public function __toString(): string
    {
        return (string) $this->libelle;
    }
}
