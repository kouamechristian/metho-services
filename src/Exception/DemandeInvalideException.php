<?php

namespace App\Exception;

use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * Une demande a été refusée par les contraintes de l'entité.
 *
 * App\Service\DepotDemandes valide **avant** d'écrire : aucun dossier
 * incomplet ne parvient jamais en base, quelle que soit la porte d'entrée.
 * Les contrôleurs qui savent en tirer parti — l'API, qui rend le détail champ
 * par champ — attrapent cette exception ; les formulaires du site, eux, ont
 * déjà arrêté ces cas plus tôt et ne la voient qu'en dernier recours.
 *
 * La liste des violations est transportée telle quelle : c'est elle qui porte
 * le chemin de propriété, seul moyen pour une application mobile de surligner
 * le bon champ.
 */
final class DemandeInvalideException extends \RuntimeException
{
    public function __construct(
        private readonly ConstraintViolationListInterface $violations,
        string $message = 'Les données transmises ont été refusées.',
    ) {
        parent::__construct($message);
    }

    public function violations(): ConstraintViolationListInterface
    {
        return $this->violations;
    }
}
