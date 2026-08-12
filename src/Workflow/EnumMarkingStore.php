<?php

namespace App\Workflow;

use Symfony\Component\Workflow\Exception\LogicException;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\MarkingStore\MarkingStoreInterface;

/**
 * Fait le pont entre les places d'une machine à états, qui sont des chaînes,
 * et un statut porté par une énumération PHP.
 *
 * Le MethodMarkingStore fourni par Symfony 6.4 ne sait pas convertir une
 * énumération : il applique `(string) $marking` en lecture et transmet une
 * chaîne au mutateur en écriture. Ce store fait la conversion dans les deux
 * sens, ce qui permet de conserver un statut typé sur les entités.
 *
 * Une instance est déclarée par machine à états dans config/services.yaml,
 * avec l'énumération correspondante.
 */
final class EnumMarkingStore implements MarkingStoreInterface
{
    /**
     * @param class-string<\BackedEnum> $enumeration Énumération des statuts
     * @param string                    $propriete   Nom de la propriété, pour les accesseurs
     */
    public function __construct(
        private readonly string $enumeration,
        private readonly string $propriete = 'statut',
    ) {
    }

    public function getMarking(object $subject): Marking
    {
        $statut = $this->lire($subject);

        if (!$statut instanceof $this->enumeration) {
            throw new LogicException(sprintf(
                'Le statut de %s devrait être une instance de %s, %s obtenu.',
                get_debug_type($subject),
                $this->enumeration,
                get_debug_type($statut),
            ));
        }

        return new Marking([$statut->value => 1]);
    }

    public function setMarking(object $subject, Marking $marking, array $context = []): void
    {
        $place = array_key_first($marking->getPlaces());

        if (null === $place) {
            throw new LogicException('Le workflow n\'a produit aucune place.');
        }

        // from() plutôt que tryFrom() : une place inconnue de l'énumération
        // signale une configuration incohérente, qui doit se voir.
        $subject->{'set'.ucfirst($this->propriete)}(($this->enumeration)::from($place));
    }

    private function lire(object $subject): mixed
    {
        $accesseur = 'get'.ucfirst($this->propriete);

        if (!method_exists($subject, $accesseur)) {
            throw new LogicException(sprintf(
                '%s ne possède pas de méthode %s().',
                get_debug_type($subject),
                $accesseur,
            ));
        }

        return $subject->{$accesseur}();
    }
}
