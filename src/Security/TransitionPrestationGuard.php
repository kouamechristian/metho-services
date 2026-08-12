<?php

namespace App\Security;

use App\Entity\Prestation;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Workflow\Event\GuardEvent;

/**
 * Adosse chaque transition de la machine à états `prestation` à une
 * habilitation.
 *
 * Comme pour le pôle Marché, passer par le guard rend la transition
 * réellement impossible d'où qu'elle soit déclenchée, et retire le bouton
 * correspondant de la vue de suivi.
 */
#[AsEventListener(event: 'workflow.prestation.guard')]
final class TransitionPrestationGuard
{
    /**
     * @var array<string, string>
     */
    private const HABILITATIONS = [
        'confirmer' => Permission::PRESTATION_CONFIRMER,
        'planifier' => Permission::PRESTATION_PLANIFIER,
        'demarrer_realisation' => Permission::PRESTATION_REALISER,
        'livrer' => Permission::PRESTATION_REALISER,
        'facturer' => Permission::PRESTATION_FACTURER,
        'annuler' => Permission::PRESTATION_ANNULER,
    ];

    public function __construct(private readonly Security $security)
    {
    }

    public function __invoke(GuardEvent $event): void
    {
        $prestation = $event->getSubject();

        if (!$prestation instanceof Prestation) {
            return;
        }

        $transition = $event->getTransition()->getName();
        $habilitation = self::HABILITATIONS[$transition] ?? null;

        if (null !== $habilitation && !$this->security->isGranted($habilitation, $prestation)) {
            $event->setBlocked(true, sprintf(
                'Habilitation %s requise pour cette opération.',
                $habilitation,
            ));
        }

        // Une prestation ne peut être déclarée livrée que si tous ses
        // livrables ont effectivement été remis : la règle métier compte
        // autant que l'habilitation.
        if ('livrer' === $transition && !$prestation->tousLivrablesRemis()) {
            $event->setBlocked(true, $prestation->getLivrables()->isEmpty()
                ? 'Aucun livrable n\'a été enregistré pour cette prestation.'
                : 'Tous les livrables doivent être remis avant de déclarer la prestation livrée.');
        }
    }
}
