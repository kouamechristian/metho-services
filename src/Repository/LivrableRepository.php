<?php

namespace App\Repository;

use App\Entity\Livrable;
use App\Entity\Prestation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Livrable>
 */
class LivrableRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Livrable::class);
    }

    public function save(Livrable $livrable, bool $flush = true): void
    {
        $this->getEntityManager()->persist($livrable);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(Livrable $livrable, bool $flush = true): void
    {
        $this->getEntityManager()->remove($livrable);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Livrables encore attendus sur une prestation.
     *
     * @return list<Livrable>
     */
    public function findEnAttente(Prestation $prestation): array
    {
        return $this->createQueryBuilder('l')
            ->where('l.prestation = :prestation')
            ->andWhere('l.dateLivraison IS NULL')
            ->setParameter('prestation', $prestation)
            ->orderBy('l.id', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Livrables remis sans fichier joint : la trace existe, la pièce manque.
     *
     * @return list<Livrable>
     */
    public function findLivresSansFichier(): array
    {
        return $this->createQueryBuilder('l')
            ->leftJoin('l.prestation', 'p')->addSelect('p')
            ->where('l.dateLivraison IS NOT NULL')
            ->andWhere('l.fichier IS NULL')
            ->orderBy('l.dateLivraison', 'DESC')
            ->getQuery()
            ->getResult()
        ;
    }
}
