<?php

namespace App\Repository;

use App\Entity\CompteurDocument;
use App\Enum\TypeDocument;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CompteurDocument>
 */
class CompteurDocumentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CompteurDocument::class);
    }

    /**
     * Compteur de la série, **verrouillé en écriture**.
     *
     * Le verrou pessimiste est le cœur de la numérotation : sans lui, deux
     * factures émises en même temps liraient le même dernier numéro et
     * porteraient le même. À n'appeler qu'à l'intérieur d'une transaction —
     * Doctrine refuse d'ailleurs le verrou hors transaction.
     */
    public function trouverVerrouille(TypeDocument $type, int $annee): ?CompteurDocument
    {
        return $this->createQueryBuilder('c')
            ->where('c.type = :type')
            ->andWhere('c.annee = :annee')
            ->setParameter('type', $type)
            ->setParameter('annee', $annee)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult()
        ;
    }

    public function save(CompteurDocument $compteur, bool $flush = true): void
    {
        $this->getEntityManager()->persist($compteur);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
