<?php

namespace App\Form\Site;

use App\Enum\CategorieVehicule;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Recherche de disponibilité : deux dates, éventuellement affinées.
 *
 * En GET, et sans protection anti-spam : la recherche n'écrit rien, elle est
 * partageable par son URL, et un visiteur doit pouvoir comparer plusieurs
 * créneaux sans se heurter à un piège. C'est le dépôt de la demande, lui,
 * qui est protégé.
 */
class RechercheDisponibiliteType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            // `input` est explicite, et doit le rester : sans lui, DateTimeType
            // produit des \DateTime, là où Periode — comme toutes les entités —
            // n'accepte que des \DateTimeImmutable. L'erreur ne se voit qu'à la
            // soumission, sous la forme d'une TypeError.
            ->add('du', DateTimeType::class, [
                'label' => 'Début de la location',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'constraints' => [new Assert\NotNull(message: 'Indiquez la date de début.')],
            ])
            ->add('au', DateTimeType::class, [
                'label' => 'Fin de la location',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'help' => 'Borne exclue : rendre à 10 h libère le véhicule à 10 h.',
                'constraints' => [new Assert\NotNull(message: 'Indiquez la date de fin.')],
            ])
            ->add('categorie', EnumType::class, [
                'class' => CategorieVehicule::class,
                'label' => 'Catégorie',
                'required' => false,
                'placeholder' => 'Toutes',
                'choice_label' => static fn (CategorieVehicule $c): string => $c->libelle(),
            ])
            ->add('places', IntegerType::class, [
                'label' => 'Places minimum',
                'required' => false,
                'attr' => ['min' => 1, 'max' => 70, 'placeholder' => '4'],
                'constraints' => [new Assert\Positive(message: 'Le nombre de places doit être positif.')],
            ])
        ;

        // L'ordre des bornes se vérifie ici : c'est une règle du formulaire,
        // pas d'un champ isolé.
        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $evenement): void {
            $donnees = $evenement->getForm()->getData();
            $du = $donnees['du'] ?? null;
            $au = $donnees['au'] ?? null;

            if ($du instanceof \DateTimeInterface && $au instanceof \DateTimeInterface && $au <= $du) {
                $evenement->getForm()->get('au')->addError(
                    new FormError('La fin de la location doit suivre son début.')
                );
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => null,
            'method' => 'GET',
            'csrf_protection' => false,
        ]);
    }

    public function getBlockPrefix(): string
    {
        // Préfixe vide : les paramètres restent lisibles dans l'URL
        // (?du=…&au=…), ce qui rend la recherche partageable.
        return '';
    }
}
