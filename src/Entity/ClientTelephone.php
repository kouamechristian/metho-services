<?php

namespace App\Entity;

use App\Repository\ClientTelephoneRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Numéro de téléphone d'un client.
 *
 * Les numéros sont normalisés dans leur propre table plutôt que stockés en
 * JSON : c'est le principal canal de contact de l'agence, il doit rester
 * indexable — retrouver un client à partir du numéro qui appelle est une
 * recherche courante.
 */
#[ORM\Entity(repositoryClass: ClientTelephoneRepository::class)]
#[ORM\Table(name: 'client_telephone')]
#[ORM\Index(name: 'idx_telephone_numero', columns: ['numero'])]
class ClientTelephone
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Client::class, inversedBy: 'telephones')]
    #[ORM\JoinColumn(name: 'client_id', nullable: false, onDelete: 'CASCADE')]
    private ?Client $client = null;

    #[ORM\Column(length: 20)]
    #[Assert\NotBlank(message: 'Le numéro de téléphone est obligatoire.')]
    #[Assert\Length(max: 20)]
    private ?string $numero = null;

    /**
     * Nature du numéro : « Mobile », « WhatsApp », « Domicile », « Bureau »…
     */
    #[ORM\Column(length: 50, nullable: true)]
    #[Assert\Length(max: 50)]
    private ?string $libelle = null;

    #[ORM\Column]
    private bool $principal = false;

    public function __construct(?string $numero = null, ?string $libelle = null, bool $principal = false)
    {
        $this->numero = $numero;
        $this->libelle = $libelle;
        $this->principal = $principal;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getClient(): ?Client
    {
        return $this->client;
    }

    public function setClient(?Client $client): static
    {
        $this->client = $client;

        return $this;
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

    public function getLibelle(): ?string
    {
        return $this->libelle;
    }

    public function setLibelle(?string $libelle): static
    {
        $this->libelle = $libelle;

        return $this;
    }

    public function isPrincipal(): bool
    {
        return $this->principal;
    }

    public function setPrincipal(bool $principal): static
    {
        $this->principal = $principal;

        return $this;
    }

    public function __toString(): string
    {
        return null !== $this->libelle
            ? sprintf('%s (%s)', $this->numero, $this->libelle)
            : (string) $this->numero;
    }
}
