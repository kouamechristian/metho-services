<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Montant figé au moment où il est appliqué à une commande.
 *
 * C'est la pièce qui garantit qu'une commande déjà passée conserve son
 * montant d'origine : la valeur est **recopiée** dans la commande, elle n'est
 * pas relue depuis la formule. Modifier la formule ensuite — ou même la
 * désactiver — reste sans effet sur les commandes existantes.
 *
 * Le libellé est également recopié : une facture réémise deux ans plus tard
 * doit rester lisible même si la formule a changé de nom entre-temps.
 *
 * Objet-valeur destiné à être embarqué par la future entité Commande :
 *
 *   #[ORM\Embedded(class: MontantFige::class, columnPrefix: 'tarif_')]
 *   private MontantFige $tarif;
 *
 * Il se construit exclusivement via App\Service\Tarificateur::figer().
 */
#[ORM\Embeddable]
class MontantFige
{
    #[ORM\Column]
    private int $montant = 0;

    /**
     * Libellé de la formule, et du palier le cas échéant, au moment de
     * l'application.
     */
    #[ORM\Column(length: 255)]
    private string $libelle = '';

    /**
     * Références indicatives, conservées pour le rapprochement statistique.
     * Volontairement de simples entiers et non des relations : la commande ne
     * doit pas dépendre de l'existence future de la formule.
     */
    #[ORM\Column(nullable: true)]
    private ?int $formuleId = null;

    #[ORM\Column(nullable: true)]
    private ?int $palierId = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $dateApplication;

    public function __construct(
        int $montant = 0,
        string $libelle = '',
        ?int $formuleId = null,
        ?int $palierId = null,
        ?\DateTimeImmutable $dateApplication = null,
    ) {
        $this->montant = $montant;
        $this->libelle = $libelle;
        $this->formuleId = $formuleId;
        $this->palierId = $palierId;
        $this->dateApplication = $dateApplication ?? new \DateTimeImmutable();
    }

    public function getMontant(): int
    {
        return $this->montant;
    }

    public function getLibelle(): string
    {
        return $this->libelle;
    }

    public function getFormuleId(): ?int
    {
        return $this->formuleId;
    }

    public function getPalierId(): ?int
    {
        return $this->palierId;
    }

    public function getDateApplication(): \DateTimeImmutable
    {
        return $this->dateApplication;
    }

    public function __toString(): string
    {
        return sprintf('%s — %d FCFA', $this->libelle, $this->montant);
    }
}
