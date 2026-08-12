<?php

namespace App\Form\Site;

use App\Entity\Formule;
use App\Enum\Pole;
use App\Form\ProtectionAntiSpamType;
use App\Repository\FormuleRepository;
use App\Service\InscriptionClient;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Commande de courses déposée depuis le site public.
 *
 * Le formulaire n'est pas mappé sur CommandeMarche : un visiteur anonyme n'a
 * pas encore de fiche client, et il ne saisit ni statut, ni tarif, ni agent.
 * Il décrit un besoin ; App\Service\DepotDemandes en fait un dossier.
 *
 * Les contraintes sont portées ici et **revalidées par l'entité** au moment
 * de l'enregistrement : le formulaire filtre les saisies maladroites, l'entité
 * garantit qu'aucun dossier incohérent n'atteint la base, quelle que soit la
 * porte d'entrée.
 */
class DemandeCommandeType extends AbstractType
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
                'help' => 'C\'est par ce numéro que le collecteur vous joindra.',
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
                'help' => 'Facultative. Elle sert à vous envoyer le devis et la facture.',
                'constraints' => [new Assert\Email(message: 'Cette adresse e-mail n\'est pas valide.')],
            ])
            ->add('listeCourses', TextareaType::class, [
                'label' => 'Votre liste de courses',
                'help' => 'Un article par ligne, avec la quantité. Soyez aussi précis que possible.',
                'attr' => [
                    'rows' => 7,
                    'placeholder' => "Riz parfumé 25 kg\nHuile d'arachide 5 L\nTomates fraîches 2 kg",
                ],
                'constraints' => [
                    new Assert\NotBlank(message: 'Indiquez ce que vous souhaitez acheter.'),
                    new Assert\Length(
                        min: 10,
                        max: 5000,
                        minMessage: 'Détaillez un peu votre liste : {{ limit }} caractères au minimum.',
                        maxMessage: 'Votre liste dépasse {{ limit }} caractères. Contactez-nous pour une commande de cette taille.',
                    ),
                ],
            ])
            ->add('budgetConfie', IntegerType::class, [
                'label' => 'Budget confié (FCFA)',
                'help' => 'La somme que vous remettez pour les achats. Elle reste la vôtre : le reliquat vous est rendu.',
                'attr' => ['min' => 1000, 'step' => 500, 'placeholder' => '25000'],
                'constraints' => [
                    new Assert\NotNull(message: 'Indiquez le budget que vous confiez.'),
                    new Assert\Positive(message: 'Le budget doit être supérieur à zéro.'),
                    new Assert\LessThanOrEqual(
                        value: 5000000,
                        message: 'Pour un budget de cette importance, contactez-nous directement.',
                    ),
                ],
            ])
            ->add('lieuLivraison', TextType::class, [
                'label' => 'Lieu de livraison',
                'attr' => ['placeholder' => 'Ex. : Cocody Angré, rue des Jardins, villa 12'],
                'constraints' => [
                    new Assert\NotBlank(message: 'Indiquez où livrer vos courses.'),
                    new Assert\Length(min: 5, max: 255, minMessage: 'Précisez davantage le lieu de livraison.'),
                ],
            ])
            ->add('formule', EntityType::class, [
                'class' => Formule::class,
                'label' => 'Formule de service',
                'placeholder' => '— Choisir une formule —',
                'help' => 'Nos frais de service. Le tarif est figé dès l\'enregistrement de votre demande.',
                'choice_label' => static fn (Formule $f): string => sprintf(
                    '%s — %s FCFA',
                    $f->getLibelle(),
                    number_format((int) $f->getMontant(), 0, ',', ' '),
                ),
                'query_builder' => static fn (FormuleRepository $r) => $r->createQueryBuilder('f')
                    ->where('f.actif = true')
                    ->andWhere('f.pole = :pole')
                    ->setParameter('pole', Pole::MARCHE)
                    ->orderBy('f.montant', 'ASC'),
                'constraints' => [new Assert\NotNull(message: 'Choisissez une formule de service.')],
            ])
        ;

        ProtectionAntiSpamType::greffer($builder);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null]);
    }
}
