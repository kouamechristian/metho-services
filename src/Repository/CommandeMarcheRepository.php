<?php

namespace App\Repository;

use App\Entity\Agent;
use App\Entity\Client;
use App\Entity\CommandeMarche;
use App\Enum\StatutCommandeMarche;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CommandeMarche>
 */
class CommandeMarcheRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CommandeMarche::class);
    }

    public function save(CommandeMarche $commande, bool $flush = true): void
    {
        $this->getEntityManager()->persist($commande);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Commandes en attente de traitement, de la plus ancienne à la plus
     * récente : c'est l'ordre dans lequel elles doivent être affectées.
     *
     * @return list<CommandeMarche>
     */
    public function findAAffecter(): array
    {
        return $this->createQueryBuilder('c')
            ->leftJoin('c.client', 'cl')->addSelect('cl')
            ->where('c.statut = :statut')
            ->setParameter('statut', StatutCommandeMarche::PAYEE)
            ->orderBy('c.dateCommande', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Commandes en cours d'un collecteur — sa feuille de route du jour.
     *
     * @return list<CommandeMarche>
     */
    public function findEnCoursPourAgent(Agent $agent): array
    {
        return $this->createQueryBuilder('c')
            ->leftJoin('c.client', 'cl')->addSelect('cl')
            ->where('c.agentCollecteur = :agent')
            ->andWhere('c.statut NOT IN (:termines)')
            ->setParameter('agent', $agent)
            ->setParameter('termines', [StatutCommandeMarche::LIVREE, StatutCommandeMarche::ANNULEE])
            ->orderBy('c.dateCommande', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * @return list<CommandeMarche>
     */
    public function findPourClient(Client $client): array
    {
        return $this->createQueryBuilder('c')
            ->leftJoin('c.depenses', 'd')->addSelect('d')
            ->where('c.client = :client')
            ->setParameter('client', $client)
            ->orderBy('c.dateCommande', 'DESC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Liste de suivi du back office : commandes et dépenses en une requête,
     * afin que le calcul des bilans n'en déclenche pas une par commande.
     *
     * @return list<CommandeMarche>
     */
    public function findPourSuivi(?StatutCommandeMarche $statut = null): array
    {
        $qb = $this->createQueryBuilder('c')
            ->leftJoin('c.client', 'cl')->addSelect('cl')
            ->leftJoin('c.depenses', 'd')->addSelect('d')
            ->leftJoin('c.agentCollecteur', 'a')->addSelect('a')
            ->leftJoin('a.user', 'u')->addSelect('u')
            ->orderBy('c.dateCommande', 'DESC')
        ;

        if (null !== $statut) {
            $qb->where('c.statut = :statut')->setParameter('statut', $statut);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Répartition des commandes par statut, pour le tableau de bord.
     *
     * @return array<string, int> valeur du statut => nombre de commandes
     */
    /**
     * Commandes engagées sur une période, dépenses comprises.
     *
     * La date retenue est celle de la **commande** : c'est le moment où
     * l'agence s'engage, et donc celui qui rattache l'affaire à un exercice.
     * La livraison peut intervenir bien plus tard, parfois l'année suivante.
     *
     * @return list<CommandeMarche>
     */
    public function findEntre(\DateTimeImmutable $du, \DateTimeImmutable $au): array
    {
        return $this->createQueryBuilder('c')
            ->leftJoin('c.depenses', 'd')->addSelect('d')
            ->leftJoin('c.agentCollecteur', 'a')->addSelect('a')
            ->leftJoin('a.user', 'u')->addSelect('u')
            ->where('c.dateCommande >= :du')
            ->andWhere('c.dateCommande < :au')
            ->setParameter('du', $du)
            ->setParameter('au', $au)
            ->orderBy('c.dateCommande', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    public function compterParStatut(): array
    {
        $lignes = $this->createQueryBuilder('c')
            ->select('c.statut AS statut', 'COUNT(c.id) AS total')
            ->groupBy('c.statut')
            ->getQuery()
            ->getArrayResult()
        ;

        $repartition = [];

        foreach ($lignes as $ligne) {
            $statut = $ligne['statut'];
            $repartition[$statut instanceof StatutCommandeMarche ? $statut->value : (string) $statut] = (int) $ligne['total'];
        }

        return $repartition;
    }
}
