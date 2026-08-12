<?php

namespace App\Form;

use App\Service\StockageJustificatifs;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Ajout ou remplacement du reçu d'une dépense déjà saisie — le collecteur
 * note souvent le montant sur place et photographie le reçu ensuite.
 */
class JustificatifDepenseType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('fichier', FileType::class, [
            'label' => false,
            'required' => true,
            'attr' => ['accept' => implode(',', array_keys(StockageJustificatifs::TYPES_AUTORISES))],
            'constraints' => [
                new Assert\NotNull(message: 'Aucun fichier n\'a été choisi.'),
                StockageJustificatifs::contrainte(),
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
