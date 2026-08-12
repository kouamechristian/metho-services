<?php

namespace App\Repository;

use App\Entity\Agent;
use App\Entity\User;
use App\Enum\Disponibilite;
use App\Enum\TypeAgent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Agent>
 */
class AgentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Agent::class);
    }

    public function save(Agent $agent, bool $flush = true): void
    {
        $this->getEntityManager()->persist($agent);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function findOneByUser(User $user): ?Agent
    {
        return $this->findOneBy(['user' => $user]);
    }

    /**
     * Agents affectables : disponibles et dont le compte est toujours actif.
     *
     * @return list<Agent>
     */
    public function findAffectables(?TypeAgent $type = null): array
    {
        $qb = $this->createQueryBuilder('a')
            ->innerJoin('a.user', 'u')
            ->addSelect('u')
            ->where('a.disponibilite = :disponible')
            ->andWhere('u.actif = true')
            ->setParameter('disponible', Disponibilite::DISPONIBLE)
            ->orderBy('u.nom', 'ASC')
            ->addOrderBy('u.prenom', 'ASC')
        ;

        if (null !== $type) {
            $qb->andWhere('a.type = :type')->setParameter('type', $type);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * @return list<Agent>
     */
    public function findByType(TypeAgent $type): array
    {
        return $this->createQueryBuilder('a')
            ->innerJoin('a.user', 'u')
            ->addSelect('u')
            ->where('a.type = :type')
            ->setParameter('type', $type)
            ->orderBy('u.nom', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }
}
