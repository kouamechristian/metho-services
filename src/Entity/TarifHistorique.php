<?php

namespace App\Entity;

use App\Repository\TarifHistoriqueRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Période de validité d'un montant.
 *
 * Chaque montant appliqué par l'agence occupe une ligne, bornée par
 * `dateDebut` et `dateFin`. La ligne dont `dateFin` est NULL porte le montant
 * en vigueur. Les lignes sont écrites automatiquement par
 * App\EventSubscriber\TarifHistoriqueSubscriber, jamais à la main.
 *
 * `palier` vaut NULL lorsque la ligne concerne le montant de base de la
 * formule ; il est renseigné pour l'historique d'un palier.
 *
 * Cette table répond à la question « quel prix appliquions-nous le
 * 12 mars ? ». Elle ne remplace pas le figement du montant sur la commande
 * elle-même : voir App\Entity\MontantFige.
 */
#[ORM\Entity(repositoryClass: TarifHistoriqueRepository::class, readOnly: true)]
#[ORM\Table(name: 'tarif_historique')]
#[ORM\Index(name: 'idx_historique_courant', columns: ['formule_id', 'palier_id', 'date_fin'])]
#[ORM\Index(name: 'idx_historique_periode', columns: ['date_debut'])]
class TarifHistorique
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Formule::class)]
    #[ORM\JoinColumn(name: 'formule_id', nullable: false, onDelete: 'CASCADE')]
    private ?Formule $formule = null;

    #[ORM\ManyToOne(targetEntity: PalierTarifaire::class)]
    #[ORM\JoinColumn(name: 'palier_id', nullable: true, onDelete: 'CASCADE')]
    private ?PalierTarifaire $palier = null;

    #[ORM\Column]
    private int $montant = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $dateDebut;

    /**
     * NULL tant que le montant est celui appliqué aujourd'hui.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $dateFin = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getFormule(): ?Formule
    {
        return $this->formule;
    }

    public function getPalier(): ?PalierTarifaire
    {
        return $this->palier;
    }

    public function getMontant(): int
    {
        return $this->montant;
    }

    public function getDateDebut(): \DateTimeImmutable
    {
        return $this->dateDebut;
    }

    public function getDateFin(): ?\DateTimeImmutable
    {
        return $this->dateFin;
    }

    public function estEnVigueur(): bool
    {
        return null === $this->dateFin;
    }

    /**
     * Libellé de la ligne : le palier concerné, ou le montant de base.
     */
    public function getCible(): string
    {
        return $this->palier?->getLibelle() ?? 'Montant de base';
    }
}
