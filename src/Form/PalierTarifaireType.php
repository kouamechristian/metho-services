<?php

namespace App\Form;

use App\Entity\PalierTarifaire;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class PalierTarifaireType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $unite = $options['unite_bornes'];
        $aide = null !== $unite
            ? sprintf('Exprimée en %s. Laisser vide pour un palier choisi manuellement.', $unite)
            : 'Laisser vide pour un palier choisi manuellement.';

        $builder
            ->add('libelle', TextType::class, [
                'label' => 'Libellé',
                'attr' => ['placeholder' => 'Ex. : 1 min 30'],
            ])
            ->add('montant', IntegerType::class, [
                'label' => 'Montant (FCFA)',
                'help' => 'Prime sur le montant de base de la formule.',
                'attr' => ['min' => 0, 'step' => 1],
            ])
            ->add('valeurMin', IntegerType::class, [
                'label' => 'Borne inférieure',
                'required' => false,
                'help' => $aide,
                'attr' => ['min' => 0],
            ])
            ->add('valeurMax', IntegerType::class, [
                'label' => 'Borne supérieure',
                'required' => false,
                'attr' => ['min' => 0],
            ])
            ->add('position', IntegerType::class, [
                'label' => 'Ordre d\'affichage',
                'attr' => ['min' => 0],
            ])
            ->add('actif', CheckboxType::class, [
                'label' => 'Palier actif',
                'required' => false,
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setDefaults([
                'data_class' => PalierTarifaire::class,
                'unite_bornes' => null,
            ])
            ->setAllowedTypes('unite_bornes', ['null', 'string'])
        ;
    }
}
