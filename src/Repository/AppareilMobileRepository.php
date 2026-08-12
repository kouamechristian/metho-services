<?php

namespace App\Repository;

use App\Entity\AppareilMobile;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AppareilMobile>
 */
class AppareilMobileRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AppareilMobile::class);
    }

    public function save(AppareilMobile $appareil, bool $vider = true): void
    {
        $this->getEntityManager()->persist($appareil);

        if ($vider) {
            $this->getEntityManager()->flush();
        }
    }

    public function supprimer(AppareilMobile $appareil): void
    {
        $this->getEntityManager()->remove($appareil);
        $this->getEntityManager()->flush();
    }

    public function findParJeton(string $jeton): ?AppareilMobile
    {
        return $this->findOneBy(['jeton' => $jeton]);
    }

    /**
     * Appareils d'un compte.
     *
     * @return list<AppareilMobile>
     */
    public function findPourUtilisateur(User $user): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.user = :user')
            ->setParameter('user', $user)
            ->orderBy('a.dateDerniereActivite', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Jetons à qui adresser une notification.
     *
     * @return list<string>
     */
    public function jetonsDe(User $user): array
    {
        $lignes = $this->createQueryBuilder('a')
            ->select('a.jeton')
            ->andWhere('a.user = :user')
            ->setParameter('user', $user)
            ->getQuery()
            ->getScalarResult();

        return array_map(static fn (array $ligne): string => $ligne['jeton'], $lignes);
    }

    /**
     * Enregistre un jeton pour un compte.
     *
     * ─────────────────────────────────────────────────────────────────────
     *  LE CAS QUI COMPTE : LE TÉLÉPHONE QUI CHANGE DE MAIN
     *
     *  Si le jeton est déjà connu pour **un autre compte**, il est réattribué
     *  plutôt que dupliqué. Sans cela, le nouvel utilisateur recevrait les
     *  notifications du précédent — une fuite de données réelle, et sur un
     *  écran verrouillé, visible de qui passe.
     * ─────────────────────────────────────────────────────────────────────
     */
    public function enregistrer(
        User $user,
        string $jeton,
        string $plateforme = 'android',
        ?string $modele = null,
    ): AppareilMobile {
        $appareil = $this->findParJeton($jeton) ?? new AppareilMobile($user, $jeton);

        $appareil
            ->setUser($user)
            ->setPlateforme($plateforme)
            ->setModele($modele)
            ->marquerActif()
        ;

        $this->save($appareil);

        return $appareil;
    }

    /**
     * Retire un jeton, quel qu'en soit le propriétaire.
     *
     * Appelé à la déconnexion, et quand Firebase répond `UNREGISTERED` :
     * l'appareil a désinstallé l'application ou son jeton est mort. Le garder
     * ne servirait qu'à échouer indéfiniment.
     */
    public function oublier(string $jeton): void
    {
        $appareil = $this->findParJeton($jeton);

        if (null !== $appareil) {
            $this->supprimer($appareil);
        }
    }

    /**
     * Purge les appareils silencieux depuis trop longtemps.
     *
     * @return int nombre de lignes supprimées
     */
    public function purger(\DateInterval $inactiviteMaximale): int
    {
        return (int) $this->createQueryBuilder('a')
            ->delete()
            ->andWhere('a.dateDerniereActivite < :limite')
            ->setParameter('limite', (new \DateTimeImmutable())->sub($inactiviteMaximale))
            ->getQuery()
            ->execute();
    }
}
