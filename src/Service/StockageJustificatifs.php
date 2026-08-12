<?php

namespace App\Service;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Stockage des photos de reçus rattachées aux dépenses Marché.
 *
 * Un justificatif est toujours une photographie : seuls des formats image
 * sont acceptés. SVG en est volontairement absent — le format peut porter du
 * script.
 *
 * La mécanique de stockage est décrite dans la classe parente.
 */
final class StockageJustificatifs extends StockageFichiers
{
    /**
     * @var array<string, string>
     */
    public const TYPES_AUTORISES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /**
     * Large pour une photo de téléphone, mais très en deçà du plafond PHP.
     */
    public const TAILLE_MAX = '8M';

    public static function typesAutorises(): array
    {
        return self::TYPES_AUTORISES;
    }

    public static function tailleMax(): string
    {
        return self::TAILLE_MAX;
    }

    /**
     * Contrainte de validation appliquée à un justificatif téléversé.
     * Partagée par tous les formulaires, pour que les règles ne divergent pas.
     */
    public static function contrainte(): Assert\Image
    {
        return new Assert\Image(
            maxSize: self::TAILLE_MAX,
            mimeTypes: array_keys(self::TYPES_AUTORISES),
            mimeTypesMessage: 'Le justificatif doit être une image JPEG, PNG ou WebP.',
            maxSizeMessage: 'Le justificatif ne doit pas dépasser {{ limit }} {{ suffix }}.',
            uploadErrorMessage: 'Le téléversement du justificatif a échoué.',
        );
    }
}
