<?php

namespace App\Form\EspaceClient;

use App\Service\InscriptionClient;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Définition ou changement du mot de passe, depuis l'espace client.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  POURQUOI CE DOSSIER, ET NON App\Form\Site
 *
 *  Les types de App\Form\Site sont, par construction, ceux qu'un visiteur
 *  **anonyme** peut soumettre : ils portent tous les pièges anti-robots, et
 *  tests/Form/ProtectionAntiSpamTypeTest.php le vérifie sans exception.
 *
 *  Celui-ci ne l'est pas : on ne l'atteint qu'avec une session cliente
 *  ouverte. L'y ranger aurait obligé soit à greffer des pièges inutiles —
 *  dont le délai de péremption de deux heures refuserait un changement de
 *  mot de passe amorcé sur un onglet resté ouvert —, soit à trouer la règle
 *  d'une exception à réexaminer à chaque relecture.
 *
 *  Un dossier distinct dit ce que le chemin garantit, et laisse l'invariant
 *  de App\Form\Site sans réserve.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  UN FORMULAIRE, DEUX SITUATIONS
 *
 *  Un compte créé par Google n'a **pas** de mot de passe : il n'y en a aucun
 *  à confirmer, et exiger « votre mot de passe actuel » de quelqu'un qui n'en
 *  a jamais eu serait une impasse. Le champ disparaît alors, ce que commande
 *  l'option `mot_de_passe_existant`.
 *
 *  Pour tous les autres, il est obligatoire. Ce n'est pas une formalité : une
 *  session ouverte laissée sur un téléphone posé sur une table suffirait, sans
 *  lui, à changer le mot de passe et à confisquer le compte. Le connaître est
 *  la seule chose qui distingue le titulaire de qui passait par là.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * Le seuil de longueur vient d'InscriptionClient : il n'existe qu'un seuil
 * dans l'application, et le redéclarer ici le ferait diverger le jour où il
 * changerait.
 */
class MotDePasseType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if (true === $options['mot_de_passe_existant']) {
            $builder->add('actuel', PasswordType::class, [
                'label' => 'Mot de passe actuel',
                'mapped' => false,
                'attr' => ['autocomplete' => 'current-password'],
                'constraints' => [
                    new Assert\NotBlank(message: 'Indiquez votre mot de passe actuel.'),
                ],
            ]);
        }

        $builder->add('nouveau', RepeatedType::class, [
            'type' => PasswordType::class,
            'invalid_message' => 'Les deux mots de passe ne correspondent pas.',
            'first_options' => [
                'label' => true === $options['mot_de_passe_existant']
                    ? 'Nouveau mot de passe'
                    : 'Mot de passe',
                'help' => sprintf(
                    '%d caractères au minimum.',
                    InscriptionClient::LONGUEUR_MINIMALE_MOT_DE_PASSE,
                ),
                'attr' => ['autocomplete' => 'new-password'],
            ],
            'second_options' => [
                'label' => 'Confirmez le mot de passe',
                'attr' => ['autocomplete' => 'new-password'],
            ],
            'constraints' => [
                new Assert\NotBlank(message: 'Choisissez un mot de passe.'),
                new Assert\Length(
                    min: InscriptionClient::LONGUEUR_MINIMALE_MOT_DE_PASSE,
                    minMessage: 'Le mot de passe doit comporter au moins {{ limit }} caractères.',
                    max: 4096,
                ),
            ],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setDefaults(['data_class' => null, 'mot_de_passe_existant' => true])
            ->setAllowedTypes('mot_de_passe_existant', 'bool')
        ;
    }
}
