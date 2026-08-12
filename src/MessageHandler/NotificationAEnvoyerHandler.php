<?php

namespace App\MessageHandler;

use App\Entity\CommandeMarche;
use App\Entity\Prestation;
use App\Entity\Reservation;
use App\Message\NotificationAEnvoyer;
use App\Notification\ServiceNotifications;
use App\Repository\CommandeMarcheRepository;
use App\Repository\PrestationRepository;
use App\Repository\ReservationRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Envoie la notification, hors de la requête qui l'a déclenchée.
 *
 * Le dossier est **rechargé depuis la base** : entre la mise en file et le
 * traitement, il a pu changer — une commande annulée dans la foulée, un agent
 * réaffecté. Notifier d'après l'état au moment de la transition annoncerait
 * quelque chose qui n'est déjà plus vrai.
 */
#[AsMessageHandler]
final class NotificationAEnvoyerHandler
{
    public function __construct(
        private readonly ServiceNotifications $notifications,
        private readonly CommandeMarcheRepository $commandes,
        private readonly PrestationRepository $prestations,
        private readonly ReservationRepository $reservations,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(NotificationAEnvoyer $ordre): void
    {
        $dossier = $this->recharger($ordre->pole, $ordre->dossierId);

        if (null === $dossier) {
            // Dossier supprimé entre-temps. Rien à notifier, et surtout rien
            // à faire échouer : relancer indéfiniment un message dont le sujet
            // n'existe plus remplirait la file de morts.
            $this->logger->info('Notification abandonnée : dossier {pole} n°{id} introuvable.', [
                'pole' => $ordre->pole,
                'id' => $ordre->dossierId,
            ]);

            return;
        }

        if ($ordre->evenement->viseLAgent()) {
            $this->notifications->avertirLAgent(
                $this->agentDe($dossier),
                $ordre->evenement,
                $ordre->pole,
                $ordre->dossierId,
            );

            return;
        }

        $this->notifications->avertirLeClient(
            $dossier->getClient(),
            $ordre->evenement,
            $ordre->pole,
            $ordre->dossierId,
        );
    }

    private function recharger(string $pole, int $id): CommandeMarche|Prestation|Reservation|null
    {
        return match ($pole) {
            'marche' => $this->commandes->find($id),
            'prestation' => $this->prestations->find($id),
            'location' => $this->reservations->find($id),
            default => null,
        };
    }

    private function agentDe(object $dossier): ?\App\Entity\Agent
    {
        return match (true) {
            $dossier instanceof CommandeMarche => $dossier->getAgentCollecteur(),
            $dossier instanceof Prestation => $dossier->getAgentAffecte(),
            $dossier instanceof Reservation => $dossier->getChauffeur(),
            default => null,
        };
    }
}
