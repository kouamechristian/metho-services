<?php

namespace App\Service;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Stockage des fichiers remis aux clients au titre d'une prestation :
 * montages, maquettes, dossiers de presse, planches photo.
 *
 * Le catalogue de formats est plus large que celui des justificatifs — un
 * livrable n'est pas forcément une image — mais reste une liste blanche : ni
 * exécutable, ni document bureautique à macros, ni SVG.
 *
 * La mécanique de stockage est décrite dans la classe parente.
 */
final class StockageLivrables extends StockageFichiers
{
    /**
     * @var array<string, string>
     */
    public const TYPES_AUTORISES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
        'video/mp4' => 'mp4',
        'audio/mpeg' => 'mp3',
        'application/zip' => 'zip',
    ];

    /**
     * Plafond volontairement en deçà de post_max_size, qui doit aussi
     * absorber le reste du formulaire. Au-delà — rushes vidéo, séries RAW —,
     * la remise se fait hors application.
     */
    public const TAILLE_MAX = '32M';

    public static function typesAutorises(): array
    {
        return self::TYPES_AUTORISES;
    }

    public static function tailleMax(): string
    {
        return self::TAILLE_MAX;
    }

    public static function contrainte(): Assert\File
    {
        return new Assert\File(
            maxSize: self::TAILLE_MAX,
            mimeTypes: array_keys(self::TYPES_AUTORISES),
            mimeTypesMessage: 'Format refusé. Formats acceptés : image, PDF, MP4, MP3 ou ZIP.',
            maxSizeMessage: 'Le livrable ne doit pas dépasser {{ limit }} {{ suffix }}.',
            uploadErrorMessage: 'Le téléversement du livrable a échoué.',
        );
    }
}
