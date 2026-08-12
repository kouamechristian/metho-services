<?php

namespace App\Form;

use App\Entity\Client;
use App\Entity\ClientTelephone;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Fiche client : identité, coordonnées et numéros de téléphone.
 *
 * Le compte de connexion n'est pas éditable ici. Rattacher une fiche à un
 * compte se fait à l'inscription, depuis l'API : le faire à la main
 * exposerait à relier un dossier au mauvais compte, et donc à ouvrir
 * l'historique d'un client à un autre.
 */
class ClientType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('nom', TextType::class, [
                'label' => 'Nom ou raison sociale',
                'attr' => ['placeholder' => 'Ex. : Kouassi SARL', 'maxlength' => 150],
            ])
            ->add('email', EmailType::class, [
                'label' => 'Adresse e-mail',
                'required' => false,
                'help' => 'Sert à l\'envoi des devis et factures.',
            ])
            ->add('lieuHabitation', TextType::class, [
                'label' => 'Lieu d\'habitation / de livraison',
                'help' => 'Adresse où le collecteur livre les courses.',
                'attr' => ['placeholder' => 'Ex. : Cocody Angré, Abidjan'],
            ])
            ->add('telephones', CollectionType::class, [
                'label' => 'Numéros de téléphone',
                'entry_type' => ClientTelephoneType::class,
                'entry_options' => ['label' => false],
                'allow_add' => true,
                'allow_delete' => true,
                'by_reference' => false,
                'help' => 'Au moins un numéro est obligatoire : c\'est par là que passe la livraison.',
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => Client::class]);
    }
}
