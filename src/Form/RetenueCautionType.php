<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Retenue de tout ou partie d'une caution : somme conservée et motif.
 *
 * Non mappé sur l'entité : la caution est un objet-valeur immuable, que
 * Reservation::retenirCaution() reconstruit. Le motif est obligatoire — une
 * somme conservée doit toujours pouvoir être justifiée au client.
 */
class RetenueCautionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('montantRetenu', IntegerType::class, [
                'label' => 'Somme retenue (FCFA)',
                'help' => sprintf(
                    'Au plus %s FCFA. Le solde est restitué au client.',
                    number_format($options['caution'], 0, ',', ' '),
                ),
                'attr' => ['min' => 1, 'max' => $options['caution'], 'step' => 1],
                'constraints' => [
                    new Assert\NotNull(message: 'La somme retenue est obligatoire.'),
                    new Assert\Positive(message: 'Une retenue porte sur une somme supérieure à zéro.'),
                    new Assert\LessThanOrEqual(
                        value: $options['caution'],
                        message: 'La somme retenue ne peut pas dépasser la caution consignée ({{ compared_value }} FCFA).',
                    ),
                ],
            ])
            ->add('motif', TextType::class, [
                'label' => 'Motif de la retenue',
                'attr' => ['placeholder' => 'Ex. : pare-chocs arrière endommagé', 'maxlength' => 255],
                'constraints' => [
                    new Assert\NotBlank(message: 'Le motif de la retenue est obligatoire.'),
                    new Assert\Length(max: 255),
                ],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setDefaults([
                'data_class' => null,
                'caution' => 0,
            ])
            ->setAllowedTypes('caution', 'int')
        ;
    }
}
