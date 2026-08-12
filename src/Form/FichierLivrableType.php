<?php

namespace App\Form;

use App\Service\StockageLivrables;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Dépôt ou remplacement du fichier d'un livrable déjà décrit — la description
 * est souvent saisie au devis, le fichier arrivant en fin de réalisation.
 */
class FichierLivrableType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('fichier', FileType::class, [
            'label' => false,
            'required' => true,
            'attr' => ['accept' => implode(',', array_keys(StockageLivrables::TYPES_AUTORISES))],
            'constraints' => [
                new Assert\NotNull(message: 'Aucun fichier n\'a été choisi.'),
                StockageLivrables::contrainte(),
            ],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => null,
        ]);
    }
}
