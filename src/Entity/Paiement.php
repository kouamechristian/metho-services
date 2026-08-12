<?php

namespace App\Entity;

use App\Attribute\Auditable;
use App\Enum\MoyenPaiement;
use App\Enum\StatutPaiement;
use App\Enum\TypePaiement;
use App\Repository\PaiementRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Règlement reçu d'un client, quel que soit le pôle concerné.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  LE RATTACHEMENT POLYMORPHE
 *
 *  Un paiement se rapporte à **un et un seul** dossier : une commande Marché,
 *  une prestation ou une réservation. Plutôt qu'un couple
 *  (type, identifiant) — la forme habituelle du polymorphisme, qui prive la
 *  base de toute intégrité — l'entité porte trois clés étrangères nullables
 *  dont une seule est renseignée.
 *
 *  Le coût est une colonne vide de plus par ligne ; le gain est considérable :
 *  la base refuse elle-même un paiement rattaché à une commande inexistante,
 *  et une commande qui porte des règlements ne peut pas être supprimée. La
 *  contrainte « une et une seule » est vérifiée à la validation.
 *
 *  Les appelants n'en voient rien : getReglable() rend le dossier, quel qu'il
 *  soit, derrière l'interface App\Entity\Reglable.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * Deux natures d'argent transitent par cette table et ne se mélangent jamais :
 * les règlements ordinaires (acompte, solde) rémunèrent l'agence, tandis que
 * le BUDGET_MARCHE est l'argent du client, confié pour ses achats. Aucune
 * méthode ne les additionne ; le tri est fait par App\Service\SuiviReglements.
 *
 * Le montant est un entier en FCFA — le franc CFA n'ayant pas de subdivision
 * en usage, aucun risque d'arrondi flottant.
 */
