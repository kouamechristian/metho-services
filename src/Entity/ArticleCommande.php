<?php

namespace App\Entity;

use App\Enum\StatutArticle;
use App\Repository\ArticleCommandeRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Une ligne de la liste de courses, telle que l'agence la travaille.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  CE QUE CETTE ENTITÉ EST, ET CE QU'ELLE N'EST PAS
 *
 *  Le client dépose sa liste en **texte libre** — c'est ce qu'il sait faire,
 *  et le formulaire public ne lui demande rien de plus
 *  (CommandeMarche::listeCourses). L'agence la découpe ensuite en lignes :
 *  c'est ce que porte cette entité.
 *
 *  Les deux coexistent, et ce n'est pas une redondance. Le texte libre est la
 *  **demande**, mot pour mot, et il ne se réécrit pas — c'est la pièce qui
 *  dit ce qui a été commandé. Les articles sont la **transcription de
 *  travail**, qui se corrige, s'annote et se coche au marché.
 * ═════════════════════════════════════════════════════════════════════════
 *
 *  UN ARTICLE NE PORTE AUCUNE SOMME DÉPENSÉE
 *
 *  C'est la précaution qui compte. `prixUnitaireEstime` est une **prévision**,
 *  et rien d'autre : elle n'entre dans aucun bilan, ne s'additionne à aucun
 *  revenu, et n'est jamais due par personne.
 *
 *  L'argent réellement sorti reste dans DepenseMarche, seule source du calcul
 *  financier (voir docs/finance-marche.md). L'article s'y **rattache** quand
 *  l'achat est fait — il pointe vers la dépense, il ne la recopie pas. Sans
 *  cette règle, le tableau afficherait un total que le bilan contredirait, et
 *  personne ne saurait lequel croire.
 * ═════════════════════════════════════════════════════════════════════════
 */
