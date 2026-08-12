<?php

namespace App\Entity;

use App\Attribute\Auditable;
use App\Enum\StatutPrestation;
use App\Enum\TypePrestation;
use App\Repository\PrestationRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Prestation du pôle Prestations : communication, infographie, audiovisuel,
 * couverture médiatique, reportage photo ou événementiel.
 *
 * Le tarif est figé à l'acceptation du devis via App\Entity\MontantFige :
 * faire évoluer la grille tarifaire ensuite reste sans effet sur les
 * prestations déjà engagées (voir docs/tarification.md).
 *
 * Les options retenues par le client sont stockées en JSON : chaque type de
 * prestation a les siennes, et le catalogue s'enrichira sans migration. Les
 * clés d'usage courant sont néanmoins nommées par des constantes, pour éviter
 * qu'une faute de frappe ne crée une option fantôme.
 */
#[Auditable(libelle: 'Prestation')]
#[ORM\Entity(repositoryClass: PrestationRepository::class)]
#[ORM\Table(name: 'prestation')]
#[ORM\Index(name: 'idx_prestation_statut', columns: ['statut', 'date_prevue'])]
#[ORM\Index(name: 'idx_prestation_type', columns: ['type'])]
#[ORM\Index(name: 'idx_prestation_agent', columns: ['agent_affecte_id', 'statut'])]
class Prestation implements Reglable
{
    /**
     * Durée retenue, en secondes — c'est la valeur que
     * Tarificateur::figerPourValeur() confronte aux paliers d'une formule
     * facturée à la durée.
     */
    public const OPTION_DUREE_SECONDES = 'duree_secondes';

    /** Rendu en couleur ou en noir et blanc. */
    public const OPTION_FORMAT_COULEUR = 'format_couleur';

    /** Format standard ou large. */
    public const OPTION_FORMAT_TAILLE = 'format_taille';

    /** @var array<string, string> */
    public const FORMATS_COULEUR = [
        'couleur' => 'Couleur',
        'nb' => 'Noir et blanc',
    ];

