<?php

namespace App\Form;

use App\Entity\Formule;
use App\Enum\Pole;
use App\Enum\TypeTarif;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class FormuleType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('libelle', TextType::class, [
                'label' => 'Libellé',
                'attr' => ['placeholder' => 'Ex. : Reportage audiovisuel'],
            ])
            ->add('pole', EnumType::class, [
                'class' => Pole::class,
                'label' => 'Pôle concerné',
                'choice_label' => static fn (Pole $pole): string => $pole->libelle(),
            ])
            ->add('typeTarif', EnumType::class, [
                'class' => TypeTarif::class,
                'label' => 'Type de tarif',
                'choice_label' => static fn (TypeTarif $type): string => $type->libelle(),
                'help' => 'Les types « Par durée » et « Par option » acceptent des paliers.',
            ])
            ->add('montant', IntegerType::class, [
                'label' => 'Montant de base (FCFA)',
                'help' => 'Montant appliqué lorsqu\'aucun palier ne correspond.',
                'attr' => ['min' => 0, 'step' => 1],
            ])
            ->add('description', TextareaType::class, [
                'label' => 'Description',
                'required' => false,
                'attr' => ['rows' => 3],
            ])
            ->add('actif', CheckboxType::class, [
                'label' => 'Formule active',
                'required' => false,
                'help' => 'Une formule inactive ne peut plus être appliquée à une nouvelle commande.',
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Formule::class,
        ]);
    }
}
