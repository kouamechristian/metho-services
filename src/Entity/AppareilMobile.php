<?php

namespace App\Entity;

use App\Repository\AppareilMobileRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Un appareil sur lequel un compte a ouvert l'application mobile.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  POURQUOI UNE TABLE, ET NON UN CHAMP SUR L'UTILISATEUR
 *
 *  Un compte s'ouvre sur plusieurs appareils — le téléphone personnel et
 *  celui de service, ou l'ancien et le nouveau. Un champ unique effacerait le
 *  précédent à chaque connexion, et l'utilisateur ne recevrait plus rien sur
 *  l'appareil qu'il n'utilise pas ce jour-là.
 *
 *  L'inverse compte aussi : un même téléphone peut changer de main. C'est
 *  pourquoi le jeton est **unique en base** — l'enregistrer pour un nouveau
 *  compte le retire au précédent, plutôt que d'envoyer les notifications de
 *  l'un sur l'écran de l'autre.
 * ─────────────────────────────────────────────────────────────────────────
 */
#[ORM\Entity(repositoryClass: AppareilMobileRepository::class)]
#[ORM\Table(name: 'appareil_mobile')]
#[ORM\UniqueConstraint(name: 'uniq_appareil_jeton', columns: ['jeton'])]
#[ORM\Index(name: 'idx_appareil_utilisateur', columns: ['user_id'])]
class AppareilMobile
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'appareils')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?User $user = null;

    /**
     * Jeton d'inscription délivré par Firebase.
     *
     * Long — plus de 150 caractères — et **tournant** : Firebase le renouvelle
     * sans prévenir. L'application doit réenregistrer le nouveau, et c'est la
     * contrainte d'unicité qui empêche les doublons de s'accumuler.
     */
    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: 'Le jeton de l\'appareil est obligatoire.')]
    #[Assert\Length(max: 255)]
    private ?string $jeton = null;

    #[ORM\Column(length: 20)]
    #[Assert\Choice(choices: ['android', 'ios'], message: 'Plateforme inconnue.')]
    private string $plateforme = 'android';

    /**
     * Modèle de l'appareil, tel que le système le rapporte.
     *
     * Sert à l'utilisateur, pas à la technique : sur une liste d'appareils
     * connectés, « Tecno Spark 10 » se reconnaît, un jeton non.
     */
    #[ORM\Column(length: 100, nullable: true)]
    #[Assert\Length(max: 100)]
    private ?string $modele = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $dateEnregistrement;

    /**
     * Dernier signe de vie.
     *
     * Un appareil silencieux depuis des mois a probablement été remplacé ; la
     * purge s'appuie sur cette date (voir App\Command\PurgerAppareilsCommand).
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $dateDerniereActivite;

    public function __construct(?User $user = null, ?string $jeton = null)
    {
        $this->user = $user;
        $this->jeton = $jeton;
        $this->dateEnregistrement = new \DateTimeImmutable();
        $this->dateDerniereActivite = $this->dateEnregistrement;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    /**
     * Rattache l'appareil à un autre compte.
     *
     * C'est ce qui se passe quand un téléphone change de main : le jeton reste
     * le même, le propriétaire change. L'ancien cesse aussitôt de recevoir.
     */
    public function setUser(?User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getJeton(): ?string
    {
        return $this->jeton;
    }

    public function setJeton(string $jeton): static
    {
        $this->jeton = $jeton;

        return $this;
    }

    public function getPlateforme(): string
    {
        return $this->plateforme;
    }

    public function setPlateforme(string $plateforme): static
    {
        $this->plateforme = $plateforme;

        return $this;
    }

    public function getModele(): ?string
    {
        return $this->modele;
    }

    public function setModele(?string $modele): static
    {
        $this->modele = $modele;

        return $this;
    }

    public function getDateEnregistrement(): \DateTimeImmutable
    {
        return $this->dateEnregistrement;
    }

    public function getDateDerniereActivite(): \DateTimeImmutable
    {
        return $this->dateDerniereActivite;
    }

    public function marquerActif(): static
    {
        $this->dateDerniereActivite = new \DateTimeImmutable();

        return $this;
    }

    /**
     * Silencieux depuis plus longtemps que la durée donnée ?
     */
    public function estDormant(\DateInterval $depuis): bool
    {
        return $this->dateDerniereActivite < (new \DateTimeImmutable())->sub($depuis);
    }

    public function __toString(): string
    {
        return $this->modele ?? sprintf('Appareil %s', $this->plateforme);
    }
}
