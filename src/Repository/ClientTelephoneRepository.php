<?php

namespace App\Repository;

use App\Entity\ClientTelephone;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ClientTelephone>
 */
class ClientTelephoneRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ClientTelephone::class);
    }

    /**
     * Numéros correspondant exactement à celui recherché. Plusieurs clients
     * peuvent partager un numéro (foyer, structure) : la méthode renvoie donc
     * une liste.
     *
     * @return list<ClientTelephone>
     */
    public function findByNumero(string $numero): array
    {
        return $this->createQueryBuilder('t')
            ->leftJoin('t.client', 'c')
            ->addSelect('c')
            ->where('t.numero = :numero')
            ->setParameter('numero', trim($numero))
            ->getQuery()
            ->getResult()
        ;
    }
}
