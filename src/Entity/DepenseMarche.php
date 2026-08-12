<?php

namespace App\Entity;

use App\Attribute\Auditable;
use App\Repository\DepenseMarcheRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Poste d'achat réglé par le collecteur au cours d'une commande Marché.
 *
 * Le cumul des dépenses, rapproché du budget confié, donne la monnaie à
 * rendre au client — calcul assuré par App\Service\MarcheFinanceService.
 */
#[Auditable(libelle: 'Dépense marché')]
#[ORM\Entity(repositoryClass: DepenseMarcheRepository::class)]
#[ORM\Table(name: 'depense_marche')]
#[ORM\Index(name: 'idx_depense_commande', columns: ['commande_id'])]
class DepenseMarche
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: CommandeMarche::class, inversedBy: 'depenses')]
    #[ORM\JoinColumn(name: 'commande_id', nullable: false, onDelete: 'CASCADE')]
    private ?CommandeMarche $commande = null;

    /**
     * Poste d'achat : « Riz 5 kg », « Transport taxi », « Poisson frais »…
     */
    #[ORM\Column(length: 150)]
    #[Assert\NotBlank(message: 'Le libellé du poste d\'achat est obligatoire.')]
    #[Assert\Length(max: 150)]
    private ?string $libelle = null;

    /**
     * Montant réellement dépensé, en FCFA.
     */
    #[ORM\Column]
    #[Assert\NotNull(message: 'Le montant dépensé est obligatoire.')]
    #[Assert\PositiveOrZero(message: 'Le montant ne peut pas être négatif.')]
    private ?int $montant = null;

    /**
     * Chemin de la photo du reçu, relatif au répertoire de stockage
     * (voir App\Service\StockageJustificatifs). Facultatif : tous les
     * commerces d'un marché ne délivrent pas de reçu.
     *
     * Le fichier réside hors de public/ et n'est lisible qu'au travers de
     * JustificatifController. La valeur est produite par le service de
     * stockage, jamais saisie à la main.
     */
    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    private ?string $justificatif = null;

    public function __construct(?string $libelle = null, ?int $montant = null)
    {
        $this->libelle = $libelle;
        $this->montant = $montant;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCommande(): ?CommandeMarche
    {
        return $this->commande;
    }

    public function setCommande(?CommandeMarche $commande): static
    {
        $this->commande = $commande;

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

    public function getJustificatif(): ?string
    {
        return $this->justificatif;
    }

    public function setJustificatif(?string $justificatif): static
    {
        $this->justificatif = $justificatif;

        return $this;
    }

    public function aUnJustificatif(): bool
    {
        return null !== $this->justificatif && '' !== $this->justificatif;
    }

    public function __toString(): string
    {
        return sprintf('%s — %d FCFA', $this->libelle ?? '?', $this->montant ?? 0);
    }
}