#[ORM\Entity(repositoryClass: ArticleCommandeRepository::class)]
#[ORM\Table(name: 'article_commande')]
#[ORM\Index(name: 'idx_article_commande', columns: ['commande_id'])]
// Nommée ici plutôt que déclarée par `unique: true` sur la jointure : Doctrine
// forgerait sinon un nom du genre `UNIQ_3B02521641D81563`, que la migration ne
// porte pas, et `doctrine:schema:validate` resterait rouge sur un écart
// d'intitulé. Un contrôle qui échoue en permanence finit par n'être plus lu.
#[ORM\UniqueConstraint(name: 'uniq_article_depense', columns: ['depense_id'])]
class ArticleCommande
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: CommandeMarche::class, inversedBy: 'articles')]
    #[ORM\JoinColumn(name: 'commande_id', nullable: false, onDelete: 'CASCADE')]
    private ?CommandeMarche $commande = null;

    #[ORM\Column(length: 150)]
    #[Assert\NotBlank(message: 'L\'article doit être nommé.')]
    #[Assert\Length(max: 150)]
    private ?string $libelle = null;

    /**
     * Ce qui précise l'attente sans changer l'article : une marque, une
     * qualité, un marché. « Riz » et « riz Papillon du marché d'Adjamé » ne
     * s'achètent pas au même endroit.
     */
    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    private ?string $precision = null;

    #[ORM\Column]
    #[Assert\Positive(message: 'La quantité doit être supérieure à zéro.')]
    #[Assert\LessThanOrEqual(value: 10000, message: 'Cette quantité paraît excessive.')]
    private int $quantite = 1;

    /**
     * Unité de la quantité — « régime », « sac de 25 kg », « L ». Facultative :
     * beaucoup d'articles se comptent à la pièce et n'en ont pas besoin.
     */
    #[ORM\Column(length: 30, nullable: true)]
    #[Assert\Length(max: 30)]
    private ?string $unite = null;

    /**
     * Prix unitaire attendu, en FCFA. **Prévision, jamais un dû.**
     */
    #[ORM\Column(nullable: true)]
    #[Assert\PositiveOrZero(message: 'Un prix estimé ne peut pas être négatif.')]
    private ?int $prixUnitaireEstime = null;

    #[ORM\Column(length: 20, enumType: StatutArticle::class)]
    private StatutArticle $statut = StatutArticle::A_ACHETER;

    /**
     * La dépense qui a soldé cet article, s'il a été acheté.
     *
     * Le lien est porté ici, et le montant réel est **lu** au travers : c'est
     * ce qui garantit qu'il n'existe qu'un seul chiffre. Une dépense
     * supprimée délie l'article (ON DELETE SET NULL) plutôt que de l'emporter
     * avec elle — la ligne de courses, elle, reste à acheter.
     */
    #[ORM\OneToOne(targetEntity: DepenseMarche::class)]
    #[ORM\JoinColumn(name: 'depense_id', nullable: true, onDelete: 'SET NULL')]
    private ?DepenseMarche $depense = null;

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
        $this->libelle = trim($libelle);

        return $this;
    }

    public function getPrecision(): ?string
    {
        return $this->precision;
    }

    public function setPrecision(?string $precision): static
    {
        $precision = null !== $precision ? trim($precision) : null;
        $this->precision = '' !== $precision ? $precision : null;

        return $this;
    }

    public function getQuantite(): int
    {
        return $this->quantite;
    }

    public function setQuantite(int $quantite): static
    {
        $this->quantite = $quantite;

        return $this;
    }

    public function getUnite(): ?string
    {
        return $this->unite;
    }

    public function setUnite(?string $unite): static
    {
        $unite = null !== $unite ? trim($unite) : null;
        $this->unite = '' !== $unite ? $unite : null;

        return $this;
    }

    /**
     * La quantité telle qu'on la lit : « 4 régimes », ou « 3 » sans unité.
     */
    public function quantiteLisible(): string
    {
        return null !== $this->unite
            ? sprintf('%d %s', $this->quantite, $this->unite)
            : (string) $this->quantite;
    }

    public function getPrixUnitaireEstime(): ?int
    {
        return $this->prixUnitaireEstime;
    }

    public function setPrixUnitaireEstime(?int $prixUnitaireEstime): static
    {
        $this->prixUnitaireEstime = $prixUnitaireEstime;

        return $this;
    }

    /**
     * Estimation de la ligne : quantité × prix unitaire attendu.
     *
     * C'est une **prévision d'affichage**, pas un montant. Elle n'entre dans
     * aucun bilan : docs/finance-marche.md pose que toute l'arithmétique de
     * l'argent vit dans MarcheFinanceService, à partir des seules dépenses.
     * Nulle tant qu'aucun prix n'est estimé — mieux vaut une case vide qu'un
     * zéro qu'on prendrait pour une gratuité.
     */
    public function estimationLigne(): ?int
    {
        return null !== $this->prixUnitaireEstime
            ? $this->quantite * $this->prixUnitaireEstime
            : null;
    }

    public function getStatut(): StatutArticle
    {
        return $this->statut;
    }

    public function setStatut(StatutArticle $statut): static
    {
        $this->statut = $statut;

        return $this;
    }

    public function getDepense(): ?DepenseMarche
    {
        return $this->depense;
    }

    /**
     * Rattache — ou détache — la dépense qui solde cet article.
     *
     * Le statut suit, et n'a donc jamais à être mis à jour à la main : un
     * article payé est acheté, un article délié redevient à acheter. Le seul
     * état qui survit au détachement est « introuvable », qui ne dit rien
     * d'un paiement mais d'une absence au marché.
     */
    public function setDepense(?DepenseMarche $depense): static
    {
        $this->depense = $depense;

        if (null !== $depense) {
            $this->statut = StatutArticle::ACHETE;
        } elseif (StatutArticle::ACHETE === $this->statut) {
            $this->statut = StatutArticle::A_ACHETER;
        }

        return $this;
    }

    /**
     * Montant réellement dépensé pour cet article, s'il est soldé.
     *
     * Lu au travers de la dépense, jamais recopié : il n'existe qu'un seul
     * chiffre, celui que le bilan compte.
     */
    public function montantReel(): ?int
    {
        return $this->depense?->getMontant();
    }

    public function __toString(): string
    {
        return sprintf('%s (%s)', (string) $this->libelle, $this->quantiteLisible());
    }
}
