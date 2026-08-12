<?php

namespace App\Form;

use App\Entity\Vehicule;
use App\Enum\CategorieVehicule;
use App\Enum\EtatVehicule;
use App\Service\StockagePhotosVehicules;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Fiche d'un véhicule du parc, en création comme en modification.
 *
 * Le retrait de la photo n'est proposé qu'à la modification d'un véhicule qui
 * en possède une — d'où l'option `avec_photo_existante`.
 */
class VehiculeType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('immatriculation', TextType::class, [
                'label' => 'Immatriculation',
                'help' => 'Enregistrée en majuscules. Elle identifie le véhicule sur les contrats.',
                'attr' => [
                    'placeholder' => 'Ex. : AB 1234 CI',
                    'maxlength' => 20,
                    'autocapitalize' => 'characters',
                ],
            ])
            ->add('marque', TextType::class, [
                'label' => 'Marque',
                'attr' => ['placeholder' => 'Ex. : Toyota', 'maxlength' => 60],
            ])
            ->add('modele', TextType::class, [
                'label' => 'Modèle',
                'attr' => ['placeholder' => 'Ex. : Hilux', 'maxlength' => 60],
            ])
            ->add('categorie', EnumType::class, [
                'class' => CategorieVehicule::class,
                'label' => 'Catégorie',
                'choice_label' => static fn (CategorieVehicule $categorie): string => $categorie->libelle(),
                'help' => 'Détermine la capacité maximale admise pour ce véhicule.',
            ])
            ->add('nombrePlaces', IntegerType::class, [
                'label' => 'Nombre de places',
                'help' => 'Places totales, conducteur compris, telles qu\'indiquées sur la carte grise.',
                'attr' => ['min' => 1, 'step' => 1],
            ])
            ->add('etat', EnumType::class, [
                'class' => EtatVehicule::class,
                'label' => 'État',
                'choice_label' => static fn (EtatVehicule $etat): string => $etat->libelle(),
                'help' => 'Seul un véhicule disponible peut être engagé sur une nouvelle réservation.',
            ])
            // Non mappé : le champ reçoit le fichier, tandis que la propriété
            // `photo` de l'entité stocke le chemin retourné par
            // StockagePhotosVehicules.
            ->add('photo', FileType::class, [
                'label' => $options['avec_photo_existante'] ? 'Remplacer la photo' : 'Photo du véhicule',
                'required' => false,
                'mapped' => false,
                'help' => sprintf(
                    'Image JPEG, PNG ou WebP, %s maximum. Peut être ajoutée plus tard.',
                    StockagePhotosVehicules::TAILLE_MAX,
                ),
                'attr' => ['accept' => implode(',', array_keys(StockagePhotosVehicules::TYPES_AUTORISES))],
                'constraints' => [StockagePhotosVehicules::contrainte()],
            ])
        ;

        if ($options['avec_photo_existante']) {
            $builder->add('supprimerPhoto', CheckboxType::class, [
                'label' => 'Retirer la photo actuelle',
                'required' => false,
                'mapped' => false,
                'help' => 'Sans effet si une nouvelle photo est déposée ci-dessus.',
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setDefaults([
                'data_class' => Vehicule::class,
                'avec_photo_existante' => false,
            ])
            ->setAllowedTypes('avec_photo_existante', 'bool')
        ;
    }
}
