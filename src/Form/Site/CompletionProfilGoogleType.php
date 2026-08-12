<?php

namespace App\Form\Site;

use App\Form\ProtectionAntiSpamType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Le peu que Google ne sait pas dire de vous.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  POURQUOI UNE SECONDE ÉTAPE
 *
 *  Google atteste d'une adresse e-mail et d'un état civil. Il n'atteste ni du
 *  numéro de téléphone, ni du lieu de livraison — que la fiche client exige
 *  tous les deux, parce que c'est par eux que passe une livraison.
 *
 *  Trois issues étaient possibles : inventer ces valeurs, créer un compte sans
 *  fiche, ou les demander. Les deux premières se paient plus tard — une fiche
 *  inutilisable, ou un compte qui se connecte sur un espace où il ne peut rien
 *  commander. La troisième coûte deux champs, une fois.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * Les pièges anti-robots sont greffés comme sur les autres formulaires du
 * site, bien qu'on n'atteigne celui-ci qu'avec une identité signée par Google
 * en session — un robot capable de la produire aurait franchi bien davantage
 * que deux champs cachés.
 *
 * Ils sont posés quand même, et c'est délibéré : la règle « tout formulaire de
 * src/Form/Site est protégé » vaut mieux que la même règle assortie d'une
 * exception qu'il faudrait réexaminer à chaque relecture. Elle est vérifiée
 * par tests/Form/ProtectionAntiSpamTypeTest.php, et deux champs cachés sont un
 * prix dérisoire pour qu'elle reste sans réserve.
 */
class CompletionProfilGoogleType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('telephone', TelType::class, [
                'label' => 'Téléphone',
                'help' => 'Le numéro sur lequel nous vous joignons pour vos dossiers.',
                'attr' => ['placeholder' => '+225 07 00 00 00 00', 'autocomplete' => 'tel', 'autofocus' => true],
                'constraints' => [
                    new Assert\NotBlank(message: 'Indiquez un numéro de téléphone.'),
                    // Même expression que les autres formulaires publics : un
                    // même numéro doit être accepté partout.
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
                'help' => 'Si vous commandez au nom d\'une entreprise. Sinon, laissez vide.',
                'attr' => ['maxlength' => 150, 'autocomplete' => 'organization'],
                'constraints' => [new Assert\Length(max: 150)],
            ])
        ;

        ProtectionAntiSpamType::greffer($builder);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null]);
    }
}
