<?php

namespace App\Form;

use App\Entity\Client;
use App\Entity\Formule;
use App\Entity\Prestation;
use App\Enum\Pole;
use App\Enum\TypePrestation;
use App\Repository\ClientRepository;
use App\Repository\FormuleRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Établissement du devis : on choisit le client, la nature de la prestation,
 * ses options, et la formule du catalogue qui fixera le tarif.
 */
class PrestationType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('client', EntityType::class, [
                'class' => Client::class,
                'label' => 'Client',
                'choice_label' => 'nom',
                'placeholder' => '— Choisir un client —',
                'query_builder' => static fn (ClientRepository $r) => $r->createQueryBuilder('c')
                    ->orderBy('c.nom', 'ASC'),
            ])
            ->add('type', EnumType::class, [
                'class' => TypePrestation::class,
                'label' => 'Type de prestation',
                'choice_label' => static fn (TypePrestation $t): string => $t->libelle(),
                'placeholder' => '— Choisir un type —',
            ])
            // Non mappée : le contrôleur en tire un montant figé via le
            // Tarificateur, il ne stocke pas la formule elle-même.
            ->add('formule', EntityType::class, [
                'class' => Formule::class,
                'label' => 'Formule du catalogue',
                'mapped' => false,
                'placeholder' => '— Choisir une formule —',
                'help' => 'Le tarif est figé au devis : une évolution ultérieure du catalogue restera sans effet.',
                'choice_label' => static fn (Formule $f): string => sprintf(
                    '%s — %s FCFA (%s)',
                    $f->getLibelle(),
                    number_format((int) $f->getMontant(), 0, ',', ' '),
                    $f->getTypeTarif()?->libelle() ?? '',
                ),
                'query_builder' => static fn (FormuleRepository $r) => $r->createQueryBuilder('f')
                    ->where('f.actif = true')
                    ->andWhere('f.pole = :pole')
                    ->setParameter('pole', Pole::PRESTATION)
                    ->orderBy('f.libelle', 'ASC'),
                'constraints' => [
                    new Assert\NotNull(message: 'Une formule du catalogue est obligatoire.'),
                ],
            ])
            ->add('dureeSecondes', IntegerType::class, [
                'label' => 'Durée (secondes)',
                'required' => false,
                'help' => 'Pour les prestations facturées à la durée : détermine le palier appliqué.',
                'attr' => ['min' => 1, 'step' => 1],
            ])
            ->add('formatCouleur', ChoiceType::class, [
                'label' => 'Rendu',
                'required' => false,
                'placeholder' => '— Sans objet —',
                'choices' => array_flip(Prestation::FORMATS_COULEUR),
            ])
            ->add('formatTaille', ChoiceType::class, [
                'label' => 'Format',
                'required' => false,
                'placeholder' => '— Sans objet —',
                'choices' => array_flip(Prestation::FORMATS_TAILLE),
            ])
            ->add('lieu', TextType::class, [
                'label' => 'Lieu',
                'required' => false,
                'help' => 'Obligatoire à la planification pour les prestations réalisées sur place.',
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Prestation::class,
        ]);
    }
}
