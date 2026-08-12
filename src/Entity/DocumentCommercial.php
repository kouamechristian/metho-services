<?php

namespace App\Entity;

use App\Attribute\Auditable;
use App\Enum\Pole;
use App\Enum\TypeDocument;
use App\Repository\DocumentCommercialRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Devis ou facture émis pour un dossier, quel que soit le pôle.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  UN DOCUMENT EST UNE PHOTOGRAPHIE, PAS UNE VUE
 *
 *  Tout ce qui s'imprime est **recopié** ici à l'émission : les lignes, les
 *  totaux, le taux de TVA, jusqu'au nom et aux coordonnées du client. Rien
 *  n'est relu depuis le dossier au moment d'imprimer.
 *
 *  C'est ce qui garantit qu'une facture rééditée dans deux ans sort à
 *  l'identique — même si la prestation a changé, si la formule a été renommée,
 *  si le véhicule a quitté le parc ou si le client a déménagé. Une facture est
 *  une pièce comptable : elle ne bouge plus.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * Le rattachement au dossier suit le même principe que App\Entity\Paiement :
 * trois clés étrangères nullables dont une seule est renseignée, derrière
 * l'interface App\Entity\Reglable. Il sert à la navigation et au contrôle,
 * jamais à reconstituer le contenu du document.
 *
 * Tous les montants sont des entiers en FCFA.
 */
