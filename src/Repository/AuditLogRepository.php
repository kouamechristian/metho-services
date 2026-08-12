<?php

namespace App\Repository;

use App\Entity\AuditLog;
use App\Enum\AuditAction;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AuditLog>
 */
class AuditLogRepository extends ServiceEntityRepository
{
    public const PAR_PAGE = 25;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AuditLog::class);
    }

    /**
     * @param array{
     *     action?: ?AuditAction,
     *     entiteClasse?: ?string,
     *     auteur?: ?string,
     *     du?: ?\DateTimeImmutable,
     *     au?: ?\DateTimeImmutable
     * } $filtres
     *
     * @return Paginator<AuditLog>
     */
    public function rechercher(array $filtres = [], int $page = 1): Paginator
    {
        $qb = $this->createQueryBuilder('j')
            ->leftJoin('j.utilisateur', 'u')->addSelect('u')
            ->orderBy('j.horodatage', 'DESC')
            ->addOrderBy('j.id', 'DESC')
        ;

        if (null !== ($action = $filtres['action'] ?? null)) {
            $qb->andWhere('j.action = :action')->setParameter('action', $action);
        }

        if (null !== ($classe = $filtres['entiteClasse'] ?? null)) {
            $qb->andWhere('j.entiteClasse = :classe')->setParameter('classe', $classe);
        }

        if (null !== ($auteur = $filtres['auteur'] ?? null) && '' !== $auteur) {
            $qb->andWhere('j.utilisateurEmail LIKE :auteur')->setParameter('auteur', '%'.$auteur.'%');
        }

        if (null !== ($du = $filtres['du'] ?? null)) {
            $qb->andWhere('j.horodatage >= :du')->setParameter('du', $du);
        }

        if (null !== ($au = $filtres['au'] ?? null)) {
            // Borne incluse : l'utilisateur saisit une date, pas un instant.
            $qb->andWhere('j.horodatage < :au')->setParameter('au', $au->modify('+1 day'));
        }

        $page = max(1, $page);

        $qb->setFirstResult(($page - 1) * self::PAR_PAGE)
            ->setMaxResults(self::PAR_PAGE)
        ;

        return new Paginator($qb->getQuery(), fetchJoinCollection: false);
    }

    /**
     * Couples classe / libellé présents dans le journal, pour alimenter le
     * filtre par type d'entité.
     *
     * @return array<string, string> classe => libellé
     */
    public function typesJournalises(): array
    {
        $lignes = $this->createQueryBuilder('j')
            ->select('DISTINCT j.entiteClasse AS classe', 'j.entiteLibelle AS libelle')
            ->orderBy('j.entiteLibelle', 'ASC')
            ->getQuery()
            ->getArrayResult()
        ;

        return array_column($lignes, 'libelle', 'classe');
    }
}
