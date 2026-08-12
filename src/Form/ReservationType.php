<?php

namespace App\Form;

use App\Entity\Agent;
use App\Entity\Client;
use App\Entity\Formule;
use App\Entity\Reservation;
use App\Entity\Vehicule;
use App\Enum\Disponibilite;
use App\Enum\EtatVehicule;
use App\Enum\Pole;
use App\Enum\TypeAgent;
use App\Repository\AgentRepository;
use App\Repository\ClientRepository;
use App\Repository\FormuleRepository;
use App\Repository\VehiculeRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Saisie d'une réservation : véhicule, client, période, chauffeur éventuel et
 * formule tarifaire.
 *
 * Le formulaire ne se prononce pas sur la disponibilité du véhicule — la
 * question ne peut se trancher qu'en confrontant la période aux autres
 * réservations, ce qui relève de App\Service\VerificateurDisponibilite,
 * appelé par le contrôleur avant l'enregistrement.
 */
class ReservationType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('vehicule', EntityType::class, [
                'class' => Vehicule::class,
                'label' => 'Véhicule',
                'placeholder' => '— Choisir un véhicule —',
                'choice_label' => static fn (Vehicule $v): string => sprintf(
                    '%s — %s (%s, %d places)',
                    $v->getImmatriculation(),
                    $v->getDesignation(),
                    $v->getCategorie()?->libelle() ?? '',
                    $v->getNombrePlaces(),
                ),
                // Les véhicules en maintenance sont écartés : ils sont
                // immobilisés sans date de retour connue.
                'query_builder' => static fn (VehiculeRepository $r) => $r->createQueryBuilder('v')
                    ->where('v.etat != :maintenance')
                    ->setParameter('maintenance', EtatVehicule::MAINTENANCE)
                    ->orderBy('v.immatriculation', 'ASC'),
                'help' => 'La disponibilité sur la période est vérifiée à l\'enregistrement.',
            ])
            ->add('client', EntityType::class, [
                'class' => Client::class,
                'label' => 'Client',
                'choice_label' => 'nom',
                'placeholder' => '— Choisir un client —',
                'query_builder' => static fn (ClientRepository $r) => $r->createQueryBuilder('c')
                    ->orderBy('c.nom', 'ASC'),
            ])
            // `input` est explicite, et doit le rester : sans lui, DateTimeType
            // produit des \DateTime, que les accesseurs de Reservation —
            // typés \DateTimeImmutable — refusent. L'erreur ne se voit qu'à
            // l'enregistrement, sous la forme d'une TypeError.
            ->add('dateDebut', DateTimeType::class, [
                'label' => 'Début de la location',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'constraints' => [
                    new Assert\NotNull(message: 'La date de début est obligatoire.'),
                ],
            ])
            ->add('dateFin', DateTimeType::class, [
                'label' => 'Fin de la location',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'help' => 'Borne exclue : une location qui s\'achève à 10 h libère le véhicule à 10 h.',
                'constraints' => [
                    new Assert\NotNull(message: 'La date de fin est obligatoire.'),
                ],
            ])
            ->add('avecChauffeur', CheckboxType::class, [
                'label' => 'Location avec chauffeur',
                'required' => false,
                'help' => 'Décochez si le véhicule est confié au client.',
            ])
            ->add('chauffeur', EntityType::class, [
                'class' => Agent::class,
                'label' => 'Chauffeur affecté',
                'required' => false,
                'placeholder' => '— À affecter plus tard —',
                'choice_label' => static fn (Agent $a): string => $a->getNomComplet(),
                'query_builder' => static fn (AgentRepository $r) => $r->createQueryBuilder('a')
                    ->innerJoin('a.user', 'u')
                    ->where('a.type = :chauffeur')
                    ->andWhere('a.disponibilite = :dispo')
                    ->andWhere('u.actif = true')
                    ->setParameter('chauffeur', TypeAgent::CHAUFFEUR)
                    ->setParameter('dispo', Disponibilite::DISPONIBLE)
                    ->orderBy('u.nom', 'ASC'),
                'help' => 'Sans objet pour une location sans chauffeur. Obligatoire avant le départ du véhicule.',
            ])
            // Non mappée : le contrôleur en tire un montant figé via le
            // Tarificateur, il ne stocke pas la formule elle-même.
            ->add('formule', EntityType::class, [
                'class' => Formule::class,
                'label' => 'Formule du catalogue',
                'mapped' => false,
                'placeholder' => '— Choisir une formule —',
                'help' => 'Une formule « par jour » est multipliée par la durée. Le tarif est figé à l\'enregistrement.',
                'choice_label' => static fn (Formule $f): string => sprintf(
                    '%s — %s FCFA (%s)',
                    $f->getLibelle(),
                    number_format((int) $f->getMontant(), 0, ',', ' '),
                    $f->getTypeTarif()?->libelle() ?? '',
                ),
                'query_builder' => static fn (FormuleRepository $r) => $r->createQueryBuilder('f')
                    ->where('f.actif = true')
                    ->andWhere('f.pole = :pole')
                    ->setParameter('pole', Pole::LOCATION)
                    ->orderBy('f.libelle', 'ASC'),
                'constraints' => [
                    new Assert\NotNull(message: 'Une formule du catalogue est obligatoire.'),
                ],
            ])
            ->add('montantCaution', IntegerType::class, [
                'label' => 'Caution (FCFA)',
                'required' => false,
                'help' => 'Somme consignée puis rendue — ou retenue — au retour du véhicule. Laisser vide si aucune caution n\'est demandée.',
                'attr' => ['min' => 0, 'step' => 1],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Reservation::class,
        ]);
    }
}
