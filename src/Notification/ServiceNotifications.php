<?php

namespace App\Notification;

use App\Entity\Agent;
use App\Entity\Client;
use App\Repository\AppareilMobileRepository;
use Psr\Log\LoggerInterface;

/**
 * Le point unique par lequel passe toute notification.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  CE QU'IL DÉCIDE, ET CE QU'IL NE DÉCIDE PAS
 *
 *  Il décide **par quel canal** joindre quelqu'un. Il ne décide pas *quand*
 *  notifier : cela vient des transitions de workflow (voir
 *  App\EventSubscriber\NotificationWorkflowSubscriber), et la liste des
 *  événements dignes d'un message vit dans EvenementNotifiable.
 *
 *  La règle d'arbitrage tient en une phrase : **le push d'abord, le SMS
 *  seulement à défaut.** Un client qui a l'application n'a pas besoin d'un
 *  SMS payant pour la même information, et recevoir les deux agace.
 *
 *  Un envoi n'échoue jamais bruyamment. Notifier est un service rendu, pas
 *  une opération métier : une panne de Firebase ne doit pas empêcher un
 *  collecteur de déclarer une livraison.
 * ═════════════════════════════════════════════════════════════════════════
 */
final class ServiceNotifications
{
    /** @var array<string, CanalNotification> */
    private array $canaux = [];

    /**
     * @param iterable<CanalNotification> $canaux collectés par le conteneur
     */
    public function __construct(
        iterable $canaux,
        private readonly AppareilMobileRepository $appareils,
        private readonly LoggerInterface $logger,
    ) {
        foreach ($canaux as $canal) {
            $this->canaux[$canal->nom()] = $canal;
        }
    }

    /**
     * Notifie le client d'un dossier.
     */
    public function avertirLeClient(
        ?Client $client,
        EvenementNotifiable $evenement,
        string $pole,
        int $dossierId,
    ): void {
        if (null === $client) {
            return;
        }

        $this->envoyer(
            $this->destinataireDuClient($client),
            MessageNotification::pour($evenement, $pole, $dossierId),
        );
    }

    /**
     * Notifie l'agent affecté.
     *
     * Jamais de SMS ici : un agent qui travaille pour l'agence a
     * l'application — c'est son outil. Lui envoyer un SMS payant à chaque
     * affectation coûterait sans rien apporter.
     */
    public function avertirLAgent(
        ?Agent $agent,
        EvenementNotifiable $evenement,
        string $pole,
        int $dossierId,
    ): void {
        if (null === $agent) {
            return;
        }

        $this->envoyer(
            $this->destinataireDeLAgent($agent),
            MessageNotification::pour($evenement, $pole, $dossierId),
            avecSms: false,
        );
    }

    /**
     * Achemine un message vers un destinataire.
     *
     * @param bool $avecSms le repli SMS est-il autorisé pour ce destinataire ?
     */
    public function envoyer(
        Destinataire $destinataire,
        MessageNotification $message,
        bool $avecSms = true,
    ): void {
        if (!$destinataire->estJoignable()) {
            // Un client saisi au comptoir sans téléphone, cela existe. Ce
            // n'est pas une anomalie : on le note et on passe.
            $this->logger->info('Notification sans destinataire joignable ({evenement}).', [
                'evenement' => $message->evenement->value,
            ]);

            return;
        }

        // 1. Le push, s'il y a une application quelque part.
        if ($this->tenter('push', $destinataire, $message)) {
            return;
        }

        // 2. Le SMS, à défaut — et seulement pour les événements qui le
        //    justifient. Il se facture à l'unité et arrive sans qu'on puisse
        //    le refuser.
        if (!$avecSms || !$message->evenement->justifieUnSms()) {
            return;
        }

        if ($this->tenter('sms', $destinataire, $message)) {
            return;
        }

        $this->logger->warning(
            'Aucun canal n\'a pu joindre le destinataire ({evenement}).',
            ['evenement' => $message->evenement->value],
        );
    }

    /**
     * Essaie un canal. Rend faux s'il est absent, non configuré, incapable de
     * joindre ce destinataire, ou s'il a échoué.
     */
    private function tenter(
        string $nom,
        Destinataire $destinataire,
        MessageNotification $message,
    ): bool {
        $canal = $this->canaux[$nom] ?? null;

        if (null === $canal || !$canal->estConfigure() || !$canal->peutJoindre($destinataire)) {
            return false;
        }

        try {
            return $canal->envoyer($destinataire, $message);
        } catch (\Throwable $imprevu) {
            // Le contrat dit qu'un canal ne lève pas ; on ne fait pas
            // confiance sur parole. Une notification ne doit jamais faire
            // tomber ce qui l'a déclenchée.
            $this->logger->error('Canal {canal} en panne : {motif}', [
                'canal' => $nom,
                'motif' => $imprevu->getMessage(),
            ]);

            return false;
        }
    }

    private function destinataireDuClient(Client $client): Destinataire
    {
        $compte = $client->getUser();

        return new Destinataire(
            nom: (string) $client->getNom(),
            jetonsPush: null !== $compte ? $this->appareils->jetonsDe($compte) : [],
            telephone: $client->getTelephonePrincipal()?->getNumero(),
            utilisateurId: $compte?->getId(),
        );
    }

    private function destinataireDeLAgent(Agent $agent): Destinataire
    {
        $compte = $agent->getUser();

        return new Destinataire(
            nom: $agent->getNomComplet(),
            jetonsPush: null !== $compte ? $this->appareils->jetonsDe($compte) : [],
            telephone: null,
            utilisateurId: $compte?->getId(),
        );
    }

    /**
     * Canaux réellement opérationnels. Sert au diagnostic et au back office.
     *
     * @return list<string>
     */
    public function canauxConfigures(): array
    {
        $noms = [];

        foreach ($this->canaux as $nom => $canal) {
            if ($canal->estConfigure()) {
                $noms[] = $nom;
            }
        }

        return $noms;
    }
}
