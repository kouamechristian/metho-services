<?php

namespace App\Entity;

use App\Attribute\Auditable;
use App\Enum\CategorieVehicule;
use App\Enum\EtatVehicule;
use App\Repository\VehiculeRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Véhicule du parc, pôle Location.
 *
 * L'immatriculation identifie le véhicule vis-à-vis des tiers (contrat,
 * assurance, contravention) : elle est unique et normalisée en majuscules à
 * l'écriture, pour qu'une même plaque saisie « ab-123-cd » ou « AB 123 CD »
 * ne crée pas deux fiches.
 *
 * La photo n'est pas stockée en base : la colonne porte le chemin relatif
 * remis par App\Service\StockagePhotosVehicules, dont les fichiers vivent hors
 * de public/ (voir cette classe).
 */
#[Auditable(libelle: 'Véhicule')]
#[ORM\Entity(repositoryClass: VehiculeRepository::class)]
#[ORM\Table(name: 'vehicule')]
#[ORM\UniqueConstraint(name: 'uniq_vehicule_immatriculation', columns: ['immatriculation'])]
#[ORM\Index(name: 'idx_vehicule_etat', columns: ['etat'])]
#[ORM\Index(name: 'idx_vehicule_categorie', columns: ['categorie', 'etat'])]
#[UniqueEntity(
    fields: ['immatriculation'],
    message: 'Un véhicule du parc porte déjà cette immatriculation.',
)]
class Vehicule
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20)]
    #[Assert\NotBlank(message: 'L\'immatriculation est obligatoire.')]
    #[Assert\Length(
        min: 4,
        max: 20,
        minMessage: 'L\'immatriculation doit comporter au moins {{ limit }} caractères.',
        maxMessage: 'L\'immatriculation ne doit pas dépasser {{ limit }} caractères.',
    )]
    #[Assert\Regex(
        pattern: '/^[A-Z0-9][A-Z0-9 -]*[A-Z0-9]$/',
        message: 'L\'immatriculation ne peut contenir que des lettres, des chiffres, des espaces et des tirets.',
    )]
    private ?string $immatriculation = null;

    #[ORM\Column(length: 60)]
    #[Assert\NotBlank(message: 'La marque est obligatoire.')]
    #[Assert\Length(max: 60)]
    private ?string $marque = null;

    #[ORM\Column(length: 60)]
    #[Assert\NotBlank(message: 'Le modèle est obligatoire.')]
    #[Assert\Length(max: 60)]
    private ?string $modele = null;

    #[ORM\Column(length: 20, enumType: CategorieVehicule::class)]
    #[Assert\NotNull(message: 'La catégorie est obligatoire.')]
    private ?CategorieVehicule $categorie = null;

    /**
     * Places totales, conducteur compris — c'est le chiffre porté par la carte
     * grise et celui qu'attend un client qui compare deux véhicules.
     */
    #[ORM\Column]
    #[Assert\NotNull(message: 'Le nombre de places est obligatoire.')]
    #[Assert\Positive(message: 'Le nombre de places doit être supérieur à zéro.')]
    private ?int $nombrePlaces = null;

    /**
     * Un véhicule entre au parc disponible : il n'est ni loué, ni immobilisé
     * tant que rien ne l'indique.
     */
    #[ORM\Column(length: 20, enumType: EtatVehicule::class)]
    #[Assert\NotNull(message: 'L\'état du véhicule est obligatoire.')]
    private EtatVehicule $etat = EtatVehicule::DISPONIBLE;

    /**
     * Chemin relatif de la photo dans le répertoire de stockage, ou null tant
     * qu'aucune photo n'a été déposée.
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $photo = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getImmatriculation(): ?string
    {
        return $this->immatriculation;
    }

    /**
     * La normalisation est faite ici plutôt que dans le formulaire : toute
     * écriture, d'où qu'elle vienne, produit la même forme canonique.
     */
    public function setImmatriculation(string $immatriculation): static
    {
        $this->immatriculation = mb_strtoupper(trim(
            (string) preg_replace('/\s+/', ' ', $immatriculation)
        ));

        return $this;
    }

    public function getMarque(): ?string
    {
        return $this->marque;
    }

    public function setMarque(string $marque): static
    {
        $this->marque = trim($marque);

        return $this;
    }

    public function getModele(): ?string
    {
        return $this->modele;
    }

    public function setModele(string $modele): static
    {
        $this->modele = trim($modele);

        return $this;
    }

    public function getCategorie(): ?CategorieVehicule
    {
        return $this->categorie;
    }

    public function setCategorie(CategorieVehicule $categorie): static
    {
        $this->categorie = $categorie;

        return $this;
    }

    public function getNombrePlaces(): ?int
    {
        return $this->nombrePlaces;
    }

    public function setNombrePlaces(int $nombrePlaces): static
    {
        $this->nombrePlaces = $nombrePlaces;

        return $this;
    }

    public function getEtat(): EtatVehicule
    {
        return $this->etat;
    }

    public function setEtat(EtatVehicule $etat): static
    {
        $this->etat = $etat;

        return $this;
    }

    public function getPhoto(): ?string
    {
        return $this->photo;
    }

    public function setPhoto(?string $photo): static
    {
        $this->photo = $photo;

        return $this;
    }

    public function aUnePhoto(): bool
    {
        return null !== $this->photo && '' !== $this->photo;
    }

    public function estDisponible(): bool
    {
        return $this->etat->estLouable();
    }

    /**
     * Marque et modèle réunis, tels qu'on désigne le véhicule à l'oral.
     */
    public function getDesignation(): string
    {
        return trim(sprintf('%s %s', (string) $this->marque, (string) $this->modele));
    }

    /**
     * Un nombre de places très au-dessus de ce que la catégorie admet trahit
     * presque toujours une faute de frappe ou une catégorie mal choisie. La
     * saisie est refusée pour que la fiche reste exploitable au moment de
     * chercher un véhicule à la bonne capacité.
     */
    #[Assert\Callback]
    public function validerNombrePlaces(ExecutionContextInterface $context): void
    {
        if (null === $this->categorie || null === $this->nombrePlaces) {
            return;
        }

        $maximum = $this->categorie->placesMax();

        if ($this->nombrePlaces > $maximum) {
            $context->buildViolation(sprintf(
                'Un véhicule de catégorie « %s » ne peut pas dépasser %d places. Corrigez la capacité ou changez de catégorie.',
                $this->categorie->libelle(),
                $maximum,
            ))
                ->atPath('nombrePlaces')
                ->addViolation();
        }
    }

    public function __toString(): string
    {
        return trim(sprintf('%s — %s', (string) $this->immatriculation, $this->getDesignation()));
    }
}
