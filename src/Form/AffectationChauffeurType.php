<?php

namespace App\Form;

use App\Entity\Agent;
use App\Entity\Reservation;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Affectation ou remplacement du chauffeur d'une réservation — le cas
 * courant : la demande est prise sans savoir encore qui conduira.
 *
 * La liste n'est pas construite ici par une requête : elle est **fournie** par
 * le contrôleur, qui la tient de VerificateurDisponibilite. Seuls les
 * chauffeurs réellement libres sur la période de la location sont donc
 * proposés — plutôt qu'une liste dont la moitié serait refusée à
 * l'enregistrement. Le contrôle est refait à la soumission : la liste affichée
 * a pu vieillir.
 */
class AffectationChauffeurType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('chauffeur', ChoiceType::class, [
            'label' => 'Chauffeur',
            'placeholder' => '— Choisir un chauffeur —',
            'choices' => $options['chauffeurs'],
            'choice_label' => static fn (Agent $a): string => $a->getNomComplet(),
            'choice_value' => static fn (?Agent $a): string => (string) $a?->getId(),
            'constraints' => [
                new Assert\NotNull(message: 'Un chauffeur doit être choisi.'),
            ],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setDefaults([
                'data_class' => Reservation::class,
                'chauffeurs' => [],
            ])
            ->setAllowedTypes('chauffeurs', 'array')
        ;
    }
}