#[Auditable(libelle: 'Document commercial')]
#[ORM\Entity(repositoryClass: DocumentCommercialRepository::class)]
#[ORM\Table(name: 'document_commercial')]
#[ORM\UniqueConstraint(name: 'uniq_document_numero', columns: ['numero'])]
#[ORM\Index(name: 'idx_document_type', columns: ['type', 'date_emission'])]
#[ORM\Index(name: 'idx_document_commande', columns: ['commande_marche_id'])]
#[ORM\Index(name: 'idx_document_prestation', columns: ['prestation_id'])]
#[ORM\Index(name: 'idx_document_reservation', columns: ['reservation_id'])]
#[UniqueEntity(
    fields: ['numero'],
    message: 'Ce numéro de document a déjà été attribué.',
)]
class DocumentCommercial
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * Numéro de la série, attribué par App\Service\NumeroteurDocuments et
     * jamais réattribué : « FA-2026-00042 ».
     */
    #[ORM\Column(length: 30)]
    #[Assert\NotBlank(message: 'Le numéro du document est obligatoire.')]
    private ?string $numero = null;

    #[ORM\Column(length: 20, enumType: TypeDocument::class)]
    #[Assert\NotNull(message: 'Le type de document est obligatoire.')]
    private ?TypeDocument $type = null;

    #[ORM\Column(length: 20, enumType: Pole::class)]
    #[Assert\NotNull(message: 'Le pôle est obligatoire.')]
    private ?Pole $pole = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $dateEmission;

    /**
     * Fin de validité d'un devis, échéance de règlement d'une facture.
     */
    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $dateEcheance;

    // --- Rattachement au dossier -----------------------------------------

    #[ORM\ManyToOne(targetEntity: CommandeMarche::class)]
    #[ORM\JoinColumn(name: 'commande_marche_id', nullable: true, onDelete: 'RESTRICT')]
    private ?CommandeMarche $commandeMarche = null;

    #[ORM\ManyToOne(targetEntity: Prestation::class)]
    #[ORM\JoinColumn(name: 'prestation_id', nullable: true, onDelete: 'RESTRICT')]
    private ?Prestation $prestation = null;

    #[ORM\ManyToOne(targetEntity: Reservation::class)]
    #[ORM\JoinColumn(name: 'reservation_id', nullable: true, onDelete: 'RESTRICT')]
    private ?Reservation $reservation = null;

    #[ORM\ManyToOne(targetEntity: Client::class)]
    #[ORM\JoinColumn(name: 'client_id', nullable: true, onDelete: 'SET NULL')]
    private ?Client $client = null;

    // --- Identité du client, recopiée ------------------------------------

    /**
     * Le client peut changer de nom, d'adresse ou de téléphone ; le document
     * émis, lui, doit rester conforme à ce qui a été remis ce jour-là.
     */
    #[ORM\Column(length: 150)]
    private string $clientNom = '';

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $clientAdresse = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $clientTelephone = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $clientEmail = null;

    // --- Contenu ----------------------------------------------------------

    /**
     * Lignes détaillées, recopiées à l'émission.
     *
     * @var list<array<string, mixed>>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $lignes = [];

    /**
     * Objet du document, imprimé en tête du tableau.
     */
    #[ORM\Column(length: 255)]
    private string $objet = '';

    /**
     * Taux de TVA appliqué, en pourcentage entier. Zéro lorsque l'opération
     * n'y est pas soumise.
     */
    #[ORM\Column]
    #[Assert\PositiveOrZero(message: 'Le taux de TVA ne peut pas être négatif.')]
    private int $tauxTva = 0;

    #[ORM\Column]
    private int $totalHt = 0;

    #[ORM\Column]
    private int $totalTva = 0;

    #[ORM\Column]
    private int $totalTtc = 0;

    /**
     * Sommes qui transitent sans être un produit — budget confié, caution.
     * Additionnées au net à payer, jamais à la base taxable.
     */
    #[ORM\Column]
    private int $totalNonTaxable = 0;

    /**
     * Mentions propres à ce document : conditions particulières, rappel du
     * bilan d'une commande Marché, référence d'un contrat.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $mentions = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $dateCreation;

    public function __construct(
        ?string $numero = null,
        ?TypeDocument $type = null,
        ?Pole $pole = null,
        ?\DateTimeImmutable $dateEmission = null,
    ) {
        $this->numero = $numero;
        $this->type = $type;
        $this->pole = $pole;
        $this->dateEmission = ($dateEmission ?? new \DateTimeImmutable())->setTime(0, 0);
        $this->dateEcheance = $this->dateEmission->modify(
            sprintf('+%d days', $type?->delaiEnJours() ?? 30)
        );
        $this->dateCreation = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getNumero(): ?string
    {
        return $this->numero;
    }

    public function setNumero(string $numero): static
    {
        $this->numero = $numero;

        return $this;
    }

    public function getType(): ?TypeDocument
    {
        return $this->type;
    }

    public function getPole(): ?Pole
    {
        return $this->pole;
    }

    public function getDateEmission(): \DateTimeImmutable
    {
        return $this->dateEmission;
    }

    public function getDateEcheance(): \DateTimeImmutable
    {
        return $this->dateEcheance;
    }

    public function setDateEcheance(\DateTimeImmutable $date): static
    {
        $this->dateEcheance = $date->setTime(0, 0);

        return $this;
    }

    public function getDateCreation(): \DateTimeImmutable
    {
        return $this->dateCreation;
    }

    // -----------------------------------------------------------------
    // Dossier rattaché
    // -----------------------------------------------------------------

    public function getCommandeMarche(): ?CommandeMarche
    {
        return $this->commandeMarche;
    }

    public function getPrestation(): ?Prestation
    {
        return $this->prestation;
    }

    public function getReservation(): ?Reservation
    {
        return $this->reservation;
    }

    public function getReglable(): ?Reglable
    {
        return $this->commandeMarche ?? $this->prestation ?? $this->reservation;
    }

    /**
     * Rattache le document à un dossier en détachant tout autre : la règle
     * « un et un seul » tient par construction.
     */
    public function rattacherA(Reglable $reglable): static
    {
        $this->commandeMarche = null;
        $this->prestation = null;
        $this->reservation = null;

        match (true) {
            $reglable instanceof CommandeMarche => $this->commandeMarche = $reglable,
            $reglable instanceof Prestation => $this->prestation = $reglable,
            $reglable instanceof Reservation => $this->reservation = $reglable,
            default => throw new \InvalidArgumentException(sprintf(
                'Un document ne peut pas se rattacher à un %s.',
                get_debug_type($reglable),
            )),
        };

        $this->client = $reglable->getClient();

        return $this;
    }

    public function getClient(): ?Client
    {
        return $this->client;
    }

    // -----------------------------------------------------------------
    // Identité du client, recopiée
    // -----------------------------------------------------------------

    public function getClientNom(): string
    {
        return $this->clientNom;
    }

    public function getClientAdresse(): ?string
    {
        return $this->clientAdresse;
    }

    public function getClientTelephone(): ?string
    {
        return $this->clientTelephone;
    }

    public function getClientEmail(): ?string
    {
        return $this->clientEmail;
    }

    /**
     * Recopie l'identité du client telle qu'elle est aujourd'hui.
     */
    public function recopierLeClient(?Client $client): static
    {
        if (null === $client) {
            return $this;
        }

        $this->clientNom = mb_substr((string) $client->getNom(), 0, 150);
        $this->clientAdresse = $client->getLieuHabitation();
        $this->clientTelephone = $client->getTelephonePrincipal()?->getNumero();
        $this->clientEmail = $client->getEmail();

        return $this;
    }

    // -----------------------------------------------------------------
    // Contenu
    // -----------------------------------------------------------------

    public function getObjet(): string
    {
        return $this->objet;
    }

    public function setObjet(string $objet): static
    {
        $this->objet = mb_substr($objet, 0, 255);

        return $this;
    }

    /**
     * @return list<LigneDocument>
     */
    public function getLignes(): array
    {
        return array_map(
            static fn (array $ligne): LigneDocument => LigneDocument::fromArray($ligne),
            $this->lignes,
        );
    }

    /**
     * Recopie les lignes et fige les totaux. C'est le seul point d'entrée du
     * contenu chiffré : les totaux ne se saisissent pas à la main, ils se
     * déduisent des lignes.
     *
     * @param list<LigneDocument> $lignes
     */
    public function composer(array $lignes, int $tauxTva): static
    {
        $this->lignes = array_map(
            static fn (LigneDocument $ligne): array => $ligne->toArray(),
            array_values($lignes),
        );
        $this->tauxTva = max(0, $tauxTva);

        $baseTaxable = 0;
        $nonTaxable = 0;

        foreach ($lignes as $ligne) {
            $baseTaxable += $ligne->baseTaxable();
            $nonTaxable += $ligne->total() - $ligne->baseTaxable();
        }

        $this->totalHt = $baseTaxable;
        $this->totalNonTaxable = $nonTaxable;
        // Arrondi au franc : le FCFA n'a pas de subdivision en usage.
        $this->totalTva = (int) round($baseTaxable * $this->tauxTva / 100);
        $this->totalTtc = $this->totalHt + $this->totalTva + $this->totalNonTaxable;

        return $this;
    }

    public function getTauxTva(): int
    {
        return $this->tauxTva;
    }

    public function estSoumisALaTva(): bool
    {
        return $this->tauxTva > 0;
    }

    public function getTotalHt(): int
    {
        return $this->totalHt;
    }

    public function getTotalTva(): int
    {
        return $this->totalTva;
    }

    public function getTotalNonTaxable(): int
    {
        return $this->totalNonTaxable;
    }

    /**
     * Net à payer : base taxable + TVA + sommes qui transitent.
     */
    public function getTotalTtc(): int
    {
        return $this->totalTtc;
    }

    public function getMentions(): ?string
    {
        return $this->mentions;
    }

    public function setMentions(?string $mentions): static
    {
        $this->mentions = $mentions;

        return $this;
    }

    /**
     * Nom de fichier proposé au téléchargement.
     */
    public function nomDeFichier(): string
    {
        return sprintf('%s.pdf', (string) preg_replace('/[^A-Za-z0-9_-]/', '-', (string) $this->numero));
    }

    #[Assert\Callback]
    public function validerCoherence(ExecutionContextInterface $context): void
    {
        if (null === $this->getReglable()) {
            $context->buildViolation('Un document doit être rattaché à une commande, une prestation ou une réservation.')
                ->atPath('numero')
                ->addViolation();
        }

        if ($this->dateEcheance < $this->dateEmission) {
            $context->buildViolation('L\'échéance ne peut pas précéder la date d\'émission.')
                ->atPath('dateEcheance')
                ->addViolation();
        }

        // Le total doit toujours se déduire des lignes : un écart trahirait
        // une écriture directe, contournant composer().
        $attendu = $this->totalHt + $this->totalTva + $this->totalNonTaxable;

        if ($attendu !== $this->totalTtc) {
            $context->buildViolation(sprintf(
                'Totaux incohérents : %d attendus, %d enregistrés.',
                $attendu,
                $this->totalTtc,
            ))
                ->atPath('totalTtc')
                ->addViolation();
        }
    }

    public function __toString(): string
    {
        return sprintf('%s n° %s', $this->type?->libelle() ?? 'Document', $this->numero ?? '?');
    }
}
