<?php

namespace App\Service;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Stockage des photos des véhicules du parc.
 *
 * Seuls des formats image sont acceptés ; SVG en est volontairement absent —
 * le format peut porter du script.
 *
 * Ces photos sont, comme les autres pièces, écrites hors de public/ : elles
 * illustrent des véhicules dont l'immatriculation est visible sur le cliché,
 * et ne doivent pas être servies à un visiteur anonyme. Leur affichage passe
 * par VehiculeController, qui vérifie l'habilitation.
 *
 * La mécanique de stockage est décrite dans la classe parente.
 */
final class StockagePhotosVehicules extends StockageFichiers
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
     * Large pour une photo prise au téléphone sur le parking, mais très en
     * deçà du plafond PHP.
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
     * Contrainte de validation appliquée à une photo téléversée. Partagée par
     * tous les formulaires, pour que les règles ne divergent pas.
     */
    public static function contrainte(): Assert\Image
    {
        return new Assert\Image(
            maxSize: self::TAILLE_MAX,
            mimeTypes: array_keys(self::TYPES_AUTORISES),
            mimeTypesMessage: 'La photo doit être une image JPEG, PNG ou WebP.',
            maxSizeMessage: 'La photo ne doit pas dépasser {{ limit }} {{ suffix }}.',
            uploadErrorMessage: 'Le téléversement de la photo a échoué.',
        );
    }
}
