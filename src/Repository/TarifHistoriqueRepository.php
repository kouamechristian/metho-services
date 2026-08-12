<?php

namespace App\Repository;

use App\Entity\Formule;
use App\Entity\PalierTarifaire;
use App\Entity\TarifHistorique;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TarifHistorique>
 */
class TarifHistoriqueRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TarifHistorique::class);
    }

    /**
     * Montant appliqué à une date donnée, ou null si aucun montant n'était
     * en vigueur à cette date (formule créée plus tard).
     *
     * C'est la réponse à « quel prix pratiquions-nous le 12 mars ? ».
     */
    public function montantALaDate(
        Formule $formule,
        ?PalierTarifaire $palier,
        \DateTimeImmutable $date,
    ): ?int {
        $qb = $this->createQueryBuilder('h')
            ->select('h.montant')
            ->where('h.formule = :formule')
            ->andWhere('h.dateDebut <= :date')
            ->andWhere('h.dateFin IS NULL OR h.dateFin > :date')
            ->setParameter('formule', $formule)
            ->setParameter('date', $date)
            ->orderBy('h.dateDebut', 'DESC')
            ->setMaxResults(1)
        ;

        if (null === $palier) {
            $qb->andWhere('h.palier IS NULL');
        } else {
            $qb->andWhere('h.palier = :palier')->setParameter('palier', $palier);
        }

        $montant = $qb->getQuery()->getOneOrNullResult();

        return null !== $montant ? (int) $montant['montant'] : null;
    }

    /**
     * Historique complet d'une formule — montant de base et paliers — du plus
     * récent au plus ancien, pour la fiche du back office.
     *
     * @return list<TarifHistorique>
     */
    public function historiqueDe(Formule $formule): array
    {
        return $this->createQueryBuilder('h')
            ->leftJoin('h.palier', 'p')->addSelect('p')
            ->where('h.formule = :formule')
            ->setParameter('formule', $formule)
            ->orderBy('h.dateDebut', 'DESC')
            ->addOrderBy('h.id', 'DESC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Nombre de changements de montant enregistrés pour une formule, paliers
     * compris. Une formule qui n'a jamais bougé compte autant de lignes que
     * de montants distincts créés.
     */
    public function compterPour(Formule $formule): int
    {
        return (int) $this->createQueryBuilder('h')
            ->select('COUNT(h.id)')
            ->where('h.formule = :formule')
            ->setParameter('formule', $formule)
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }
}