    /** @var array<string, string> */
    public const FORMATS_TAILLE = [
        'standard' => 'Standard',
        'large' => 'Large',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Client::class)]
    #[ORM\JoinColumn(name: 'client_id', nullable: false, onDelete: 'RESTRICT')]
    #[Assert\NotNull(message: 'La prestation doit être rattachée à un client.')]
    private ?Client $client = null;

    #[ORM\Column(length: 30, enumType: TypePrestation::class)]
    #[Assert\NotNull(message: 'Le type de prestation est obligatoire.')]
    private ?TypePrestation $type = null;

    /**
     * Tarif appliqué, recopié depuis la formule au moment de l'engagement.
     * Le libellé et le montant restent figés même si la formule change de nom
     * ou de prix par la suite.
     */
    #[ORM\Embedded(class: MontantFige::class, columnPrefix: 'tarif_')]
    private MontantFige $tarif;

    /**
     * Options retenues : durée, format couleur / N&B, standard / large…
     *
     * @var array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $options = [];

    /**
     * Date d'intervention prévue. Inconnue au stade du devis, elle devient
     * obligatoire dès la planification.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $datePrevue = null;

    /**
     * Lieu d'intervention. Sans objet pour les prestations réalisées en
     * interne (communication, infographie).
     */
    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    private ?string $lieu = null;

    #[ORM\Column(length: 20, enumType: StatutPrestation::class)]
    private StatutPrestation $statut = StatutPrestation::DEVIS;

    /**
     * Agent chargé de la réalisation.
     *
     * Aucune contrainte de type n'est posée : ni « collecteur » ni
     * « chauffeur » ne décrit un opérateur audiovisuel ou un infographiste.
     * Le jour où un type d'agent adapté existera, une règle de cohérence
     * pourra être ajoutée ici, comme sur CommandeMarche.
     */
    #[ORM\ManyToOne(targetEntity: Agent::class)]
    #[ORM\JoinColumn(name: 'agent_affecte_id', nullable: true, onDelete: 'SET NULL')]
    private ?Agent $agentAffecte = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $dateCreation;

    /**
     * @var Collection<int, Livrable>
     */
    #[ORM\OneToMany(
        mappedBy: 'prestation',
        targetEntity: Livrable::class,
        cascade: ['persist', 'remove'],
        orphanRemoval: true,
    )]
    #[ORM\OrderBy(['id' => 'ASC'])]
    #[Assert\Valid]
    private Collection $livrables;

    public function __construct(?Client $client = null, ?TypePrestation $type = null, ?MontantFige $tarif = null)
    {
        $this->client = $client;
        $this->type = $type;
        $this->tarif = $tarif ?? new MontantFige();
        $this->livrables = new ArrayCollection();
        $this->dateCreation = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getClient(): ?Client
    {
        return $this->client;
    }

    public function setClient(Client $client): static
    {
        $this->client = $client;

        return $this;
    }

    public function getType(): ?TypePrestation
    {
        return $this->type;
    }

    public function setType(TypePrestation $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function getTarif(): MontantFige
    {
        return $this->tarif;
    }

    /**
     * Applique un tarif. Le MontantFige provient de
     * App\Service\Tarificateur::figer() : aucun montant n'est calculé ici.
     */
    public function setTarif(MontantFige $tarif): static
    {
        $this->tarif = $tarif;

        return $this;
    }

    public function getMontant(): int
    {
        return $this->tarif->getMontant();
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function setOptions(array $options): static
    {
        $this->options = $options;

        return $this;
    }

    public function getOption(string $cle, mixed $defaut = null): mixed
    {
        return $this->options[$cle] ?? $defaut;
    }

    public function setOption(string $cle, mixed $valeur): static
    {
        if (null === $valeur) {
            unset($this->options[$cle]);

            return $this;
        }

        $this->options[$cle] = $valeur;

        return $this;
    }

    /**
     * Durée retenue en secondes, à passer au tarificateur pour sélectionner
     * le palier applicable.
     */
    public function getDureeSecondes(): ?int
    {
        $duree = $this->getOption(self::OPTION_DUREE_SECONDES);

        return is_numeric($duree) ? (int) $duree : null;
    }

    public function setDureeSecondes(?int $secondes): static
    {
        return $this->setOption(self::OPTION_DUREE_SECONDES, $secondes);
    }

    /**
     * Accesseurs typés des options d'usage courant : ils permettent aux
     * formulaires de s'y relier directement, sans manipuler le tableau JSON.
     */
    public function getFormatCouleur(): ?string
    {
        $valeur = $this->getOption(self::OPTION_FORMAT_COULEUR);

        return is_string($valeur) ? $valeur : null;
    }

    public function setFormatCouleur(?string $format): static
    {
        return $this->setOption(self::OPTION_FORMAT_COULEUR, $format);
    }

    public function getFormatTaille(): ?string
    {
        $valeur = $this->getOption(self::OPTION_FORMAT_TAILLE);

        return is_string($valeur) ? $valeur : null;
    }

    public function setFormatTaille(?string $format): static
    {
        return $this->setOption(self::OPTION_FORMAT_TAILLE, $format);
    }

    /**
     * Options connues, rendues lisibles pour l'affichage. Les clés hors
     * catalogue sont reprises telles quelles.
     *
     * @return array<string, string>
     */
    public function getOptionsLisibles(): array
    {
        $lisibles = [];

        foreach ($this->options as $cle => $valeur) {
            $lisibles[$this->libelleOption($cle)] = match ($cle) {
                self::OPTION_DUREE_SECONDES => $this->formaterDuree((int) $valeur),
                self::OPTION_FORMAT_COULEUR => self::FORMATS_COULEUR[$valeur] ?? (string) $valeur,
                self::OPTION_FORMAT_TAILLE => self::FORMATS_TAILLE[$valeur] ?? (string) $valeur,
                default => is_scalar($valeur) ? (string) $valeur : json_encode($valeur),
            };
        }

        return $lisibles;
    }

    public function getDatePrevue(): ?\DateTimeImmutable
    {
        return $this->datePrevue;
    }

    public function setDatePrevue(?\DateTimeImmutable $datePrevue): static
    {
        $this->datePrevue = $datePrevue;

        return $this;
    }

    public function getLieu(): ?string
    {
        return $this->lieu;
    }

    public function setLieu(?string $lieu): static
    {
        $this->lieu = $lieu;

        return $this;
    }

    public function getStatut(): StatutPrestation
    {
        return $this->statut;
    }

    public function setStatut(StatutPrestation $statut): static
    {
        $this->statut = $statut;

        return $this;
    }

    public function getAgentAffecte(): ?Agent
    {
        return $this->agentAffecte;
    }

    public function setAgentAffecte(?Agent $agentAffecte): static
    {
        $this->agentAffecte = $agentAffecte;

        return $this;
    }

    public function getDateCreation(): \DateTimeImmutable
    {
        return $this->dateCreation;
    }

    /**
     * @return Collection<int, Livrable>
     */
    public function getLivrables(): Collection
    {
        return $this->livrables;
    }

    public function addLivrable(Livrable $livrable): static
    {
        if (!$this->livrables->contains($livrable)) {
            $this->livrables->add($livrable);
            $livrable->setPrestation($this);
        }

        return $this;
    }

    public function removeLivrable(Livrable $livrable): static
    {
        $this->livrables->removeElement($livrable);

        return $this;
    }

    /**
     * Tous les livrables attendus ont-ils été remis ? Faux s'il n'y en a
     * aucun : une prestation sans livrable n'est pas une prestation livrée.
     */
    public function tousLivrablesRemis(): bool
    {
        if ($this->livrables->isEmpty()) {
            return false;
        }

        foreach ($this->livrables as $livrable) {
            if (!$livrable->estLivre()) {
                return false;
            }
        }

        return true;
    }

    #[Assert\Callback]
    public function validerCoherence(ExecutionContextInterface $context): void
    {
        if ($this->statut->estEngagee() && null === $this->datePrevue) {
            $context->buildViolation(sprintf(
                'Une prestation au statut « %s » doit porter une date prévue.',
                $this->statut->libelle(),
            ))
                ->atPath('datePrevue')
                ->addViolation();
        }

        if ($this->statut->estEngagee() && null === $this->agentAffecte) {
            $context->buildViolation(sprintf(
                'Une prestation au statut « %s » doit avoir un agent affecté.',
                $this->statut->libelle(),
            ))
                ->atPath('agentAffecte')
                ->addViolation();
        }

        if ($this->statut->estEngagee()
            && true === $this->type?->seDerouleSurPlace()
            && (null === $this->lieu || '' === trim($this->lieu))) {
            $context->buildViolation(sprintf(
                'Une prestation « %s » se déroule sur place : le lieu est obligatoire.',
                $this->type->libelle(),
            ))
                ->atPath('lieu')
                ->addViolation();
        }

        $this->validerOptions($context);
    }

    private function validerOptions(ExecutionContextInterface $context): void
    {
        $duree = $this->getOption(self::OPTION_DUREE_SECONDES);

        if (null !== $duree && (!is_numeric($duree) || (int) $duree <= 0)) {
            $context->buildViolation('La durée doit être un nombre de secondes positif.')
                ->atPath('options')
                ->addViolation();
        }

        foreach ([
            self::OPTION_FORMAT_COULEUR => self::FORMATS_COULEUR,
            self::OPTION_FORMAT_TAILLE => self::FORMATS_TAILLE,
        ] as $cle => $valeursAdmises) {
            $valeur = $this->getOption($cle);

            if (null !== $valeur && !isset($valeursAdmises[$valeur])) {
                $context->buildViolation(sprintf(
                    'L\'option « %s » n\'accepte que : %s.',
                    $this->libelleOption($cle),
                    implode(', ', array_keys($valeursAdmises)),
                ))
                    ->atPath('options')
                    ->addViolation();
            }
        }
    }

    private function libelleOption(string $cle): string
    {
        return match ($cle) {
            self::OPTION_DUREE_SECONDES => 'Durée',
            self::OPTION_FORMAT_COULEUR => 'Format couleur',
            self::OPTION_FORMAT_TAILLE => 'Format',
            default => $cle,
        };
    }

    private function formaterDuree(int $secondes): string
    {
        $minutes = intdiv($secondes, 60);
        $reste = $secondes % 60;

        if (0 === $minutes) {
            return sprintf('%d s', $reste);
        }

        return 0 === $reste ? sprintf('%d min', $minutes) : sprintf('%d min %d s', $minutes, $reste);
    }

    public function __toString(): string
    {
        return sprintf(
            'Prestation n°%s — %s — %s',
            $this->id ?? '?',
            $this->type?->libelle() ?? 'type inconnu',
            $this->client?->getNom() ?? 'client inconnu',
        );
    }
}
