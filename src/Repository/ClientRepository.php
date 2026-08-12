<?php

namespace App\Repository;

use App\Entity\Client;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Client>
 */
class ClientRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Client::class);
    }

    public function save(Client $client, bool $flush = true): void
    {
        $this->getEntityManager()->persist($client);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Fiche client rattachée à un compte de connexion, pour l'espace client.
     */
    public function findOneByUser(User $user): ?Client
    {
        return $this->findOneBy(['user' => $user]);
    }

    /**
     * Fiche portant ce numéro de téléphone, chiffres seuls.
     *
     * La comparaison ignore la mise en forme : « +225 07 00 00 00 00 » et
     * « 0700000000 » désignent le même abonné, et un client ne saisit jamais
     * son numéro deux fois de la même façon. Le filtrage se fait en PHP faute
     * de fonction SQL portable pour ne garder que les chiffres ; le volume
     * d'une agence s'en accommode, et un index sur le numéro brut n'aiderait
     * de toute façon pas une comparaison normalisée.
     */
    public function findOneParTelephone(string $chiffres): ?Client
    {
        if ('' === $chiffres) {
            return null;
        }

        // Les quatre derniers chiffres restreignent d'abord la recherche en
        // base ; la comparaison exacte est faite ensuite.
        $fin = substr($chiffres, -4);

        /** @var list<Client> $candidats */
        $candidats = $this->createQueryBuilder('c')
            ->innerJoin('c.telephones', 't')->addSelect('t')
            ->where('t.numero LIKE :fin')
            ->setParameter('fin', '%'.$fin)
            ->getQuery()
            ->getResult()
        ;

        foreach ($candidats as $client) {
            foreach ($client->getTelephones() as $telephone) {
                if (preg_replace('/[^0-9]/', '', (string) $telephone->getNumero()) === $chiffres) {
                    return $client;
                }
            }
        }

        return null;
    }

    /**
     * Recherche par nom ou par numéro de téléphone — la recherche par numéro
     * est la plus fréquente à l'accueil et au standard.
     *
     * @return list<Client>
     */
    public function rechercher(string $terme, int $limite = 50): array
    {
        $terme = trim($terme);

        if ('' === $terme) {
            return [];
        }

        return $this->createQueryBuilder('c')
            ->leftJoin('c.telephones', 't')
            ->addSelect('t')
            ->where('c.nom LIKE :terme')
            ->orWhere('t.numero LIKE :terme')
            ->setParameter('terme', '%'.$terme.'%')
            ->orderBy('c.nom', 'ASC')
            ->setMaxResults($limite)
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Clients ne disposant d'aucun compte de connexion.
     *
     * @return list<Client>
     */
    public function findSansCompte(): array
    {
        return $this->createQueryBuilder('c')
            ->where('c.user IS NULL')
            ->orderBy('c.nom', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }
}
