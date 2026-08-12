<?php

namespace App\Form;

use App\Entity\Client;
use App\Entity\CommandeMarche;
use App\Entity\Formule;
use App\Enum\Pole;
use App\Repository\ClientRepository;
use App\Repository\FormuleRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

class CommandeMarcheType extends AbstractType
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
            ->add('listeCourses', TextareaType::class, [
                'label' => 'Liste de courses',
                'attr' => [
                    'rows' => 6,
                    'placeholder' => "Un article par ligne :\n2 kg de riz\n1 kg de poisson frais",
                ],
            ])
            ->add('budgetConfie', IntegerType::class, [
                'label' => 'Budget confié (FCFA)',
                'help' => 'Argent remis par le client pour les achats. Ce n\'est pas un revenu de l\'agence.',
                'attr' => ['min' => 0, 'step' => 1],
            ])
            // Non mappé : le contrôleur en tire un montant figé via le
            // Tarificateur, il ne stocke pas la formule elle-même.
            ->add('formule', EntityType::class, [
                'class' => Formule::class,
                'label' => 'Formule de frais de service',
                'mapped' => false,
                'placeholder' => '— Choisir une formule —',
                'choice_label' => static fn (Formule $f): string => sprintf(
                    '%s — %s FCFA',
                    $f->getLibelle(),
                    number_format((int) $f->getMontant(), 0, ',', ' '),
                ),
                'query_builder' => static fn (FormuleRepository $r) => $r->createQueryBuilder('f')
                    ->where('f.actif = true')
                    ->andWhere('f.pole = :pole')
                    ->setParameter('pole', Pole::MARCHE)
                    ->orderBy('f.libelle', 'ASC'),
                'constraints' => [
                    new Assert\NotNull(message: 'Une formule de frais de service est obligatoire.'),
                ],
            ])
            ->add('lieuLivraison', TextType::class, [
                'label' => 'Lieu de livraison',
            ])
            ->add('telephone', TextType::class, [
                'label' => 'Téléphone de livraison',
                'help' => 'Le destinataire n\'est pas toujours le client.',
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CommandeMarche::class,
        ]);
    }
}
