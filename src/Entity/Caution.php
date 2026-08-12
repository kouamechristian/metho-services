<?php

namespace App\Entity;

use App\Enum\StatutCaution;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Caution consignée au titre d'une location.
 *
 * La caution n'est **pas** un revenu : c'est une somme appartenant au client,
 * détenue le temps de la location puis rendue. Elle n'est additionnée au tarif
 * nulle part, exactement comme le budget confié d'une commande Marché n'est
 * jamais mêlé aux frais de service.
 *
 * Trois états seulement (voir App\Enum\StatutCaution) :
 *
 *   pas de caution   → montant nul, aucun statut
 *   consignée        → l'agence détient la somme, elle reste due au client
 *   restituée        → rendue en totalité
 *   retenue          → tout ou partie conservée, avec un motif
 *
 * Objet-valeur immuable : restituer ou retenir produit une nouvelle instance.
 * C'est ce qui garantit qu'une caution ne peut pas être « à moitié modifiée »
 * — montant changé sans statut, retenue sans motif.
 */
#[ORM\Embeddable]
class Caution
{
    /**
     * Somme consignée, en FCFA. Null lorsque la location n'en demande pas.
     */
    #[ORM\Column(nullable: true)]
    private ?int $montant = null;

    #[ORM\Column(length: 20, nullable: true, enumType: StatutCaution::class)]
    private ?StatutCaution $statut = null;

    /**
     * Part effectivement conservée par l'agence. Renseignée pour une retenue,
     * nulle sinon. Une retenue partielle laisse le solde à restituer.
     */
    #[ORM\Column(nullable: true)]
    private ?int $montantRetenu = null;

    /**
     * Motif de la retenue — dommage constaté, carburant manquant, retard. La
     * somme conservée doit toujours pouvoir être justifiée au client.
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $motif = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $dateReglement = null;

    public function __construct(
        ?int $montant = null,
        ?StatutCaution $statut = null,
        ?int $montantRetenu = null,
        ?string $motif = null,
        ?\DateTimeImmutable $dateReglement = null,
    ) {
        $this->montant = $montant;
        // Une caution demandée est consignée par défaut : elle ne peut pas
        // exister sans état.
        $this->statut = $statut ?? (null !== $montant && $montant > 0 ? StatutCaution::CONSIGNEE : null);
        $this->montantRetenu = $montantRetenu;
        $this->motif = $motif;
        $this->dateReglement = $dateReglement;
    }

    public function getMontant(): ?int
    {
        return $this->montant;
    }

    public function getStatut(): ?StatutCaution
    {
        return $this->statut;
    }

    public function getMontantRetenu(): ?int
    {
        return $this->montantRetenu;
    }

    public function getMotif(): ?string
    {
        return $this->motif;
    }

    public function getDateReglement(): ?\DateTimeImmutable
    {
        return $this->dateReglement;
    }

    public function estDemandee(): bool
    {
        return null !== $this->montant && $this->montant > 0;
    }

    public function estReglee(): bool
    {
        return true === $this->statut?->estReglee();
    }

    /**
     * Somme effectivement rendue au client : la totalité pour une
     * restitution, le solde pour une retenue partielle, rien pour une retenue
     * totale.
     */
    public function montantRestitue(): int
    {
        if (!$this->estDemandee()) {
            return 0;
        }

        return match ($this->statut) {
            StatutCaution::RESTITUEE => (int) $this->montant,
            StatutCaution::RETENUE => max(0, (int) $this->montant - (int) $this->montantRetenu),
            default => 0,
        };
    }

    /**
     * Une retenue peut ne porter que sur une partie de la somme : le solde est
     * alors rendu au client.
     */
    public function estPartielle(): bool
    {
        return StatutCaution::RETENUE === $this->statut && $this->montantRestitue() > 0;
    }

    /**
     * Nouvelle caution portant un montant, remise à l'état consigné. Sert à la
     * saisie : changer la somme d'une caution déjà réglée n'aurait pas de sens.
     */
    public function avecMontant(?int $montant): self
    {
        if ($montant === $this->montant) {
            return $this;
        }

        return new self($montant);
    }

    public function restituer(?\DateTimeImmutable $date = null): self
    {
        return new self(
            montant: $this->montant,
            statut: StatutCaution::RESTITUEE,
            dateReglement: $date ?? new \DateTimeImmutable(),
        );
    }

    /**
     * Retient tout ou partie de la caution. Sans montant précisé, la totalité
     * est conservée.
     */
    public function retenir(?int $montantRetenu = null, ?string $motif = null, ?\DateTimeImmutable $date = null): self
    {
        $retenu = min((int) $this->montant, max(0, $montantRetenu ?? (int) $this->montant));

        return new self(
            montant: $this->montant,
            statut: StatutCaution::RETENUE,
            montantRetenu: $retenu,
            motif: $motif,
            dateReglement: $date ?? new \DateTimeImmutable(),
        );
    }

    public function __toString(): string
    {
        if (!$this->estDemandee()) {
            return 'aucune caution';
        }

        $montant = number_format((int) $this->montant, 0, ',', ' ');

        return match ($this->statut) {
            StatutCaution::RESTITUEE => sprintf('%s FCFA restitués', $montant),
            StatutCaution::RETENUE => sprintf(
                '%s FCFA retenus sur %s FCFA',
                number_format((int) $this->montantRetenu, 0, ',', ' '),
                $montant,
            ),
            default => sprintf('%s FCFA consignés', $montant),
        };
    }
}