#[Auditable(libelle: 'Paiement')]
#[ORM\Entity(repositoryClass: PaiementRepository::class)]
#[ORM\Table(name: 'paiement')]
#[ORM\UniqueConstraint(name: 'uniq_paiement_reference', columns: ['moyen', 'reference_transaction'])]
#[ORM\Index(name: 'idx_paiement_statut', columns: ['statut', 'date'])]
#[ORM\Index(name: 'idx_paiement_commande', columns: ['commande_marche_id', 'statut'])]
#[ORM\Index(name: 'idx_paiement_prestation', columns: ['prestation_id', 'statut'])]
#[ORM\Index(name: 'idx_paiement_reservation', columns: ['reservation_id', 'statut'])]
#[UniqueEntity(
    fields: ['moyen', 'referenceTransaction'],
    message: 'Cette référence de transaction a déjà été enregistrée pour ce moyen de paiement.',
    errorPath: 'referenceTransaction',
    // Une référence absente — les espèces — ne peut pas faire doublon.
    ignoreNull: true,
)]
class Paiement
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    #[Assert\NotNull(message: 'Le montant du règlement est obligatoire.')]
    #[Assert\Positive(message: 'Un règlement porte sur un montant supérieur à zéro.')]
    private ?int $montant = null;

    #[ORM\Column(length: 20, enumType: MoyenPaiement::class)]
    #[Assert\NotNull(message: 'Le moyen de paiement est obligatoire.')]
    private ?MoyenPaiement $moyen = null;

    #[ORM\Column(length: 20, enumType: TypePaiement::class)]
    #[Assert\NotNull(message: 'Le type de règlement est obligatoire.')]
    private ?TypePaiement $type = null;

    /**
     * Référence remise par l'opérateur de monnaie électronique, seule pièce
     * permettant le rapprochement avec son relevé. Sans objet pour un
     * encaissement en espèces.
     */
    #[ORM\Column(length: 100, nullable: true)]
    #[Assert\Length(max: 100)]
    private ?string $referenceTransaction = null;

    /**
     * Référence que **nous** transmettons à l'opérateur lors de l'initiation,
     * et qu'il nous renvoie dans sa notification.
     *
     * C'est le fil qui relie un webhook à son règlement : sans elle, une
     * notification serait impossible à rattacher. Unique, et nulle pour un
     * encaissement au comptoir, qui ne passe par aucune passerelle.
     */
    #[ORM\Column(length: 64, nullable: true, unique: true)]
    #[Assert\Length(max: 64)]
    private ?string $referenceInterne = null;

    /**
     * URL vers laquelle envoyer le client pour qu'il valide — Wave, Orange
     * Money. Nulle chez MTN, qui pousse la demande sur le téléphone.
     */
    #[ORM\Column(length: 500, nullable: true)]
    #[Assert\Length(max: 500)]
    private ?string $urlPaiement = null;

    /**
     * Motif d'échec renvoyé par l'opérateur. Conservé tel quel : c'est lui
     * qu'on cite en réclamation.
     */
    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    private ?string $codeEchec = null;

    /**
     * Instant où l'opérateur a tranché — confirmation ou échec. Distinct de
     * `date`, qui est celle du mouvement d'argent.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $dateResolution = null;

    /**
     * Date du règlement — celle du mouvement d'argent, qui n'est pas
     * forcément celle de la saisie.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    #[Assert\NotNull(message: 'La date du règlement est obligatoire.')]
    private ?\DateTimeImmutable $date = null;

    #[ORM\Column(length: 20, enumType: StatutPaiement::class)]
    private StatutPaiement $statut = StatutPaiement::EN_ATTENTE;

    /**
     * RESTRICT sur les trois rattachements : un dossier qui porte des
     * règlements ne disparaît pas. L'historique de caisse doit rester lisible.
     */
    #[ORM\ManyToOne(targetEntity: CommandeMarche::class)]
    #[ORM\JoinColumn(name: 'commande_marche_id', nullable: true, onDelete: 'RESTRICT')]
    private ?CommandeMarche $commandeMarche = null;

    #[ORM\ManyToOne(targetEntity: Prestation::class)]
    #[ORM\JoinColumn(name: 'prestation_id', nullable: true, onDelete: 'RESTRICT')]
    private ?Prestation $prestation = null;

    #[ORM\ManyToOne(targetEntity: Reservation::class)]
    #[ORM\JoinColumn(name: 'reservation_id', nullable: true, onDelete: 'RESTRICT')]
    private ?Reservation $reservation = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $dateEnregistrement;

    public function __construct(
        ?Reglable $reglable = null,
        ?int $montant = null,
        ?MoyenPaiement $moyen = null,
        ?TypePaiement $type = null,
        ?\DateTimeImmutable $date = null,
    ) {
        $this->montant = $montant;
        $this->moyen = $moyen;
        $this->type = $type;
        $this->date = $date ?? new \DateTimeImmutable();
        $this->dateEnregistrement = new \DateTimeImmutable();

        if (null !== $reglable) {
            $this->rattacherA($reglable);
        }

        // Un encaissement en espèces est acquis dès sa saisie ; un paiement
        // électronique attend la confirmation de l'opérateur.
        if (null !== $moyen) {
            $this->statut = $moyen->statutInitial();
        }
    }

    public function getId(): ?int
    {
        return $this->id;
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

    public function getMoyen(): ?MoyenPaiement
    {
        return $this->moyen;
    }

    public function setMoyen(MoyenPaiement $moyen): static
    {
        $this->moyen = $moyen;

        return $this;
    }

    public function getType(): ?TypePaiement
    {
        return $this->type;
    }

    public function setType(TypePaiement $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function getReferenceTransaction(): ?string
    {
        return $this->referenceTransaction;
    }

    public function setReferenceTransaction(?string $reference): static
    {
        $reference = null !== $reference ? trim($reference) : null;
        $this->referenceTransaction = '' !== $reference ? $reference : null;

        return $this;
    }

    public function getDate(): ?\DateTimeImmutable
    {
        return $this->date;
    }

    public function setDate(\DateTimeImmutable $date): static
    {
        $this->date = $date;

        return $this;
    }

    public function getStatut(): StatutPaiement
    {
        return $this->statut;
    }

    public function setStatut(StatutPaiement $statut): static
    {
        $this->statut = $statut;

        return $this;
    }

    public function getDateEnregistrement(): \DateTimeImmutable
    {
        return $this->dateEnregistrement;
    }

    // -----------------------------------------------------------------
    // Rattachement polymorphe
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

    /**
     * Dossier réglé par ce paiement, quel qu'il soit. C'est la seule voie
     * d'accès que devraient emprunter les appelants : elle leur épargne de
     * savoir laquelle des trois colonnes est renseignée.
     */
    public function getReglable(): ?Reglable
    {
        return $this->commandeMarche ?? $this->prestation ?? $this->reservation;
    }

    /**
     * Rattache le paiement à un dossier, en détachant tout autre : la règle
     * « un et un seul » est ainsi tenue par construction, et non seulement
     * constatée à la validation.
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
                'Un paiement ne peut pas se rattacher à un %s.',
                get_debug_type($reglable),
            )),
        };

        return $this;
    }

    /**
     * Client qui règle, lu sur le dossier rattaché : un paiement n'a pas de
     * client propre, sans quoi les deux pourraient diverger.
     */
    public function getClient(): ?Client
    {
        return $this->getReglable()?->getClient();
    }

    // -----------------------------------------------------------------
    // Cycle de vie
    // -----------------------------------------------------------------

    /**
     * L'argent est-il réellement entré en caisse ? Seul un règlement confirmé
     * compte dans le total payé (voir App\Service\SuiviReglements).
     */
    public function estEncaisse(): bool
    {
        return $this->statut->vautEncaissement();
    }

    /**
     * Ce règlement porte-t-il de l'argent qui reste au client ? Vrai pour le
     * budget confié d'une commande Marché, faux pour tout le reste.
     */
    public function estFondsClient(): bool
    {
        return true === $this->type?->estFondsClient();
    }

    public function confirmer(): static
    {
        $this->dateResolution = new \DateTimeImmutable();

        return $this->setStatut(StatutPaiement::CONFIRME);
    }

    public function marquerEchoue(?string $codeEchec = null): static
    {
        $this->codeEchec = null !== $codeEchec ? mb_substr($codeEchec, 0, 255) : $this->codeEchec;
        $this->dateResolution = new \DateTimeImmutable();

        return $this->setStatut(StatutPaiement::ECHOUE);
    }

    // -----------------------------------------------------------------
    // Passerelle de paiement mobile
    // -----------------------------------------------------------------

    public function getReferenceInterne(): ?string
    {
        return $this->referenceInterne;
    }

    public function setReferenceInterne(?string $reference): static
    {
        $this->referenceInterne = $reference;

        return $this;
    }

    public function getUrlPaiement(): ?string
    {
        return $this->urlPaiement;
    }

    public function setUrlPaiement(?string $url): static
    {
        $this->urlPaiement = $url;

        return $this;
    }

    public function getCodeEchec(): ?string
    {
        return $this->codeEchec;
    }

    public function getDateResolution(): ?\DateTimeImmutable
    {
        return $this->dateResolution;
    }

    /**
     * Ce règlement transite-t-il par une passerelle ? Un encaissement au
     * comptoir n'en a pas.
     */
    public function passeParUnePasserelle(): bool
    {
        return null !== $this->referenceInterne;
    }

    /**
     * L'opérateur a-t-il déjà tranché ? Un règlement résolu ne se rejoue pas :
     * c'est cette question, et elle seule, qui rend le traitement des webhooks
     * idempotent (voir App\Service\RecepteurWebhookPaiement).
     */
    public function estResolu(): bool
    {
        return $this->statut->estFinal();
    }

    /**
     * Attache le résultat d'une initiation : la référence qui reliera la
     * notification à ce règlement, et de quoi guider le client.
     */
    public function initierAupresDe(string $referenceInterne, ?string $referenceOperateur, ?string $urlPaiement): static
    {
        $this->referenceInterne = $referenceInterne;
        $this->urlPaiement = $urlPaiement;
        $this->statut = StatutPaiement::EN_ATTENTE;

        if (null !== $referenceOperateur) {
            $this->setReferenceTransaction($referenceOperateur);
        }

        return $this;
    }

    // -----------------------------------------------------------------
    // Cohérence
    // -----------------------------------------------------------------

    #[Assert\Callback]
    public function validerCoherence(ExecutionContextInterface $context): void
    {
        $this->validerRattachement($context);
        $this->validerReference($context);
    }

    /**
     * Un paiement sans dossier n'est rattachable à rien, et un paiement
     * rattaché à deux dossiers serait compté deux fois par le suivi des
     * règlements. Les deux sont refusés.
     */
    private function validerRattachement(ExecutionContextInterface $context): void
    {
        $rattachements = array_filter([$this->commandeMarche, $this->prestation, $this->reservation]);

        if ([] === $rattachements) {
            $context->buildViolation('Un règlement doit être rattaché à une commande, une prestation ou une réservation.')
                ->atPath('commandeMarche')
                ->addViolation();

            return;
        }

        if (count($rattachements) > 1) {
            $context->buildViolation('Un règlement ne peut se rattacher qu\'à un seul dossier.')
                ->atPath('commandeMarche')
                ->addViolation();

            return;
        }

        // Le budget confié n'existe que dans le pôle Marché : une prestation
        // ou une location n'en ont pas.
        if (true === $this->type?->estReserveAuMarche() && null === $this->commandeMarche) {
            $context->buildViolation(sprintf(
                'Le type « %s » ne s\'applique qu\'à une commande du pôle Marché.',
                $this->type->libelle(),
            ))
                ->atPath('type')
                ->addViolation();
        }
    }

    /**
     * Un paiement électronique sans référence ne peut pas être rapproché du
     * relevé de l'opérateur : il serait invérifiable.
     */
    private function validerReference(ExecutionContextInterface $context): void
    {
        if (null === $this->moyen) {
            return;
        }

        if ($this->moyen->exigeUneReference() && null === $this->referenceTransaction) {
            $context->buildViolation(sprintf(
                'Un règlement %s doit porter la référence de transaction de l\'opérateur.',
                $this->moyen->libelle(),
            ))
                ->atPath('referenceTransaction')
                ->addViolation();
        }
    }

    public function __toString(): string
    {
        return sprintf(
            '%s FCFA — %s (%s)',
            number_format((int) $this->montant, 0, ',', ' '),
            $this->moyen?->libelle() ?? 'moyen inconnu',
            $this->statut->libelle(),
        );
    }
}
