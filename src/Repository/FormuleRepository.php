<?php

namespace App\Repository;

use App\Entity\Formule;
use App\Enum\Pole;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Formule>
 */
class FormuleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Formule::class);
    }

    public function save(Formule $formule, bool $flush = true): void
    {
        $this->getEntityManager()->persist($formule);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(Formule $formule, bool $flush = true): void
    {
        $this->getEntityManager()->remove($formule);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Toutes les formules, paliers compris, triées par pôle puis libellé.
     *
     * @return list<Formule>
     */
    public function findPourAdministration(?Pole $pole = null): array
    {
        $qb = $this->createQueryBuilder('f')
            ->leftJoin('f.paliers', 'p')->addSelect('p')
            ->orderBy('f.pole', 'ASC')
            ->addOrderBy('f.libelle', 'ASC')
        ;

        if (null !== $pole) {
            $qb->where('f.pole = :pole')->setParameter('pole', $pole);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Formules applicables à une commande : actives uniquement.
     *
     * @return list<Formule>
     */
    public function findActives(?Pole $pole = null): array
    {
        $qb = $this->createQueryBuilder('f')
            ->leftJoin('f.paliers', 'p')->addSelect('p')
            ->where('f.actif = true')
            ->orderBy('f.libelle', 'ASC')
        ;

        if (null !== $pole) {
            $qb->andWhere('f.pole = :pole')->setParameter('pole', $pole);
        }

        return $qb->getQuery()->getResult();
    }
}
