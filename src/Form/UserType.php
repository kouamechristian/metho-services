<?php

namespace App\Form;

use App\Entity\User;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Compte du personnel : identité, rôles et mot de passe.
 *
 * Le mot de passe n'est pas mappé : il est hashé par le contrôleur, et le
 * champ reste vide à la modification — laisser un mot de passe préchargé dans
 * un formulaire, même masqué, revient à l'exposer au gestionnaire de mots de
 * passe du navigateur et à qui regarde la source.
 *
 * L'état actif ne se règle pas ici : il relève d'un geste explicite
 * (USER_TOGGLE_ACTIVE), avec sa confirmation.
 */
class UserType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('email', EmailType::class, [
                'label' => 'Adresse e-mail',
                'help' => 'Sert d\'identifiant de connexion.',
            ])
            ->add('prenom', TextType::class, ['label' => 'Prénom'])
            ->add('nom', TextType::class, ['label' => 'Nom'])
            ->add('telephone', TelType::class, [
                'label' => 'Téléphone',
                'required' => false,
            ])
            ->add('roles', ChoiceType::class, [
                'label' => 'Rôles',
                'multiple' => true,
                'expanded' => true,
                'choices' => array_flip(User::ROLES),
                'help' => 'Les habilitations en découlent : voir docs/permissions.md.',
            ])
            ->add('motDePasse', PasswordType::class, [
                'label' => $options['nouveau'] ? 'Mot de passe' : 'Nouveau mot de passe',
                'mapped' => false,
                'required' => $options['nouveau'],
                'help' => $options['nouveau']
                    ? '10 caractères au minimum.'
                    : 'Laisser vide pour conserver le mot de passe actuel.',
                'constraints' => $options['nouveau']
                    ? [
                        new Assert\NotBlank(message: 'Le mot de passe est obligatoire.'),
                        new Assert\Length(min: 10, minMessage: 'Le mot de passe doit comporter au moins {{ limit }} caractères.'),
                    ]
                    : [new Assert\Length(min: 10, minMessage: 'Le mot de passe doit comporter au moins {{ limit }} caractères.')],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setDefaults(['data_class' => User::class, 'nouveau' => false])
            ->setAllowedTypes('nouveau', 'bool')
        ;
    }
}
