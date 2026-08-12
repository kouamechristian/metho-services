<?php

namespace App\EventSubscriber;

use App\Entity\CommandeMarche;
use App\Entity\Prestation;
use App\Entity\Reservation;
use App\Message\NotificationAEnvoyer;
use App\Notification\EvenementNotifiable;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\Event\CompletedEvent;

/**
 * Traduit les transitions de workflow en notifications.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  POURQUOI ICI, ET PAS DANS LES CONTRÔLEURS
 *
 *  Une commande passe « en livraison » depuis trois endroits : le back
 *  office, l'API mobile de l'agent, et un jour peut-être un traitement
 *  automatique. Notifier depuis chaque appelant, c'est garantir qu'un des
 *  trois sera oublié — et que le client ne sera pas prévenu selon le chemin
 *  emprunté.
 *
 *  La machine à états, elle, est le passage obligé. Un seul abonné branché
 *  dessus couvre tous les chemins, présents et à venir.
 *
 *  On écoute `completed` et non `transition` : à ce moment la transition est
 *  faite et le sujet porte son nouvel état. Notifier avant serait annoncer
 *  quelque chose qui peut encore être refusé par un garde.
 * ═════════════════════════════════════════════════════════════════════════
 */
final class NotificationWorkflowSubscriber implements EventSubscriberInterface
{
    /**
     * Transitions qui méritent une notification, par workflow.
     *
     * Tout ce qui n'y figure pas passe en silence. La liste est délibérément
     * courte : voir EvenementNotifiable pour le pourquoi.
     *
     * @var array<string, array<string, EvenementNotifiable>>
     */
    private const DECLENCHEURS = [
        'commande_marche' => [
            'enregistrer_paiement' => EvenementNotifiable::COMMANDE_CONFIRMEE,
            'affecter_collecteur' => EvenementNotifiable::COMMANDE_AFFECTEE,
            'partir_en_livraison' => EvenementNotifiable::COMMANDE_EN_LIVRAISON,
            'livrer' => EvenementNotifiable::COMMANDE_LIVREE,
        ],
        'prestation' => [
            'confirmer' => EvenementNotifiable::PRESTATION_CONFIRMEE,
            'livrer' => EvenementNotifiable::PRESTATION_LIVREE,
        ],
        'reservation' => [
            'confirmer' => EvenementNotifiable::RESERVATION_CONFIRMEE,
        ],
    ];

    /**
     * Transitions qui avertissent **aussi** l'agent affecté.
     *
     * L'affectation est le seul moment où l'agent doit être dérangé : c'est
     * là qu'un travail lui échoit. La suite, c'est lui qui la déclenche.
     *
     * @var array<string, array<string, EvenementNotifiable>>
     */
    private const DECLENCHEURS_AGENT = [
        'commande_marche' => [
            'affecter_collecteur' => EvenementNotifiable::MISSION_AFFECTEE,
        ],
        'reservation' => [
            'confirmer' => EvenementNotifiable::COURSE_AFFECTEE,
        ],
    ];

    public function __construct(private readonly MessageBusInterface $bus)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'workflow.commande_marche.completed' => 'surTransition',
            'workflow.prestation.completed' => 'surTransition',
            'workflow.reservation.completed' => 'surTransition',
        ];
    }

    public function surTransition(CompletedEvent $evenement): void
    {
        $sujet = $evenement->getSubject();
        $pole = $this->poleDe($sujet);
        $workflow = $evenement->getWorkflowName();
        $transition = $evenement->getTransition()?->getName();

        if (null === $pole || null === $transition) {
            return;
        }

        $id = $sujet->getId();

        if (null === $id) {
            return;
        }

        $aNotifier = self::DECLENCHEURS[$workflow][$transition] ?? null;

        if (null !== $aNotifier) {
            $this->mettreEnFile($aNotifier, $pole, $id);
        }

        $pourLAgent = self::DECLENCHEURS_AGENT[$workflow][$transition] ?? null;

        if (null !== $pourLAgent) {
            $this->mettreEnFile($pourLAgent, $pole, $id);
        }
    }

    /**
     * Met l'ordre en file.
     *
     * Aucune exception ne remonte : mettre en file est une opération de
     * confort, et son échec ne doit pas annuler une transition déjà décidée.
     * Le pire cas est une notification perdue, pas un dossier bloqué.
     */
    private function mettreEnFile(
        EvenementNotifiable $evenement,
        string $pole,
        int $dossierId,
    ): void {
        try {
            $this->bus->dispatch(new NotificationAEnvoyer($evenement, $pole, $dossierId));
        } catch (\Throwable) {
            // Volontairement muet ici : le transport journalise déjà, et lever
            // ferait échouer la requête de l'agent.
        }
    }

    private function poleDe(object $sujet): ?string
    {
        return match (true) {
            $sujet instanceof CommandeMarche => 'marche',
            $sujet instanceof Prestation => 'prestation',
            $sujet instanceof Reservation => 'location',
            default => null,
        };
    }
}
