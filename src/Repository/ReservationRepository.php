<?php

namespace App\Repository;

use App\Entity\Agent;
use App\Entity\Client;
use App\Entity\Periode;
use App\Entity\Reservation;
use App\Entity\Vehicule;
use App\Enum\StatutReservation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Reservation>
 */
class ReservationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Reservation::class);
    }

    public function save(Reservation $reservation, bool $flush = true): void
    {
        $this->getEntityManager()->persist($reservation);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(Reservation $reservation, bool $flush = true): void
    {
        $this->getEntityManager()->remove($reservation);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Réservations d'un véhicule chevauchant une période.
     *
     * La condition SQL transcrit exactement `Periode::chevauche()` : bornes
     * semi-ouvertes, deux locations peuvent donc se succéder à la même heure.
     * Toute évolution de l'une doit se répercuter sur l'autre.
     *
     * @param list<StatutReservation> $statuts    statuts retenus ; tous si vide
     * @param ?Reservation            $exclue     réservation à ignorer — la sienne, lors d'une modification
     *
     * @return list<Reservation>
     */
    public function findChevauchant(
        Vehicule $vehicule,
        Periode $periode,
        array $statuts = [],
        ?Reservation $exclue = null,
    ): array {
        if (!$periode->estComplete()) {
            return [];
        }

        $qb = $this->createQueryBuilder('r')
            ->leftJoin('r.client', 'c')->addSelect('c')
            ->where('r.vehicule = :vehicule')
            ->andWhere('r.periode.debut < :fin')
            ->andWhere('r.periode.fin > :debut')
            ->setParameter('vehicule', $vehicule)
            ->setParameter('debut', $periode->getDebut())
            ->setParameter('fin', $periode->getFin())
            ->orderBy('r.periode.debut', 'ASC')
        ;

        if ([] !== $statuts) {
            $qb->andWhere('r.statut IN (:statuts)')->setParameter('statuts', $statuts);
        }

        if (null !== $exclue && null !== $exclue->getId()) {
            $qb->andWhere('r.id != :exclue')->setParameter('exclue', $exclue->getId());
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Réservations d'un chauffeur chevauchant une période.
     *
     * Même condition de chevauchement que pour un véhicule : un chauffeur ne
     * peut pas conduire deux locations à la fois, et deux courses qui se
     * succèdent à la même heure ne sont pas un conflit.
     *
     * @param list<StatutReservation> $statuts statuts retenus ; tous si vide
     *
     * @return list<Reservation>
     */
    public function findChevauchantPourChauffeur(
        Agent $chauffeur,
        Periode $periode,
        array $statuts = [],
        ?Reservation $exclue = null,
    ): array {
        if (!$periode->estComplete()) {
            return [];
        }

        $qb = $this->createQueryBuilder('r')
            ->leftJoin('r.vehicule', 'v')->addSelect('v')
            ->leftJoin('r.client', 'c')->addSelect('c')
            ->where('r.chauffeur = :chauffeur')
            ->andWhere('r.periode.debut < :fin')
            ->andWhere('r.periode.fin > :debut')
            ->setParameter('chauffeur', $chauffeur)
            ->setParameter('debut', $periode->getDebut())
            ->setParameter('fin', $periode->getFin())
            ->orderBy('r.periode.debut', 'ASC')
        ;

        if ([] !== $statuts) {
            $qb->andWhere('r.statut IN (:statuts)')->setParameter('statuts', $statuts);
        }

        if (null !== $exclue && null !== $exclue->getId()) {
            $qb->andWhere('r.id != :exclue')->setParameter('exclue', $exclue->getId());
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Liste de suivi : réservations, véhicule, client et chauffeur en une
     * requête.
     *
     * @return list<Reservation>
     */
    public function findPourSuivi(?StatutReservation $statut = null, ?Vehicule $vehicule = null): array
    {
        $qb = $this->avecDependances()
            ->orderBy('r.periode.debut', 'DESC')
            ->addOrderBy('r.id', 'DESC')
        ;

        if (null !== $statut) {
            $qb->andWhere('r.statut = :statut')->setParameter('statut', $statut);
        }

        if (null !== $vehicule) {
            $qb->andWhere('r.vehicule = :vehicule')->setParameter('vehicule', $vehicule);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Réservations à afficher sur le calendrier du parc : toutes celles qui
     * touchent la fenêtre affichée, annulations exclues — une réservation
     * annulée n'occupe plus rien.
     *
     * @return list<Reservation>
     */
    public function findPourCalendrier(Periode $fenetre): array
    {
        if (!$fenetre->estComplete()) {
            return [];
        }

        return $this->avecDependances()
            ->andWhere('r.periode.debut < :fin')
            ->andWhere('r.periode.fin > :debut')
            ->andWhere('r.statut != :annulee')
            ->setParameter('debut', $fenetre->getDebut())
            ->setParameter('fin', $fenetre->getFin())
            ->setParameter('annulee', StatutReservation::ANNULEE)
            ->orderBy('r.periode.debut', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * @return list<Reservation>
     */
    public function findPourVehicule(Vehicule $vehicule): array
    {
        return $this->avecDependances()
            ->andWhere('r.vehicule = :vehicule')
            ->setParameter('vehicule', $vehicule)
            ->orderBy('r.periode.debut', 'DESC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * @return list<Reservation>
     */
    public function findPourClient(Client $client): array
    {
        return $this->avecDependances()
            ->andWhere('r.client = :client')
            ->setParameter('client', $client)
            ->orderBy('r.periode.debut', 'DESC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Courses en cours ou à venir confiées à un chauffeur.
     *
     * @return list<Reservation>
     */
    public function findEnCoursPourChauffeur(Agent $chauffeur): array
    {
        return $this->avecDependances()
            ->andWhere('r.chauffeur = :chauffeur')
            ->andWhere('r.statut IN (:actifs)')
            ->setParameter('chauffeur', $chauffeur)
            ->setParameter('actifs', [StatutReservation::DEMANDE, StatutReservation::CONFIRMEE, StatutReservation::EN_COURS])
            ->orderBy('r.periode.debut', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Réservations dont la location **commence** dans la période.
     *
     * Distinct de findPourCalendrier(), qui retient toutes celles qui
     * *touchent* la fenêtre : ici on rattache l'affaire à un exercice, et une
     * location à cheval sur deux mois appartient à celui où elle démarre.
     *
     * @return list<Reservation>
     */
    public function findEntre(\DateTimeImmutable $du, \DateTimeImmutable $au): array
    {
        return $this->avecDependances()
            ->andWhere('r.periode.debut >= :du')
            ->andWhere('r.periode.debut < :au')
            ->setParameter('du', $du)
            ->setParameter('au', $au)
            ->orderBy('r.periode.debut', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Répartition par statut, pour la liste et le tableau de bord.
     *
     * @return array<string, int>
     */
    public function compterParStatut(): array
    {
        $lignes = $this->createQueryBuilder('r')
            ->select('r.statut AS statut', 'COUNT(r.id) AS total')
            ->groupBy('r.statut')
            ->getQuery()
            ->getArrayResult()
        ;

        $repartition = [];

        foreach ($lignes as $ligne) {
            $statut = $ligne['statut'];
            $repartition[$statut instanceof StatutReservation ? $statut->value : (string) $statut] = (int) $ligne['total'];
        }

        return $repartition;
    }

    private function avecDependances(): QueryBuilder
    {
        return $this->createQueryBuilder('r')
            ->leftJoin('r.vehicule', 'v')->addSelect('v')
            ->leftJoin('r.client', 'c')->addSelect('c')
            ->leftJoin('r.chauffeur', 'a')->addSelect('a')
            ->leftJoin('a.user', 'u')->addSelect('u')
        ;
    }
}
