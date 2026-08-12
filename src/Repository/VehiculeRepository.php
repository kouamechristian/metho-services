<?php

namespace App\Repository;

use App\Entity\Vehicule;
use App\Enum\CategorieVehicule;
use App\Enum\EtatVehicule;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Vehicule>
 */
class VehiculeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Vehicule::class);
    }

    public function save(Vehicule $vehicule, bool $flush = true): void
    {
        $this->getEntityManager()->persist($vehicule);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(Vehicule $vehicule, bool $flush = true): void
    {
        $this->getEntityManager()->remove($vehicule);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Le parc, filtré au besoin, trié par immatriculation — l'ordre sous
     * lequel l'exploitant connaît ses véhicules.
     *
     * @return list<Vehicule>
     */
    public function findPourAdministration(?EtatVehicule $etat = null, ?CategorieVehicule $categorie = null): array
    {
        $qb = $this->createQueryBuilder('v')
            ->orderBy('v.immatriculation', 'ASC')
        ;

        if (null !== $etat) {
            $qb->andWhere('v.etat = :etat')->setParameter('etat', $etat);
        }

        if (null !== $categorie) {
            $qb->andWhere('v.categorie = :categorie')->setParameter('categorie', $categorie);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Véhicules engageables sur une nouvelle réservation.
     *
     * @return list<Vehicule>
     */
    public function findDisponibles(?CategorieVehicule $categorie = null, ?int $placesMinimum = null): array
    {
        $qb = $this->createQueryBuilder('v')
            ->where('v.etat = :etat')
            ->setParameter('etat', EtatVehicule::DISPONIBLE)
            ->orderBy('v.categorie', 'ASC')
            ->addOrderBy('v.immatriculation', 'ASC')
        ;

        if (null !== $categorie) {
            $qb->andWhere('v.categorie = :categorie')->setParameter('categorie', $categorie);
        }

        if (null !== $placesMinimum) {
            $qb->andWhere('v.nombrePlaces >= :places')->setParameter('places', $placesMinimum);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Effectif du parc par état, pour l'en-tête de la liste. Les états sans
     * véhicule sont renvoyés à zéro : le tableau est toujours complet.
     *
     * @return array<string, int> valeur de l'état => nombre de véhicules
     */
    public function compterParEtat(): array
    {
        $comptes = array_fill_keys(array_column(EtatVehicule::cases(), 'value'), 0);

        /** @var list<array{etat: EtatVehicule, total: int}> $lignes */
        $lignes = $this->createQueryBuilder('v')
            ->select('v.etat AS etat, COUNT(v.id) AS total')
            ->groupBy('v.etat')
            ->getQuery()
            ->getResult()
        ;

        foreach ($lignes as $ligne) {
            $comptes[$ligne['etat']->value] = (int) $ligne['total'];
        }

        return $comptes;
    }
}
