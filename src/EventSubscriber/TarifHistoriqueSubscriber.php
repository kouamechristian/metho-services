<?php

namespace App\EventSubscriber;

use App\Entity\Formule;
use App\Entity\PalierTarifaire;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Historise automatiquement tout montant appliqué par l'agence.
 *
 * À la création d'une formule ou d'un palier, une période s'ouvre. À chaque
 * changement de montant, la période courante est close à l'instant présent et
 * une nouvelle s'ouvre. La table tarif_historique conserve ainsi la
 * chronologie complète des prix, sans que le code appelant ait à y penser.
 *
 * Comme pour AuditSubscriber, l'écriture se fait par requêtes directes en
 * postFlush : les identifiants des objets créés sont alors connus, et le
 * journal reste indépendant du contenu de l'UnitOfWork.
 *
 * Attention : un UPDATE en DQL ou en SQL direct sur les montants ne déclenche
 * aucun événement Doctrine et échapperait donc à l'historisation.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class TarifHistoriqueSubscriber
{
    /**
     * @var list<array{objet: Formule|PalierTarifaire, montant: int}>
     */
    private array $enAttente = [];

    public function onFlush(OnFlushEventArgs $args): void
    {
        $uow = $args->getObjectManager()->getUnitOfWork();

        foreach ($uow->getScheduledEntityInsertions() as $entite) {
            if ($this->estTarifiable($entite)) {
                $this->enAttente[] = ['objet' => $entite, 'montant' => (int) $entite->getMontant()];
            }
        }

        foreach ($uow->getScheduledEntityUpdates() as $entite) {
            if (!$this->estTarifiable($entite)) {
                continue;
            }

            $changeSet = $uow->getEntityChangeSet($entite);

            // Seul un changement de montant ouvre une nouvelle période : ni le
            // libellé, ni les bornes, ni l'activation ne touchent au prix.
            if (!isset($changeSet['montant'])) {
                continue;
            }

            $this->enAttente[] = ['objet' => $entite, 'montant' => (int) $changeSet['montant'][1]];
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        if ([] === $this->enAttente) {
            return;
        }

        $enAttente = $this->enAttente;
        $this->enAttente = [];

        $em = $args->getObjectManager();
        $connexion = $em->getConnection();
        $maintenant = new \DateTimeImmutable();

        foreach ($enAttente as $entree) {
            [$formuleId, $palierId] = $this->references($em, $entree['objet']);

            if (null === $formuleId) {
                continue;
            }

            $this->cloturerPeriodeCourante($connexion, $formuleId, $palierId, $maintenant);
            $this->ouvrirPeriode($connexion, $formuleId, $palierId, $entree['montant'], $maintenant);
        }
    }

    /**
     * @phpstan-assert-if-true Formule|PalierTarifaire $entite
     */
    private function estTarifiable(object $entite): bool
    {
        return $entite instanceof Formule || $entite instanceof PalierTarifaire;
    }

    /**
     * @return array{0: ?int, 1: ?int} identifiants formule et palier
     */
    private function references(EntityManagerInterface $em, Formule|PalierTarifaire $objet): array
    {
        if ($objet instanceof Formule) {
            return [$objet->getId(), null];
        }

        return [$objet->getFormule()?->getId(), $objet->getId()];
    }

    private function cloturerPeriodeCourante(
        Connection $connexion,
        int $formuleId,
        ?int $palierId,
        \DateTimeImmutable $maintenant,
    ): void {
        $sql = 'UPDATE tarif_historique SET date_fin = :fin
                WHERE formule_id = :formule AND date_fin IS NULL AND palier_id '
            .(null === $palierId ? 'IS NULL' : '= :palier');

        $parametres = ['fin' => $maintenant, 'formule' => $formuleId];
        $types = ['fin' => Types::DATETIME_IMMUTABLE];

        if (null !== $palierId) {
            $parametres['palier'] = $palierId;
        }

        $connexion->executeStatement($sql, $parametres, $types);
    }

    private function ouvrirPeriode(
        Connection $connexion,
        int $formuleId,
        ?int $palierId,
        int $montant,
        \DateTimeImmutable $maintenant,
    ): void {
        $connexion->insert('tarif_historique', [
            'formule_id' => $formuleId,
            'palier_id' => $palierId,
            'montant' => $montant,
            'date_debut' => $maintenant,
            'date_fin' => null,
        ], [
            'date_debut' => Types::DATETIME_IMMUTABLE,
            'date_fin' => Types::DATETIME_IMMUTABLE,
        ]);
    }
}
