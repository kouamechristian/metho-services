<?php

namespace App\Repository;

use App\Entity\CommandeMarche;
use App\Entity\DepenseMarche;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DepenseMarche>
 */
class DepenseMarcheRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DepenseMarche::class);
    }

    public function save(DepenseMarche $depense, bool $flush = true): void
    {
        $this->getEntityManager()->persist($depense);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(DepenseMarche $depense, bool $flush = true): void
    {
        $this->getEntityManager()->remove($depense);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Total dépensé sur une commande, calculé en base — à préférer à
     * MarcheFinanceService::totalDepenses() lorsque la collection des
     * dépenses n'est pas déjà chargée.
     */
    public function totalPourCommande(CommandeMarche $commande): int
    {
        return (int) $this->createQueryBuilder('d')
            ->select('COALESCE(SUM(d.montant), 0)')
            ->where('d.commande = :commande')
            ->setParameter('commande', $commande)
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    /**
     * Dépenses sans reçu, pour le contrôle des pièces au retour du collecteur.
     *
     * @return list<DepenseMarche>
     */
    public function findSansJustificatif(CommandeMarche $commande): array
    {
        return $this->createQueryBuilder('d')
            ->where('d.commande = :commande')
            ->andWhere('d.justificatif IS NULL')
            ->setParameter('commande', $commande)
            ->orderBy('d.id', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }
}
