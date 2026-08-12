<?php

namespace App\Form\Site;

use App\Form\ProtectionAntiSpamType;
use App\Service\InscriptionClient;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Création d'un compte client depuis le site public.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  LES MÊMES CHAMPS QUE L'INSCRIPTION DE L'API, ET RIEN DE PLUS
 *
 *  Ce formulaire ne fait que traduire en HTML la charge utile attendue par
 *  App\Service\InscriptionClient : ses noms de champs sont exactement les
 *  clés que le service lit. Un champ ajouté ici sans l'être là-bas serait
 *  saisi par le visiteur puis ignoré en silence.
 *
 *  Aucun champ de rôle, évidemment : l'inscription n'accorde que
 *  ROLE_CLIENT, et c'est le service qui le décide — pas la requête.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * La validation est volontairement dédoublée : les contraintes portées ici
 * donnent au visiteur un message par champ, sous le champ fautif, sans
 * aller-retour inutile ; celles de User et de Client, que le service fait
 * jouer, restent le dernier mot et valent pour toutes les portes d'entrée.
 */
class InscriptionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('prenom', TextType::class, [
                'label' => 'Prénom',
                'attr' => ['maxlength' => 100, 'autocomplete' => 'given-name'],
                'constraints' => [
                    new Assert\NotBlank(message: 'Indiquez votre prénom.'),
                    new Assert\Length(max: 100),
                ],
            ])
            ->add('nom', TextType::class, [
                'label' => 'Nom',
                'attr' => ['maxlength' => 100, 'autocomplete' => 'family-name'],
                'constraints' => [
                    new Assert\NotBlank(message: 'Indiquez votre nom.'),
                    new Assert\Length(max: 100),
                ],
            ])
            ->add('email', EmailType::class, [
                'label' => 'Adresse e-mail',
                'help' => 'C\'est elle qui vous servira à vous connecter.',
                'attr' => ['maxlength' => 180, 'autocomplete' => 'email'],
                'constraints' => [
                    new Assert\NotBlank(message: 'Indiquez une adresse e-mail.'),
                    new Assert\Email(message: 'Cette adresse e-mail n\'est pas valide.'),
                    new Assert\Length(max: 180),
                ],
            ])
            ->add('telephone', TelType::class, [
                'label' => 'Téléphone',
                'help' => 'Le numéro sur lequel nous vous joignons pour vos dossiers.',
                'attr' => ['placeholder' => '+225 07 00 00 00 00', 'autocomplete' => 'tel'],
                'constraints' => [
                    new Assert\NotBlank(message: 'Indiquez un numéro de téléphone.'),
                    // Même expression que les formulaires de demande : un même
                    // numéro doit être accepté ici et là.
                    new Assert\Regex(
                        pattern: '/^[0-9 +().-]{8,20}$/',
                        message: 'Ce numéro de téléphone ne paraît pas valide.',
                    ),
                ],
            ])
            ->add('lieuHabitation', TextType::class, [
                'label' => 'Lieu d\'habitation',
                'help' => 'Il tient lieu d\'adresse de livraison par défaut.',
                'attr' => ['placeholder' => 'Ex. : Cocody Angré, Abidjan', 'maxlength' => 255],
                'constraints' => [
                    new Assert\NotBlank(message: 'Indiquez votre lieu d\'habitation.'),
                    new Assert\Length(max: 255),
                ],
            ])
            ->add('nomClient', TextType::class, [
                'label' => 'Raison sociale',
                'required' => false,
                'help' => 'Si vous commandez au nom d\'une entreprise. Sinon, laissez vide : '
                    .'votre nom sera utilisé.',
                'attr' => ['maxlength' => 150, 'autocomplete' => 'organization'],
                'constraints' => [new Assert\Length(max: 150)],
            ])
            // Saisie en deux fois : une faute de frappe sur un mot de passe
            // qu'on ne relit pas enferme dehors quelqu'un qui vient à peine
            // d'entrer, et il n'existe pas encore de réinitialisation.
            ->add('motDePasse', RepeatedType::class, [
                'type' => PasswordType::class,
                'invalid_message' => 'Les deux mots de passe ne correspondent pas.',
                'first_options' => [
                    'label' => 'Mot de passe',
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
                    // Le seuil vient du service, qui le fait respecter quelle
                    // que soit la porte d'entrée : le redéclarer ici le ferait
                    // diverger le jour où il changerait.
                    new Assert\Length(
                        min: InscriptionClient::LONGUEUR_MINIMALE_MOT_DE_PASSE,
                        minMessage: 'Le mot de passe doit comporter au moins {{ limit }} caractères.',
                        max: 4096,
                    ),
                ],
            ])
        ;

        ProtectionAntiSpamType::greffer($builder);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null]);
    }
}
