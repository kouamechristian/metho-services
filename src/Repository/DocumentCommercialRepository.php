<?php

namespace App\Repository;

use App\Entity\Client;
use App\Entity\CommandeMarche;
use App\Entity\DocumentCommercial;
use App\Entity\Prestation;
use App\Entity\Reglable;
use App\Entity\Reservation;
use App\Enum\TypeDocument;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DocumentCommercial>
 */
class DocumentCommercialRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DocumentCommercial::class);
    }

    public function save(DocumentCommercial $document, bool $flush = true): void
    {
        $this->getEntityManager()->persist($document);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Documents émis pour un dossier, du plus récent au plus ancien.
     *
     * @return list<DocumentCommercial>
     */
    public function findPourReglable(Reglable $reglable, ?TypeDocument $type = null): array
    {
        if (null === $reglable->getId()) {
            return [];
        }

        $qb = $this->createQueryBuilder('d')
            ->orderBy('d.dateEmission', 'DESC')
            ->addOrderBy('d.id', 'DESC')
        ;

        $colonne = match (true) {
            $reglable instanceof CommandeMarche => 'commandeMarche',
            $reglable instanceof Prestation => 'prestation',
            $reglable instanceof Reservation => 'reservation',
            default => throw new \InvalidArgumentException(sprintf(
                'Aucun rattachement de document ne correspond à un %s.',
                get_debug_type($reglable),
            )),
        };

        $qb->andWhere(sprintf('d.%s = :dossier', $colonne))->setParameter('dossier', $reglable);

        if (null !== $type) {
            $qb->andWhere('d.type = :type')->setParameter('type', $type);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * @return list<DocumentCommercial>
     */
    public function findPourClient(Client $client): array
    {
        return $this->createQueryBuilder('d')
            ->where('d.client = :client')
            ->setParameter('client', $client)
            ->orderBy('d.dateEmission', 'DESC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Registre des documents émis, filtrable — la vue du comptable.
     *
     * @return list<DocumentCommercial>
     */
    public function findPourRegistre(?TypeDocument $type = null, ?int $annee = null): array
    {
        $qb = $this->avecDossiers()
            ->orderBy('d.dateEmission', 'DESC')
            ->addOrderBy('d.id', 'DESC')
        ;

        if (null !== $type) {
            $qb->andWhere('d.type = :type')->setParameter('type', $type);
        }

        if (null !== $annee) {
            $qb->andWhere('d.numero LIKE :serie')->setParameter('serie', '%-'.$annee.'-%');
        }

        return $qb->getQuery()->getResult();
    }

    public function findOneParNumero(string $numero): ?DocumentCommercial
    {
        return $this->findOneBy(['numero' => $numero]);
    }

    private function avecDossiers(): QueryBuilder
    {
        return $this->createQueryBuilder('d')
            ->leftJoin('d.client', 'c')->addSelect('c')
        ;
    }
}
