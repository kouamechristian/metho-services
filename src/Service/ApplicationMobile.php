<?php

namespace App\Service;

/**
 * Une application mobile publiée — ou en attente de l'être.
 *
 * L'objet existe même quand le binaire est absent : c'est ce qui permet à
 * l'écran de distinguer « pas encore publiée » d'une page vide, et d'indiquer
 * la commande qui la publierait. Une application manquante est un état normal
 * sur une installation fraîche, pas une anomalie à masquer.
 */
final readonly class ApplicationMobile
{
    public function __construct(
        /** Clé technique : `client` ou `collecteur`. */
        public string $code,
        public string $libelle,
        public string $description,
        /** Nom du fichier servi, sans le répertoire. */
        public string $fichier,
        /** Chemin public, relatif à la racine du site. */
        public string $cheminPublic,
        public bool $disponible,
        public ?string $version = null,
        public ?int $octets = null,
        /** Empreinte SHA-256, telle que l'affiche `Get-FileHash`. */
        public ?string $empreinte = null,
        public ?\DateTimeImmutable $publieLe = null,
        /** Racine de l'API compilée dans le binaire. */
        public ?string $urlApi = null,
    ) {
    }

    /**
     * Taille lisible. Rendue ici et non dans le gabarit : Twig n'a pas de
     * filtre pour cela, et chaque écran qui l'affiche referait le calcul.
     */
    public function taille(): ?string
    {
        if (null === $this->octets) {
            return null;
        }

        return sprintf('%.1f Mo', $this->octets / 1_048_576);
    }

    /**
     * Les huit premiers caractères de l'empreinte.
     *
     * Assez pour comparer d'un coup d'œil le binaire installé et celui du
     * serveur — ce que l'empreinte complète, illisible, ne permet pas.
     */
    public function empreinteCourte(): ?string
    {
        return null !== $this->empreinte ? substr($this->empreinte, 0, 8) : null;
    }

    /** Le binaire joint-il un serveur en clair ? */
    public function enClair(): bool
    {
        return null !== $this->urlApi && str_starts_with($this->urlApi, 'http://');
    }
}
