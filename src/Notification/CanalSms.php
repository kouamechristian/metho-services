<?php

namespace App\Notification;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * SMS, via une passerelle locale.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  POURQUOI UNE PASSERELLE « LOCALE » ET NON UN SERVICE MONDIAL
 *
 *  Un SMS émis depuis l'étranger vers un numéro ivoirien arrive avec un
 *  identifiant d'expéditeur international, coûte plusieurs fois le prix
 *  local, et se fait parfois filtrer. Les agrégateurs ivoiriens — LeTexto,
 *  Orange Business, les revendeurs locaux — délivrent depuis le réseau
 *  national, avec un nom d'expéditeur enregistré.
 *
 *  Ils n'ont en revanche aucune API commune. Ce canal est donc écrit pour
 *  s'adapter par **configuration** plutôt que par sous-classement : la forme
 *  de la requête se décrit dans .env, et changer de fournisseur ne demande
 *  pas de toucher au code.
 * ═════════════════════════════════════════════════════════════════════════
 *
 * Le format attendu par la plupart d'entre eux :
 *
 *     POST {SMS_GATEWAY_URL}
 *     Authorization: Bearer {SMS_GATEWAY_KEY}
 *     { "from": "...", "to": "+225...", "message": "..." }
 *
 * Les noms des trois champs sont configurables (`SMS_GATEWAY_CHAMPS`) pour
 * couvrir les passerelles qui attendent `recipient`/`text` ou `msisdn`/`body`.
 */
final class CanalSms implements CanalNotification
{
    private const DELAI_SECONDES = 15;

    /**
     * Indicatif ivoirien, ajouté aux numéros locaux.
     *
     * Les passerelles exigent le format international ; les clients saisissent
     * « 07 00 00 00 00 ». La conversion se fait ici plutôt que d'exiger de
     * chaque écran de saisie une discipline que personne ne tiendra.
     */
    private const INDICATIF = '225';

    /**
     * @param array<string, string> $champs correspondance {expediteur, destinataire, texte}
     */
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly LoggerInterface $logger,
        private readonly string $url,
        private readonly string $cle,
        private readonly string $expediteur,
        private readonly array $champs = [],
    ) {
    }

    public function nom(): string
    {
        return 'sms';
    }

    public function estConfigure(): bool
    {
        return '' !== $this->url && '' !== $this->cle;
    }

    public function peutJoindre(Destinataire $destinataire): bool
    {
        return $destinataire->estJoignableParSms();
    }

    public function envoyer(Destinataire $destinataire, MessageNotification $message): bool
    {
        if (!$this->estConfigure()) {
            $this->logger->warning('SMS ignoré : aucune passerelle configurée.');

            return false;
        }

        $numero = $this->internationaliser((string) $destinataire->telephone);

        if (null === $numero) {
            $this->logger->warning('SMS ignoré : numéro inexploitable.');

            return false;
        }

        try {
            $reponse = $this->http->request('POST', $this->url, [
                'auth_bearer' => $this->cle,
                'json' => [
                    $this->champ('expediteur', 'from') => $this->expediteur,
                    $this->champ('destinataire', 'to') => $numero,
                    $this->champ('texte', 'message') => $message->sms,
                ],
                'timeout' => self::DELAI_SECONDES,
            ]);

            $code = $reponse->getStatusCode();

            if ($code >= 200 && $code < 300) {
                // Le numéro n'est pas journalisé : une trace de production ne
                // doit pas devenir un annuaire de la clientèle.
                $this->logger->info('SMS remis à la passerelle ({evenement}).', [
                    'evenement' => $message->evenement->value,
                ]);

                return true;
            }

            $this->logger->warning('SMS refusé par la passerelle (HTTP {code}).', [
                'code' => $code,
                'evenement' => $message->evenement->value,
            ]);
        } catch (HttpExceptionInterface $panne) {
            $this->logger->error('Passerelle SMS injoignable : {motif}', [
                'motif' => $panne->getMessage(),
            ]);
        }

        return false;
    }

    private function champ(string $role, string $defaut): string
    {
        return $this->champs[$role] ?? $defaut;
    }

    /**
     * Met un numéro au format international.
     *
     * Rend null si rien d'exploitable n'en sort : mieux vaut ne pas envoyer
     * que d'expédier vers un numéro reconstitué au jugé — un SMS mal adressé
     * arrive chez quelqu'un, et il porte le nom de l'agence.
     */
    private function internationaliser(string $telephone): ?string
    {
        $chiffres = preg_replace('/\D/', '', $telephone) ?? '';

        if ('' === $chiffres) {
            return null;
        }

        // Déjà international.
        if (str_starts_with($chiffres, self::INDICATIF) && strlen($chiffres) >= 12) {
            return '+'.$chiffres;
        }

        // Numéro ivoirien local : dix chiffres depuis le passage au format
        // long de 2021.
        if (10 === strlen($chiffres)) {
            return '+'.self::INDICATIF.$chiffres;
        }

        // Ni l'un ni l'autre : on préfère s'abstenir.
        return null;
    }
}
