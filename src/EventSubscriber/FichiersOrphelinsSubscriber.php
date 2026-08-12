<?php

namespace App\EventSubscriber;

use App\Entity\DepenseMarche;
use App\Entity\Livrable;
use App\Service\StockageFichiers;
use App\Service\StockageJustificatifs;
use App\Service\StockageLivrables;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Events;

/**
 * Supprime les fichiers dont l'entité porteuse vient de disparaître :
 * photos de reçus des dépenses Marché, fichiers des livrables de prestation.
 *
 * Sans cela, ils s'accumuleraient indéfiniment sans plus être référencés. Le
 * nettoyage est branché sur Doctrine plutôt que sur les contrôleurs, afin de
 * couvrir aussi les suppressions en cascade — retirer une commande efface ses
 * dépenses, retirer une prestation efface ses livrables.
 *
 * L'effacement n'a lieu qu'en postFlush, une fois la transaction validée :
 * un flush qui échouerait ne doit pas laisser derrière lui des fichiers
 * détruits alors que les lignes existent toujours.
 *
 * Un DELETE en SQL direct passerait au travers, comme pour la journalisation.
 */
#[AsDoctrineListener(event: Events::postRemove)]
#[AsDoctrineListener(event: Events::postFlush)]
final class FichiersOrphelinsSubscriber
{
    /**
     * Chemins en attente d'effacement, groupés par service de stockage.
     *
     * @var array<string, list<string>>
     */
    private array $aSupprimer = [];

    public function __construct(
        private readonly StockageJustificatifs $justificatifs,
        private readonly StockageLivrables $livrables,
    ) {
    }

    public function postRemove(PostRemoveEventArgs $args): void
    {
        $entite = $args->getObject();

        if ($entite instanceof DepenseMarche && null !== $chemin = $entite->getJustificatif()) {
            $this->aSupprimer[StockageJustificatifs::class][] = $chemin;

            return;
        }

        if ($entite instanceof Livrable && null !== $chemin = $entite->getFichier()) {
            $this->aSupprimer[StockageLivrables::class][] = $chemin;
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        if ([] === $this->aSupprimer) {
            return;
        }

        $enAttente = $this->aSupprimer;
        $this->aSupprimer = [];

        foreach ($enAttente as $stockage => $chemins) {
            foreach ($chemins as $chemin) {
                $this->stockage($stockage)->supprimer($chemin);
            }
        }
    }

    private function stockage(string $classe): StockageFichiers
    {
        return StockageJustificatifs::class === $classe ? $this->justificatifs : $this->livrables;
    }
}
