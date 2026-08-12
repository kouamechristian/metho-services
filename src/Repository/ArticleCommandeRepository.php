<?php

namespace App\Repository;

use App\Entity\ArticleCommande;
use App\Entity\CommandeMarche;
use App\Entity\DepenseMarche;
use App\Enum\StatutArticle;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ArticleCommande>
 */
class ArticleCommandeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ArticleCommande::class);
    }

    public function save(ArticleCommande $article, bool $flush = true): void
    {
        $this->getEntityManager()->persist($article);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(ArticleCommande $article, bool $flush = true): void
    {
        $this->getEntityManager()->remove($article);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Articles d'une commande qui n'ont pas encore de dépense rattachée.
     *
     * C'est la liste que propose le formulaire de saisie d'une dépense : on
     * n'offre pas de solder deux fois le même article, et le lien étant
     * unique en base, l'offrir mènerait à une erreur d'écriture.
     *
     * « Introuvable » reste dans la liste : un article déclaré absent au
     * premier marché peut être trouvé au second.
     *
     * @return list<ArticleCommande>
     */
    public function findADepenser(CommandeMarche $commande): array
    {
        return $this->createQueryBuilder('a')
            ->where('a.commande = :commande')
            ->andWhere('a.depense IS NULL')
            ->setParameter('commande', $commande)
            ->orderBy('a.id', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * L'article que cette dépense a soldé, s'il y en a un.
     *
     * Le lien est unidirectionnel — l'article pointe vers la dépense, jamais
     * l'inverse : la dépense reste la seule source du bilan et n'a pas à
     * connaître ce qui s'y rattache. Le revers est qu'on ne peut pas remonter
     * depuis la dépense sans requête ; c'est ce que fait cette méthode.
     */
    public function findParDepense(DepenseMarche $depense): ?ArticleCommande
    {
        return $this->findOneBy(['depense' => $depense]);
    }

    /**
     * Estimation totale d'une commande, calculée en base.
     *
     * **Prévision, jamais un montant dû** : elle n'entre dans aucun bilan.
     * L'arithmétique de l'argent vit dans MarcheFinanceService, à partir des
     * seules dépenses (voir docs/finance-marche.md).
     */
    public function estimationPourCommande(CommandeMarche $commande): int
    {
        return (int) $this->createQueryBuilder('a')
            ->select('COALESCE(SUM(a.quantite * a.prixUnitaireEstime), 0)')
            ->where('a.commande = :commande')
            ->andWhere('a.prixUnitaireEstime IS NOT NULL')
            ->andWhere('a.statut != :introuvable')
            ->setParameter('commande', $commande)
            ->setParameter('introuvable', StatutArticle::INTROUVABLE->value)
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }
}
