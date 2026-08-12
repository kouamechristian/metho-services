<?php

namespace App\Form\Site;

use App\Entity\Formule;
use App\Enum\Pole;
use App\Enum\TypePrestation;
use App\Form\ProtectionAntiSpamType;
use App\Repository\FormuleRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Demande de prestation — un devis, pas une commande.
 *
 * Le dossier créé naît au statut DEVIS : chiffré immédiatement, il n'engage
 * l'agence qu'après confirmation. Le visiteur voit donc son prix tout de
 * suite sans que personne ne se soit engagé.
 */
class DemandePrestationType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('nom', TextType::class, [
                'label' => 'Votre nom',
                'attr' => ['placeholder' => 'Nom et prénom, ou raison sociale', 'maxlength' => 150],
                'constraints' => [
                    new Assert\NotBlank(message: 'Indiquez votre nom.'),
                    new Assert\Length(min: 2, max: 150, minMessage: 'Ce nom est trop court.'),
                ],
            ])
            ->add('telephone', TelType::class, [
                'label' => 'Téléphone',
                'attr' => ['placeholder' => '+225 07 00 00 00 00'],
                'constraints' => [
                    new Assert\NotBlank(message: 'Indiquez un numéro de téléphone.'),
                    new Assert\Regex(
                        pattern: '/^[0-9 +().-]{8,20}$/',
                        message: 'Ce numéro de téléphone ne paraît pas valide.',
                    ),
                ],
            ])
            ->add('email', EmailType::class, [
                'label' => 'Adresse e-mail',
                'required' => false,
                'help' => 'Facultative. Elle sert à vous envoyer le devis.',
                'constraints' => [new Assert\Email(message: 'Cette adresse e-mail n\'est pas valide.')],
            ])
            ->add('type', EnumType::class, [
                'class' => TypePrestation::class,
                'label' => 'Nature de la prestation',
                'placeholder' => '— Choisir —',
                'choice_label' => static fn (TypePrestation $t): string => $t->libelle(),
                'constraints' => [new Assert\NotNull(message: 'Choisissez la nature de la prestation.')],
            ])
            ->add('formule', EntityType::class, [
                'class' => Formule::class,
                'label' => 'Formule',
                'placeholder' => '— Choisir une formule —',
                'help' => 'Le tarif est figé au devis : une évolution ultérieure du catalogue restera sans effet.',
                'choice_label' => static fn (Formule $f): string => sprintf(
                    '%s — à partir de %s FCFA',
                    $f->getLibelle(),
                    number_format((int) $f->getMontant(), 0, ',', ' '),
                ),
                'query_builder' => static fn (FormuleRepository $r) => $r->createQueryBuilder('f')
                    ->where('f.actif = true')
                    ->andWhere('f.pole = :pole')
                    ->setParameter('pole', Pole::PRESTATION)
                    ->orderBy('f.libelle', 'ASC'),
                'constraints' => [new Assert\NotNull(message: 'Choisissez une formule.')],
            ])
            ->add('dureeSecondes', IntegerType::class, [
                'label' => 'Durée souhaitée (secondes)',
                'required' => false,
                'help' => 'Pour une vidéo ou une captation : c\'est elle qui détermine le palier tarifaire.',
                'attr' => ['min' => 1, 'step' => 15, 'placeholder' => '90'],
                'constraints' => [
                    new Assert\Positive(message: 'La durée doit être supérieure à zéro.'),
                    new Assert\LessThanOrEqual(value: 86400, message: 'Cette durée dépasse une journée.'),
                ],
            ])
            // `input` est explicite, et doit le rester : sans lui, DateTimeType
            // produit un \DateTime, que Prestation::setDatePrevue() — typé
            // \DateTimeImmutable — refuse. Le champ étant facultatif, l'erreur
            // ne se déclenchait que pour les visiteurs qui le remplissaient.
            ->add('datePrevue', DateTimeType::class, [
                'label' => 'Date souhaitée',
                'required' => false,
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'help' => 'Indicative : nous la confirmerons avec vous.',
                'constraints' => [
                    new Assert\GreaterThan(
                        value: 'today',
                        message: 'La date souhaitée doit être à venir.',
                    ),
                ],
            ])
            ->add('lieu', TextType::class, [
                'label' => 'Lieu de l\'intervention',
                'required' => false,
                'help' => 'Pour les prestations réalisées sur place.',
                'attr' => ['placeholder' => 'Ex. : Hôtel Ivoire, Cocody'],
                'constraints' => [new Assert\Length(max: 255)],
            ])
            ->add('precisions', TextareaType::class, [
                'label' => 'Précisions',
                'required' => false,
                'mapped' => false,
                'help' => 'Tout ce qui nous aiderait à préparer votre devis.',
                'attr' => ['rows' => 4, 'placeholder' => 'Contexte, contraintes, attentes particulières…'],
                'constraints' => [new Assert\Length(max: 2000)],
            ])
        ;

        ProtectionAntiSpamType::greffer($builder);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null]);
    }
}
