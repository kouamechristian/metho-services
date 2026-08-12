<?php

namespace App\Form;

use App\Entity\Agent;
use App\Entity\Prestation;
use App\Enum\Disponibilite;
use App\Repository\AgentRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Planification : date d'intervention, lieu et agent chargé de la réalisation.
 *
 * Aucun filtrage par type d'agent : ni « collecteur » ni « chauffeur » ne
 * décrit un opérateur audiovisuel ou un infographiste. Seuls les comptes
 * actifs et disponibles sont proposés.
 */
class PlanificationPrestationType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            // `input` est explicite, et doit le rester : sans lui, DateTimeType
            // produit un \DateTime, que Prestation::setDatePrevue() — typé
            // \DateTimeImmutable — refuse.
            ->add('datePrevue', DateTimeType::class, [
                'label' => 'Date et heure prévues',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'constraints' => [
                    new Assert\NotNull(message: 'La date prévue est obligatoire.'),
                ],
            ])
            ->add('lieu', TextType::class, [
                'label' => 'Lieu d\'intervention',
                'required' => false,
            ])
            ->add('agentAffecte', EntityType::class, [
                'class' => Agent::class,
                'label' => 'Agent affecté',
                'placeholder' => '— Choisir un agent —',
                'choice_label' => static fn (Agent $a): string => sprintf(
                    '%s (%s)',
                    $a->getNomComplet(),
                    $a->getType()->libelle(),
                ),
                'query_builder' => static fn (AgentRepository $r) => $r->createQueryBuilder('a')
                    ->innerJoin('a.user', 'u')
                    ->where('a.disponibilite = :dispo')
                    ->andWhere('u.actif = true')
                    ->setParameter('dispo', Disponibilite::DISPONIBLE)
                    ->orderBy('u.nom', 'ASC'),
                'constraints' => [
                    new Assert\NotNull(message: 'Un agent doit être affecté.'),
                ],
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
