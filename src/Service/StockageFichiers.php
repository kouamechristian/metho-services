<?php

namespace App\Service;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Mécanique commune du stockage de fichiers hors de la racine web.
 *
 * Les fichiers sont écrits **hors de public/** : aucune URL ne mène
 * directement à eux, et le serveur web ne peut pas les livrer de lui-même.
 * Leur consultation passe obligatoirement par un contrôleur qui vérifie
 * l'habilitation.
 *
 * Trois précautions gouvernent l'écriture :
 *
 *  • le nom d'origine n'est jamais réutilisé — un nom aléatoire est tiré, ce
 *    qui écarte la traversée de répertoire et les extensions trompeuses ;
 *  • l'extension découle du type MIME **détecté**, jamais de celle annoncée
 *    par le navigateur ;
 *  • le type détecté est reconfronté à la liste blanche, même si le
 *    formulaire l'a déjà validé.
 *
 * Chaque usage — justificatifs de dépense, livrables de prestation — en
 * dérive une classe qui fixe son répertoire, ses types et sa taille limite.
 */
abstract class StockageFichiers
{
    private readonly Filesystem $fichiers;

    public function __construct(
        private readonly string $repertoire,
    ) {
        $this->fichiers = new Filesystem();
    }

    /**
     * Types acceptés et extension retenue pour chacun.
     *
     * @return array<string, string> type MIME => extension
     */
    abstract public static function typesAutorises(): array;

    /**
     * Taille maximale acceptée, au format attendu par les contraintes
     * Symfony (« 8M », « 32M »…).
     */
    abstract public static function tailleMax(): string;

    /**
     * Enregistre le fichier et renvoie son chemin relatif, à stocker en base.
     *
     * @throws FileException si le type n'est pas autorisé ou si l'écriture échoue
     */
    public function enregistrer(UploadedFile $fichier): string
    {
        $type = $fichier->getMimeType();
        $types = static::typesAutorises();

        if (null === $type || !isset($types[$type])) {
            throw new FileException(sprintf('Type de fichier refusé : %s.', $type ?? 'inconnu'));
        }

        // Arborescence par mois : évite un répertoire unique de plusieurs
        // milliers d'entrées au bout de quelques années.
        $sousDossier = (new \DateTimeImmutable())->format('Y/m');
        $nom = bin2hex(random_bytes(16)).'.'.$types[$type];

        $destination = $this->repertoire.'/'.$sousDossier;
        $this->fichiers->mkdir($destination);
        $fichier->move($destination, $nom);

        return $sousDossier.'/'.$nom;
    }

    /**
     * Chemin absolu d'un fichier, garanti à l'intérieur du répertoire de
     * stockage.
     *
     * Le chemin en base provient de enregistrer(), mais on le revérifie : une
     * valeur altérée ne doit jamais permettre de lire un fichier arbitraire
     * du serveur.
     */
    public function cheminAbsolu(string $cheminRelatif): ?string
    {
        $reel = realpath($this->repertoire.'/'.$cheminRelatif);
        $base = realpath($this->repertoire);

        if (false === $reel || false === $base || !is_file($reel)) {
            return null;
        }

        return str_starts_with($reel, $base.\DIRECTORY_SEPARATOR) ? $reel : null;
    }

    public function existe(?string $cheminRelatif): bool
    {
        return null !== $cheminRelatif && '' !== $cheminRelatif
            && null !== $this->cheminAbsolu($cheminRelatif);
    }

    /**
     * Type MIME réel du fichier stocké, ou null s'il ne fait pas partie des
     * types autorisés — le contenu a alors changé depuis son dépôt.
     */
    public function typeMime(string $cheminRelatif): ?string
    {
        $chemin = $this->cheminAbsolu($cheminRelatif);

        if (null === $chemin) {
            return null;
        }

        $type = mime_content_type($chemin);

        return \is_string($type) && isset(static::typesAutorises()[$type]) ? $type : null;
    }

    public function taille(string $cheminRelatif): ?int
    {
        $chemin = $this->cheminAbsolu($cheminRelatif);

        if (null === $chemin) {
            return null;
        }

        $taille = filesize($chemin);

        return false !== $taille ? $taille : null;
    }

    public function supprimer(?string $cheminRelatif): void
    {
        if (null === $cheminRelatif || '' === $cheminRelatif) {
            return;
        }

        $chemin = $this->cheminAbsolu($cheminRelatif);

        if (null !== $chemin) {
            $this->fichiers->remove($chemin);
        }
    }
}
