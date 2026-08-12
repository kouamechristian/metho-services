<?php

namespace App\Form;

use App\Entity\Livrable;
use App\Service\StockageLivrables;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class LivrableType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('description', TextareaType::class, [
                'label' => 'Description du livrable',
                'attr' => [
                    'rows' => 2,
                    'placeholder' => 'Ex. : Montage vidéo 1 min 30, format large',
                ],
            ])
            // Non mappé : le champ reçoit le fichier, tandis que la propriété
            // `fichier` de l'entité stocke le chemin retourné par
            // StockageLivrables.
            ->add('fichier', FileType::class, [
                'label' => 'Fichier à remettre',
                'required' => false,
                'mapped' => false,
                'help' => sprintf(
                    'Image, PDF, MP4, MP3 ou ZIP, %s maximum. Peut être déposé plus tard.',
                    StockageLivrables::TAILLE_MAX,
                ),
                'attr' => ['accept' => implode(',', array_keys(StockageLivrables::TYPES_AUTORISES))],
                'constraints' => [StockageLivrables::contrainte()],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Livrable::class,
        ]);
    }
}
