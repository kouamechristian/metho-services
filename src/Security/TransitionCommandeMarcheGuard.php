<?php

namespace App\Security;

use App\Entity\CommandeMarche;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Workflow\Event\GuardEvent;

/**
 * Adosse chaque transition de la machine à états `commande_marche` à une
 * habilitation.
 *
 * Passer par le guard plutôt que par un simple contrôle dans le contrôleur a
 * deux effets : la transition devient réellement impossible d'où qu'elle soit
 * déclenchée, et `getEnabledTransitions()` cesse de la proposer — les boutons
 * de la vue de suivi reflètent donc exactement ce que l'utilisateur a le
 * droit de faire.
 */
#[AsEventListener(event: 'workflow.commande_marche.guard')]
final class TransitionCommandeMarcheGuard
{
    /**
     * Habilitation requise par transition.
     *
     * @var array<string, string>
     */
    private const HABILITATIONS = [
        'enregistrer_paiement' => Permission::MARCHE_COMMANDE_PAYER,
        'affecter_collecteur' => Permission::MARCHE_COMMANDE_AFFECTER,
        'demarrer_course' => Permission::MARCHE_COMMANDE_EXECUTER,
        'terminer_achats' => Permission::MARCHE_COMMANDE_EXECUTER,
        'partir_en_livraison' => Permission::MARCHE_COMMANDE_EXECUTER,
        'livrer' => Permission::MARCHE_COMMANDE_EXECUTER,
        'annuler' => Permission::MARCHE_COMMANDE_ANNULER,
    ];

    public function __construct(private readonly Security $security)
    {
    }

    public function __invoke(GuardEvent $event): void
    {
        $commande = $event->getSubject();

        if (!$commande instanceof CommandeMarche) {
            return;
        }

        $transition = $event->getTransition()->getName();
        $habilitation = self::HABILITATIONS[$transition] ?? null;

        if (null === $habilitation) {
            return;
        }

        // La commande est passée en sujet : c'est ce qui permet au collecteur
        // affecté d'exécuter la sienne sans obtenir de droit sur les autres.
        if (!$this->security->isGranted($habilitation, $commande)) {
            $event->setBlocked(true, sprintf(
                'Habilitation %s requise pour cette opération.',
                $habilitation,
            ));
        }
    }
}
