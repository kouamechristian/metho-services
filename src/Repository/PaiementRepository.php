<?php

namespace App\Repository;

use App\Entity\Client;
use App\Entity\CommandeMarche;
use App\Entity\Paiement;
use App\Entity\Prestation;
use App\Entity\Reglable;
use App\Entity\Reservation;
use App\Enum\MoyenPaiement;
use App\Enum\StatutPaiement;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Paiement>
 */
class PaiementRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Paiement::class);
    }

    public function save(Paiement $paiement, bool $flush = true): void
    {
        $this->getEntityManager()->persist($paiement);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(Paiement $paiement, bool $flush = true): void
    {
        $this->getEntityManager()->remove($paiement);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Règlements d'un dossier, du plus ancien au plus récent — l'ordre dans
     * lequel se lit un échéancier.
     *
     * @return list<Paiement>
     */
    public function findPourReglable(Reglable $reglable): array
    {
        $qb = $this->createQueryBuilder('p')
            ->orderBy('p.date', 'ASC')
            ->addOrderBy('p.id', 'ASC')
        ;

        return $this->restreindreAuReglable($qb, $reglable)->getQuery()->getResult();
    }

    /**
     * Tous les règlements d'un client, tous pôles confondus.
     *
     * Le client n'est pas porté par le paiement mais par le dossier : la
     * requête passe donc par les trois rattachements. C'est le prix du
     * polymorphisme par colonnes — payé une fois ici, jamais par les
     * appelants.
     *
     * @return list<Paiement>
     */
    public function findPourClient(Client $client): array
    {
        return $this->avecDossiers()
            ->where('cm.client = :client OR pr.client = :client OR re.client = :client')
            ->setParameter('client', $client)
            ->orderBy('p.date', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Somme des règlements d'un dossier pour un statut donné.
     *
     * Agrégation faite en base : le suivi n'a pas besoin de charger les
     * paiements pour en connaître le total.
     */
    public function totalPour(Reglable $reglable, StatutPaiement $statut = StatutPaiement::CONFIRME): int
    {
        $qb = $this->createQueryBuilder('p')
            ->select('COALESCE(SUM(p.montant), 0)')
            ->andWhere('p.statut = :statut')
            ->setParameter('statut', $statut)
        ;

        return (int) $this->restreindreAuReglable($qb, $reglable)->getQuery()->getSingleScalarResult();
    }

    /**
     * Règlements en attente de confirmation, les plus anciens d'abord : la
     * file de travail du comptable.
     *
     * @return list<Paiement>
     */
    public function findEnAttente(): array
    {
        return $this->avecDossiers()
            ->where('p.statut = :statut')
            ->setParameter('statut', StatutPaiement::EN_ATTENTE)
            ->orderBy('p.date', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Recherche par référence d'opérateur — le geste du rapprochement
     * bancaire, quand un relevé mentionne une transaction.
     */
    public function findOneParReference(MoyenPaiement $moyen, string $reference): ?Paiement
    {
        return $this->findOneBy([
            'moyen' => $moyen,
            'referenceTransaction' => trim($reference),
        ]);
    }

    /**
     * Encaissements confirmés sur une période, pour le rapport de caisse.
     *
     * @return list<Paiement>
     */
    public function findEncaissesEntre(\DateTimeImmutable $du, \DateTimeImmutable $au): array
    {
        return $this->avecDossiers()
            ->where('p.statut = :confirme')
            ->andWhere('p.date >= :du')
            ->andWhere('p.date < :au')
            ->setParameter('confirme', StatutPaiement::CONFIRME)
            ->setParameter('du', $du)
            ->setParameter('au', $au)
            ->orderBy('p.date', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Répartition des encaissements confirmés par moyen de paiement, pour le
     * tableau de bord.
     *
     * @return array<string, int> valeur du moyen => somme encaissée
     */
    public function totauxParMoyen(): array
    {
        $totaux = array_fill_keys(array_column(MoyenPaiement::cases(), 'value'), 0);

        /** @var list<array{moyen: MoyenPaiement, total: string}> $lignes */
        $lignes = $this->createQueryBuilder('p')
            ->select('p.moyen AS moyen', 'SUM(p.montant) AS total')
            ->where('p.statut = :confirme')
            ->setParameter('confirme', StatutPaiement::CONFIRME)
            ->groupBy('p.moyen')
            ->getQuery()
            ->getResult()
        ;

        foreach ($lignes as $ligne) {
            $moyen = $ligne['moyen'];
            $totaux[$moyen instanceof MoyenPaiement ? $moyen->value : (string) $moyen] = (int) $ligne['total'];
        }

        return $totaux;
    }

    /**
     * Restreint une requête au dossier visé, sur la seule colonne qui le
     * concerne. Un dossier non encore persisté n'a aucun règlement : la
     * requête est alors rendue vide plutôt que d'échouer.
     */
    private function restreindreAuReglable(QueryBuilder $qb, Reglable $reglable): QueryBuilder
    {
        if (null === $reglable->getId()) {
            return $qb->andWhere('1 = 0');
        }

        $colonne = match (true) {
            $reglable instanceof CommandeMarche => 'commandeMarche',
            $reglable instanceof Prestation => 'prestation',
            $reglable instanceof Reservation => 'reservation',
            default => throw new \InvalidArgumentException(sprintf(
                'Aucun rattachement de paiement ne correspond à un %s.',
                get_debug_type($reglable),
            )),
        };

        return $qb
            ->andWhere(sprintf('p.%s = :reglable', $colonne))
            ->setParameter('reglable', $reglable)
        ;
    }

    private function avecDossiers(): QueryBuilder
    {
        return $this->createQueryBuilder('p')
            ->leftJoin('p.commandeMarche', 'cm')->addSelect('cm')
            ->leftJoin('p.prestation', 'pr')->addSelect('pr')
            ->leftJoin('p.reservation', 're')->addSelect('re')
        ;
    }
}
