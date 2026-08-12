<?php

namespace App\Form;

use App\Entity\ArticleCommande;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Une ligne de la liste de courses, saisie depuis la fiche de la commande.
 *
 * Ni statut, ni dépense : le premier suit le second, et le second se pose en
 * enregistrant une dépense (voir ArticleCommande::setDepense()). Les offrir
 * ici laisserait déclarer un article « acheté » sans qu'aucun argent ne soit
 * sorti — et le tableau contredirait le bilan.
 */
class ArticleCommandeType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('libelle', TextType::class, [
                'label' => 'Article',
                'attr' => ['placeholder' => 'Ex. : Riz Papillon', 'maxlength' => 150],
            ])
            ->add('quantite', IntegerType::class, [
                'label' => 'Quantité',
                'attr' => ['min' => 1, 'step' => 1],
            ])
            ->add('unite', TextType::class, [
                'label' => 'Unité',
                'required' => false,
                'attr' => ['placeholder' => 'sac de 25 kg, régime, L…', 'maxlength' => 30],
                'help' => 'Facultative : beaucoup d\'articles se comptent à la pièce.',
            ])
            ->add('prixUnitaireEstime', IntegerType::class, [
                'label' => 'Prix unitaire estimé (FCFA)',
                'required' => false,
                'attr' => ['min' => 0, 'step' => 1],
                'help' => 'Prévision, pour préparer la course. N\'entre dans aucun bilan.',
            ])
            ->add('precision', TextType::class, [
                'label' => 'Précision',
                'required' => false,
                'attr' => ['placeholder' => 'Marque, qualité, marché…', 'maxlength' => 255],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => ArticleCommande::class]);
    }
}
