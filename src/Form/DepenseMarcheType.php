<?php

namespace App\Form;

use App\Entity\ArticleCommande;
use App\Entity\DepenseMarche;
use App\Service\StockageJustificatifs;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class DepenseMarcheType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('libelle', TextType::class, [
                'label' => 'Poste d\'achat',
                'attr' => ['placeholder' => 'Ex. : Riz 5 kg'],
            ])
            ->add('montant', IntegerType::class, [
                'label' => 'Montant dépensé (FCFA)',
                'attr' => ['min' => 0, 'step' => 1],
            ])
            /*
             * L'article de la liste que cette dépense solde, s'il y en a un.
             *
             * ─────────────────────────────────────────────────────────────
             *  NON MAPPÉ, ET C'EST VOULU
             *
             *  Le lien est porté par ArticleCommande, pas par la dépense :
             *  c'est l'article qui pointe vers ce qui l'a payé, et la dépense
             *  ignore tout des articles. L'inverse obligerait la dépense —
             *  seule source du bilan — à connaître une notion qui ne le
             *  concerne pas.
             *
             *  Le contrôleur lit donc ce champ et appelle
             *  ArticleCommande::setDepense(), qui bascule aussi le statut.
             *
             *  Facultatif : toutes les dépenses ne soldent pas un article —
             *  le transport, les sacs, un achat non prévu à la liste.
             * ─────────────────────────────────────────────────────────────
             */
            ->add('article', EntityType::class, [
                'label' => 'Article soldé',
                'class' => ArticleCommande::class,
                'mapped' => false,
                'required' => false,
                'placeholder' => '— aucun article de la liste —',
                'choices' => $options['articles'],
                'choice_label' => static fn (ArticleCommande $a): string => (string) $a,
                'help' => 'Facultatif. Les articles déjà soldés ne sont pas proposés.',
            ])
            // Non mappé : le champ reçoit le fichier, tandis que la propriété
            // `justificatif` de l'entité stocke le chemin retourné par
            // StockageJustificatifs.
            ->add('fichier', FileType::class, [
                'label' => 'Photo du reçu',
                'required' => false,
                'mapped' => false,
                'help' => sprintf(
                    'JPEG, PNG ou WebP, %s maximum. Peut être ajoutée plus tard.',
                    StockageJustificatifs::TAILLE_MAX,
                ),
                'attr' => ['accept' => implode(',', array_keys(StockageJustificatifs::TYPES_AUTORISES))],
                'constraints' => [StockageJustificatifs::contrainte()],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setDefaults([
                'data_class' => DepenseMarche::class,
                // Les articles restant à solder, fournis par le contrôleur :
                // le formulaire ne va pas les chercher lui-même, il ne sait
                // pas de quelle commande il s'agit.
                'articles' => [],
            ])
            ->setAllowedTypes('articles', 'array')
        ;
    }
}
