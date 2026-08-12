<?php

namespace App\Form;

use App\Entity\Agent;
use App\Entity\CommandeMarche;
use App\Enum\Disponibilite;
use App\Enum\TypeAgent;
use App\Repository\AgentRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

class AffectationCollecteurType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('agentCollecteur', EntityType::class, [
            'class' => Agent::class,
            'label' => 'Collecteur',
            'placeholder' => '— Choisir un collecteur —',
            'choice_label' => static fn (Agent $a): string => $a->getNomComplet(),
            // Seuls des collecteurs disponibles, dont le compte est actif.
            'query_builder' => static fn (AgentRepository $r) => $r->createQueryBuilder('a')
                ->innerJoin('a.user', 'u')
                ->where('a.type = :type')
                ->andWhere('a.disponibilite = :dispo')
                ->andWhere('u.actif = true')
                ->setParameter('type', TypeAgent::COLLECTEUR)
                ->setParameter('dispo', Disponibilite::DISPONIBLE)
                ->orderBy('u.nom', 'ASC'),
            'constraints' => [
                new Assert\NotNull(message: 'Un collecteur doit être choisi.'),
            ],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CommandeMarche::class,
        ]);
    }
}
