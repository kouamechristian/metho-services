<?php

namespace App\Repository;

use App\Entity\PalierTarifaire;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PalierTarifaire>
 */
class PalierTarifaireRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PalierTarifaire::class);
    }

    public function save(PalierTarifaire $palier, bool $flush = true): void
    {
        $this->getEntityManager()->persist($palier);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(PalierTarifaire $palier, bool $flush = true): void
    {
        $this->getEntityManager()->remove($palier);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
