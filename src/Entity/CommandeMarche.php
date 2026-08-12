<?php

namespace App\Entity;

use App\Attribute\Auditable;
use App\Enum\StatutCommandeMarche;
use App\Enum\TypeAgent;
use App\Repository\CommandeMarcheRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Commande du pôle Marché : le client confie une liste de courses et un
 * budget, un agent collecteur réalise les achats puis livre.
 *
 * L'agence se rémunère par des frais de service, figés à la commande via
 * App\Entity\MontantFige : modifier la grille tarifaire ensuite reste sans
 * effet sur les commandes déjà passées (voir docs/tarification.md).
 *
 * Le budget confié appartient au client ; les frais de service sont le seul
 * revenu de l'agence. L'entité porte ces deux montants sans jamais les
 * additionner : toute arithmétique financière relève de
 * App\Service\MarcheFinanceService, autorité unique en la matière.
 */
#[Auditable(libelle: 'Commande marché')]
#[ORM\Entity(repositoryClass: CommandeMarcheRepository::class)]
#[ORM\Table(name: 'commande_marche')]
#[ORM\Index(name: 'idx_commande_statut', columns: ['statut', 'date_commande'])]
#[ORM\Index(name: 'idx_commande_agent', columns: ['agent_collecteur_id', 'statut'])]
class CommandeMarche implements Reglable
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Client::class)]
    #[ORM\JoinColumn(name: 'client_id', nullable: false, onDelete: 'RESTRICT')]
    #[Assert\NotNull(message: 'La commande doit être rattachée à un client.')]
    private ?Client $client = null;

    /**
     * Liste des courses telle que dictée par le client, en texte libre : les
     * articles d'un marché ne se prêtent pas à un catalogue fermé.
     */
    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank(message: 'La liste de courses est obligatoire.')]
    private ?string $listeCourses = null;

    /**
     * Budget confié par le client pour les achats, en FCFA. Distinct des
     * frais de service, qui rémunèrent l'agence.
     */
    #[ORM\Column]
    #[Assert\NotNull(message: 'Le budget confié est obligatoire.')]
    #[Assert\PositiveOrZero(message: 'Le budget ne peut pas être négatif.')]
    private ?int $budgetConfie = null;

    /**
     * Frais de service appliqués, recopiés depuis la formule tarifaire au
     * moment de la commande. Le libellé et le montant restent figés même si
     * la formule est modifiée, renommée ou désactivée par la suite.
     */
    #[ORM\Embedded(class: MontantFige::class, columnPrefix: 'frais_')]
    private MontantFige $fraisService;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: 'Le lieu de livraison est obligatoire.')]
    #[Assert\Length(max: 255)]
    private ?string $lieuLivraison = null;

    /**
     * Numéro à joindre pour la livraison. Recopié depuis la fiche client à la
     * saisie, mais modifiable : le destinataire n'est pas toujours le client.
     */
    #[ORM\Column(length: 20)]
    #[Assert\NotBlank(message: 'Un numéro de téléphone est obligatoire.')]
    #[Assert\Length(max: 20)]
    private ?string $telephone = null;

    #[ORM\Column(length: 20, enumType: StatutCommandeMarche::class)]
    private StatutCommandeMarche $statut = StatutCommandeMarche::NOUVELLE;

    /**
     * Collecteur chargé des achats et de la livraison. Nul tant que la
     * commande n'est pas affectée.
     */
    #[ORM\ManyToOne(targetEntity: Agent::class)]
    #[ORM\JoinColumn(name: 'agent_collecteur_id', nullable: true, onDelete: 'SET NULL')]
    private ?Agent $agentCollecteur = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $dateCommande;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $dateLivraison = null;

    /**
     * @var Collection<int, DepenseMarche>
     */
    #[ORM\OneToMany(
        mappedBy: 'commande',
        targetEntity: DepenseMarche::class,
        cascade: ['persist', 'remove'],
        orphanRemoval: true,
    )]
    #[ORM\OrderBy(['id' => 'ASC'])]
    #[Assert\Valid]
    private Collection $depenses;

    /**
     * La liste de courses découpée en lignes, telle que l'agence la travaille.
     *
     * Elle ne remplace pas `listeCourses` : ce texte reste la demande du
     * client, mot pour mot. Voir App\Entity\ArticleCommande.
     *
     * @var Collection<int, ArticleCommande>
     */
    #[ORM\OneToMany(
        mappedBy: 'commande',
        targetEntity: ArticleCommande::class,
        cascade: ['persist', 'remove'],
        orphanRemoval: true,
    )]
    #[ORM\OrderBy(['id' => 'ASC'])]
    #[Assert\Valid]
    private Collection $articles;

    public function __construct(?Client $client = null, ?MontantFige $fraisService = null)
    {
        $this->client = $client;
        $this->fraisService = $fraisService ?? new MontantFige();
        $this->depenses = new ArrayCollection();
        $this->articles = new ArrayCollection();
        $this->dateCommande = new \DateTimeImmutable();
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

    public function getListeCourses(): ?string
    {
        return $this->listeCourses;
    }

    public function setListeCourses(string $listeCourses): static
    {
        $this->listeCourses = $listeCourses;

        return $this;
    }

    public function getBudgetConfie(): ?int
    {
        return $this->budgetConfie;
    }

    public function setBudgetConfie(int $budgetConfie): static
    {
        $this->budgetConfie = $budgetConfie;

        return $this;
    }

    public function getFraisService(): MontantFige
    {
        return $this->fraisService;
    }

    /**
     * Applique des frais de service. Le MontantFige provient de
     * App\Service\Tarificateur::figer() : aucun montant n'est calculé ici.
     */
    public function setFraisService(MontantFige $fraisService): static
    {
        $this->fraisService = $fraisService;

        return $this;
    }

    public function getLieuLivraison(): ?string
    {
        return $this->lieuLivraison;
    }

    public function setLieuLivraison(string $lieuLivraison): static
    {
        $this->lieuLivraison = $lieuLivraison;

        return $this;
    }

    public function getTelephone(): ?string
    {
        return $this->telephone;
    }

    public function setTelephone(string $telephone): static
    {
        $this->telephone = $telephone;

        return $this;
    }

    public function getStatut(): StatutCommandeMarche
    {
        return $this->statut;
    }

    public function setStatut(StatutCommandeMarche $statut): static
    {
        $this->statut = $statut;

        return $this;
    }

    public function getAgentCollecteur(): ?Agent
    {
        return $this->agentCollecteur;
    }

    public function setAgentCollecteur(?Agent $agentCollecteur): static
    {
        $this->agentCollecteur = $agentCollecteur;

        return $this;
    }

    public function getDateCommande(): \DateTimeImmutable
    {
        return $this->dateCommande;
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
     * @return Collection<int, DepenseMarche>
     */
    public function getDepenses(): Collection
    {
        return $this->depenses;
    }

    public function addDepense(DepenseMarche $depense): static
    {
        if (!$this->depenses->contains($depense)) {
            $this->depenses->add($depense);
            $depense->setCommande($this);
        }

        return $this;
    }

    public function removeDepense(DepenseMarche $depense): static
    {
        $this->depenses->removeElement($depense);

        return $this;
    }

    /**
     * @return Collection<int, ArticleCommande>
     */
    public function getArticles(): Collection
    {
        return $this->articles;
    }

    public function addArticle(ArticleCommande $article): static
    {
        if (!$this->articles->contains($article)) {
            $this->articles->add($article);
            $article->setCommande($this);
        }

        return $this;
    }

    public function removeArticle(ArticleCommande $article): static
    {
        $this->articles->removeElement($article);

        return $this;
    }

    /**
     * Combien d'articles restent à trouver au marché.
     *
     * Sert au repère « 3 sur 7 » de la fiche : un décompte, pas un montant.
     */
    public function getArticlesRestants(): int
    {
        return $this->articles
            ->filter(static fn (ArticleCommande $a): bool => \App\Enum\StatutArticle::A_ACHETER === $a->getStatut())
            ->count()
        ;
    }

    /**
     * Part des dépenses appuyée par un justificatif, pour le contrôle des
     * pièces au retour du collecteur.
     */
    public function getDepensesSansJustificatif(): int
    {
        $sans = 0;

        foreach ($this->depenses as $depense) {
            if (!$depense->aUnJustificatif()) {
                ++$sans;
            }
        }

        return $sans;
    }

    #[Assert\Callback]
    public function validerCoherence(ExecutionContextInterface $context): void
    {
        if (null !== $this->agentCollecteur && TypeAgent::COLLECTEUR !== $this->agentCollecteur->getType()) {
            $context->buildViolation('L\'agent affecté doit être un agent collecteur.')
                ->atPath('agentCollecteur')
                ->addViolation();
        }

        if ($this->statut->exigeUnAgent() && null === $this->agentCollecteur) {
            $context->buildViolation(sprintf(
                'Une commande au statut « %s » doit avoir un collecteur affecté.',
                $this->statut->libelle(),
            ))
                ->atPath('agentCollecteur')
                ->addViolation();
        }

        if (StatutCommandeMarche::LIVREE === $this->statut && null === $this->dateLivraison) {
            $context->buildViolation('Une commande livrée doit porter une date de livraison.')
                ->atPath('dateLivraison')
                ->addViolation();
        }

        if (null !== $this->dateLivraison && $this->dateLivraison < $this->dateCommande) {
            $context->buildViolation('La date de livraison ne peut pas précéder la date de commande.')
                ->atPath('dateLivraison')
                ->addViolation();
        }
    }

    public function __toString(): string
    {
        return sprintf(
            'Commande marché n°%s — %s',
            $this->id ?? '?',
            $this->client?->getNom() ?? 'client inconnu',
        );
    }
}
