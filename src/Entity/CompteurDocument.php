<?php

namespace App\Entity;

use App\Enum\TypeDocument;
use App\Repository\CompteurDocumentRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Compteur d'une série de numérotation : un par type de document et par année.
 *
 * La numérotation d'une facture doit être **continue et sans trou** : c'est une
 * exigence comptable, pas une commodité. Un compteur en base, verrouillé le
 * temps de l'incrément, est le seul moyen d'y parvenir de façon fiable — un
 * `MAX(numero) + 1` calculé à la volée attribuerait le même numéro à deux
 * factures émises simultanément, et l'identifiant auto-incrémenté de la table
 * laisserait des trous à chaque transaction annulée.
 *
 * Le verrou est posé par NumeroteurDocuments (voir cette classe) : ce n'est pas
 * l'entité qui protège la série, c'est la transaction qui l'entoure.
 */
#[ORM\Entity(repositoryClass: CompteurDocumentRepository::class)]
#[ORM\Table(name: 'compteur_document')]
#[ORM\UniqueConstraint(name: 'uniq_compteur_serie', columns: ['type', 'annee'])]
class CompteurDocument
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20, enumType: TypeDocument::class)]
    private TypeDocument $type;

    #[ORM\Column]
    private int $annee;

    /**
     * Dernier numéro attribué dans la série. Zéro tant qu'aucun document n'a
     * été émis cette année-là.
     */
    #[ORM\Column]
    private int $dernierNumero = 0;

    public function __construct(TypeDocument $type, int $annee)
    {
        $this->type = $type;
        $this->annee = $annee;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getType(): TypeDocument
    {
        return $this->type;
    }

    public function getAnnee(): int
    {
        return $this->annee;
    }

    public function getDernierNumero(): int
    {
        return $this->dernierNumero;
    }

    /**
     * Réserve le numéro suivant. À n'appeler qu'à l'intérieur d'une
     * transaction ayant verrouillé la ligne.
     */
    public function suivant(): int
    {
        return ++$this->dernierNumero;
    }

    public function __toString(): string
    {
        return sprintf('%s %d — %d attribué(s)', $this->type->libelle(), $this->annee, $this->dernierNumero);
    }
}
