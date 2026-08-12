<?php

namespace App\Repository;

use App\Entity\Agent;
use App\Entity\Client;
use App\Entity\Prestation;
use App\Enum\StatutPrestation;
use App\Enum\TypePrestation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Prestation>
 */
class PrestationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Prestation::class);
    }

    public function save(Prestation $prestation, bool $flush = true): void
    {
        $this->getEntityManager()->persist($prestation);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Liste de suivi : prestations, client, agent et livrables en une requête.
     *
     * @return list<Prestation>
     */
    public function findPourSuivi(?StatutPrestation $statut = null, ?TypePrestation $type = null): array
    {
        $qb = $this->createQueryBuilder('p')
            ->leftJoin('p.client', 'c')->addSelect('c')
            ->leftJoin('p.livrables', 'l')->addSelect('l')
            ->leftJoin('p.agentAffecte', 'a')->addSelect('a')
            ->leftJoin('a.user', 'u')->addSelect('u')
            ->orderBy('p.datePrevue', 'DESC')
            ->addOrderBy('p.id', 'DESC')
        ;

        if (null !== $statut) {
            $qb->andWhere('p.statut = :statut')->setParameter('statut', $statut);
        }

        if (null !== $type) {
            $qb->andWhere('p.type = :type')->setParameter('type', $type);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Interventions planifiées sur une période — le planning de l'agence.
     *
     * @return list<Prestation>
     */
    public function findPlanifieesEntre(\DateTimeImmutable $du, \DateTimeImmutable $au): array
    {
        return $this->createQueryBuilder('p')
            ->leftJoin('p.client', 'c')->addSelect('c')
            ->leftJoin('p.agentAffecte', 'a')->addSelect('a')
            ->where('p.datePrevue >= :du')
            ->andWhere('p.datePrevue < :au')
            ->andWhere('p.statut NOT IN (:exclus)')
            ->setParameter('du', $du)
            ->setParameter('au', $au)
            ->setParameter('exclus', [StatutPrestation::ANNULEE, StatutPrestation::DEVIS])
            ->orderBy('p.datePrevue', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Prestations en cours confiées à un agent.
     *
     * @return list<Prestation>
     */
    public function findEnCoursPourAgent(Agent $agent): array
    {
        return $this->createQueryBuilder('p')
            ->leftJoin('p.client', 'c')->addSelect('c')
            ->where('p.agentAffecte = :agent')
            ->andWhere('p.statut NOT IN (:termines)')
            ->setParameter('agent', $agent)
            ->setParameter('termines', [StatutPrestation::FACTUREE, StatutPrestation::ANNULEE])
            ->orderBy('p.datePrevue', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * @return list<Prestation>
     */
    public function findPourClient(Client $client): array
    {
        return $this->createQueryBuilder('p')
            ->leftJoin('p.livrables', 'l')->addSelect('l')
            ->where('p.client = :client')
            ->setParameter('client', $client)
            ->orderBy('p.dateCreation', 'DESC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Prestations engagées sur une période.
     *
     * La date retenue est celle du **devis** : c'est l'engagement commercial
     * qui rattache l'affaire à un exercice, pas la date d'intervention, qui
     * peut tomber bien plus tard.
     *
     * @return list<Prestation>
     */
    public function findEntre(\DateTimeImmutable $du, \DateTimeImmutable $au): array
    {
        return $this->createQueryBuilder('p')
            ->leftJoin('p.agentAffecte', 'a')->addSelect('a')
            ->leftJoin('a.user', 'u')->addSelect('u')
            ->where('p.dateCreation >= :du')
            ->andWhere('p.dateCreation < :au')
            ->setParameter('du', $du)
            ->setParameter('au', $au)
            ->orderBy('p.dateCreation', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Répartition par statut, pour le tableau de bord.
     *
     * @return array<string, int>
     */
    public function compterParStatut(): array
    {
        $lignes = $this->createQueryBuilder('p')
            ->select('p.statut AS statut', 'COUNT(p.id) AS total')
            ->groupBy('p.statut')
            ->getQuery()
            ->getArrayResult()
        ;

        $repartition = [];

        foreach ($lignes as $ligne) {
            $statut = $ligne['statut'];
            $repartition[$statut instanceof StatutPrestation ? $statut->value : (string) $statut] = (int) $ligne['total'];
        }

        return $repartition;
    }
}
