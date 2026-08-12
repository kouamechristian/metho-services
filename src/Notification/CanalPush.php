<?php

namespace App\Notification;

use App\Repository\AppareilMobileRepository;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Notification poussée par Firebase Cloud Messaging (HTTP v1).
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  UN ENVOI PAR APPAREIL, ET UN NETTOYAGE AU PASSAGE
 *
 *  HTTP v1 n'accepte qu'un destinataire par requête — l'envoi groupé de
 *  l'ancienne API n'existe plus. Un compte ouvert sur trois téléphones coûte
 *  donc trois appels. C'est le prix, et il reste modeste : les événements
 *  notifiés se comptent sur les doigts d'une main par dossier.
 *
 *  Chaque refus est exploité plutôt que simplement journalisé. Firebase
 *  distingue deux cas :
 *
 *   • `UNREGISTERED` / `INVALID_ARGUMENT` sur le jeton — l'application a été
 *     désinstallée, ou le jeton a tourné. **La ligne est supprimée.** Sans
 *     cela, la table se remplit de jetons morts qu'on retente indéfiniment ;
 *   • toute autre panne — réseau, quota, incident Google — laisse la ligne en
 *     place : l'appareil est probablement encore là.
 * ═════════════════════════════════════════════════════════════════════════
 */
final class CanalPush implements CanalNotification
{
    private const DELAI_SECONDES = 15;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly JetonGoogle $jetons,
        private readonly AppareilMobileRepository $appareils,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function nom(): string
    {
        return 'push';
    }

    public function estConfigure(): bool
    {
        return $this->jetons->estConfigure();
    }

    public function peutJoindre(Destinataire $destinataire): bool
    {
        return $destinataire->aLApplication();
    }

    public function envoyer(Destinataire $destinataire, MessageNotification $message): bool
    {
        $projet = $this->jetons->projet();
        $acces = $this->jetons->obtenir();

        if (null === $projet || null === $acces) {
            $this->logger->warning('Push ignoré : Firebase n\'est pas configuré.');

            return false;
        }

        $url = sprintf('https://fcm.googleapis.com/v1/projects/%s/messages:send', $projet);
        $aboutis = 0;

        foreach ($destinataire->jetonsPush as $jeton) {
            if ($this->pousserVers($url, $acces, $jeton, $message)) {
                ++$aboutis;
            }
        }

        return $aboutis > 0;
    }

    private function pousserVers(
        string $url,
        string $acces,
        string $jeton,
        MessageNotification $message,
    ): bool {
        try {
            $reponse = $this->http->request('POST', $url, [
                'auth_bearer' => $acces,
                'json' => ['message' => $this->charge($jeton, $message)],
                'timeout' => self::DELAI_SECONDES,
            ]);

            $code = $reponse->getStatusCode();

            if (200 === $code) {
                return true;
            }

            $this->traiterLeRefus($code, $reponse->toArray(false), $jeton, $message);
        } catch (HttpExceptionInterface|\JsonException $panne) {
            // Réseau ou réponse illisible : l'appareil n'est pas en cause, on
            // garde sa ligne.
            $this->logger->error('Push impossible : {motif}', [
                'motif' => $panne->getMessage(),
                'evenement' => $message->evenement->value,
            ]);
        }

        return false;
    }

    /**
     * Charge utile FCM.
     *
     * ─────────────────────────────────────────────────────────────────────
     *  POURQUOI `notification` **ET** `data`
     *
     *  Le bloc `notification` fait afficher le message par le système quand
     *  l'application est fermée — sans lui, rien n'apparaît. Le bloc `data`
     *  voyage dans les deux cas et porte de quoi ouvrir le bon écran.
     *
     *  Les deux ensemble donnent le comportement attendu : une notification
     *  visible en toutes circonstances, et un appui qui mène au dossier.
     * ─────────────────────────────────────────────────────────────────────
     *
     * @return array<string, mixed>
     */
    private function charge(string $jeton, MessageNotification $message): array
    {
        return [
            'token' => $jeton,
            'notification' => [
                'title' => $message->titre,
                'body' => $message->corps,
            ],
            'data' => $message->donnees,
            'android' => [
                // Le canal doit exister côté application, sinon Android range
                // la notification dans un canal par défaut que l'utilisateur
                // ne peut pas régler séparément.
                'notification' => [
                    'channel_id' => 'suivi_commandes',
                    'notification_priority' => 'PRIORITY_HIGH',
                ],
                // Une notification de suivi périmée n'a plus d'intérêt : mieux
                // vaut qu'elle expire que d'annoncer une livraison de la veille.
                'ttl' => '86400s',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $corps
     */
    private function traiterLeRefus(
        int $code,
        array $corps,
        string $jeton,
        MessageNotification $message,
    ): void {
        $motif = $corps['error']['status'] ?? 'INCONNU';

        if ($this->jetonEstMort($code, (string) $motif)) {
            $this->appareils->oublier($jeton);
            $this->logger->info(
                'Appareil retiré : jeton refusé par Firebase ({motif}).',
                ['motif' => $motif],
            );

            return;
        }

        $this->logger->warning('Push refusé par Firebase : {motif} (HTTP {code})', [
            'motif' => $motif,
            'code' => $code,
            'evenement' => $message->evenement->value,
        ]);
    }

    /**
     * Le jeton est-il définitivement inutilisable ?
     *
     * `NOT_FOUND` et `UNREGISTERED` signalent une application désinstallée ;
     * `INVALID_ARGUMENT` sur un envoi qui marchait hier signale un jeton
     * malformé. Dans les trois cas, réessayer ne servira jamais à rien.
     */
    private function jetonEstMort(int $code, string $motif): bool
    {
        return in_array($motif, ['UNREGISTERED', 'NOT_FOUND', 'INVALID_ARGUMENT'], true)
            || 404 === $code;
    }
}
