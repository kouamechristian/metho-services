<?php

namespace App\Form;

use App\Entity\ClientTelephone;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Un numéro de téléphone d'un client, dans la collection de sa fiche.
 */
class ClientTelephoneType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('numero', TelType::class, [
                'label' => 'Numéro',
                'attr' => ['placeholder' => '+225 07 00 00 00 00'],
            ])
            ->add('libelle', TextType::class, [
                'label' => 'Libellé',
                'required' => false,
                'attr' => ['placeholder' => 'Ex. : WhatsApp, bureau'],
            ])
            ->add('principal', CheckboxType::class, [
                'label' => 'Numéro principal',
                'required' => false,
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => ClientTelephone::class]);
    }
}
