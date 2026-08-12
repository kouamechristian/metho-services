<?php

namespace App\Notification;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Jeton d'accès Google, pour l'API FCM HTTP v1.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  POURQUOI CE FICHIER EXISTE
 *
 *  L'ancienne API FCM acceptait une simple clé serveur dans un en-tête. Elle
 *  est arrêtée. HTTP v1 exige un jeton OAuth2 obtenu par **assertion JWT
 *  signée** avec la clé privée d'un compte de service.
 *
 *  Les bibliothèques Google font cela, au prix d'une vingtaine de
 *  dépendances transitives. Le mécanisme tient en quarante lignes :
 *
 *   1. bâtir un JWT { iss: compte de service, scope: firebase.messaging,
 *      aud: oauth2.googleapis.com/token, exp: +1 h } ;
 *   2. le signer en RS256 avec la clé privée du compte de service ;
 *   3. l'échanger contre un jeton d'accès valable une heure.
 *
 *  Le jeton est **mis en cache** : sans cela, chaque notification coûterait
 *  un aller-retour supplémentaire chez Google, pour une valeur qui ne change
 *  pas d'une heure à l'autre.
 * ═════════════════════════════════════════════════════════════════════════
 */
final class JetonGoogle
{
    private const PORTEE = 'https://www.googleapis.com/auth/firebase.messaging';
    private const AUDIENCE = 'https://oauth2.googleapis.com/token';
    private const CLE_CACHE = 'notification.jeton_google';

    /**
     * Marge de sécurité avant expiration.
     *
     * Un jeton valide au moment de l'envoi peut arriver expiré chez Google si
     * les horloges divergent. Le renouveler cinq minutes trop tôt coûte un
     * appel par heure ; l'utiliser trop tard fait échouer un envoi.
     */
    private const MARGE_SECONDES = 300;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly CacheItemPoolInterface $cache,
        private readonly LoggerInterface $logger,
        private readonly string $cheminCompteService,
    ) {
    }

    /**
     * Le compte de service est-il en place et lisible ?
     */
    public function estConfigure(): bool
    {
        return '' !== $this->cheminCompteService
            && is_readable($this->cheminCompteService)
            && null !== $this->compteDeService();
    }

    /**
     * Identifiant du projet Firebase, que l'URL d'envoi réclame.
     */
    public function projet(): ?string
    {
        return $this->compteDeService()['project_id'] ?? null;
    }

    /**
     * Jeton d'accès valide, depuis le cache ou fraîchement obtenu.
     *
     * Rend null plutôt que de lever : un canal de notification ne fait jamais
     * échouer ce qui l'a déclenché.
     */
    public function obtenir(): ?string
    {
        $entree = $this->cache->getItem(self::CLE_CACHE);

        if ($entree->isHit()) {
            return $entree->get();
        }

        $compte = $this->compteDeService();

        if (null === $compte) {
            return null;
        }

        $assertion = $this->assertionSignee($compte);

        if (null === $assertion) {
            return null;
        }

        try {
            $reponse = $this->http->request('POST', self::AUDIENCE, [
                'body' => [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $assertion,
                ],
                'timeout' => 15,
            ]);

            $charge = $reponse->toArray(false);
        } catch (HttpExceptionInterface|\JsonException $panne) {
            $this->logger->error('Jeton Google inobtenable : {motif}', [
                'motif' => $panne->getMessage(),
            ]);

            return null;
        }

        $jeton = $charge['access_token'] ?? null;

        if (!is_string($jeton)) {
            $this->logger->error('Réponse OAuth2 inattendue de Google.', [
                // Le corps peut contenir un motif d'erreur exploitable, mais
                // jamais de secret : la clé privée ne repart pas.
                'erreur' => $charge['error'] ?? 'inconnue',
            ]);

            return null;
        }

        $duree = (int) ($charge['expires_in'] ?? 3600) - self::MARGE_SECONDES;

        $entree->set($jeton)->expiresAfter(max(60, $duree));
        $this->cache->save($entree);

        return $jeton;
    }

    /**
     * Assertion JWT signée avec la clé privée du compte de service.
     */
    private function assertionSignee(array $compte): ?string
    {
        $maintenant = time();

        $entete = $this->base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $charge = $this->base64Url(json_encode([
            'iss' => $compte['client_email'] ?? '',
            'scope' => self::PORTEE,
            'aud' => self::AUDIENCE,
            'iat' => $maintenant,
            'exp' => $maintenant + 3600,
        ]));

        $aSigner = "$entete.$charge";
        $signature = '';

        $cle = openssl_pkey_get_private($compte['private_key'] ?? '');

        if (false === $cle) {
            $this->logger->error('Clé privée du compte de service illisible.');

            return null;
        }

        if (!openssl_sign($aSigner, $signature, $cle, OPENSSL_ALGO_SHA256)) {
            $this->logger->error('Signature de l\'assertion Google impossible.');

            return null;
        }

        return "$aSigner.{$this->base64Url($signature)}";
    }

    /**
     * Contenu du fichier de compte de service, lu une fois par requête.
     *
     * @return array<string, mixed>|null
     */
    private function compteDeService(): ?array
    {
        static $compte = false;

        if (false !== $compte) {
            return $compte;
        }

        if ('' === $this->cheminCompteService || !is_readable($this->cheminCompteService)) {
            return $compte = null;
        }

        try {
            $contenu = json_decode(
                (string) file_get_contents($this->cheminCompteService),
                true,
                flags: \JSON_THROW_ON_ERROR,
            );
        } catch (\JsonException $malForme) {
            $this->logger->error('Compte de service Firebase illisible : {motif}', [
                'motif' => $malForme->getMessage(),
            ]);

            return $compte = null;
        }

        if (!is_array($contenu) || !isset($contenu['client_email'], $contenu['private_key'])) {
            $this->logger->error(
                'Compte de service Firebase incomplet : client_email et private_key sont requis.'
            );

            return $compte = null;
        }

        return $compte = $contenu;
    }

    private function base64Url(string $donnees): string
    {
        return rtrim(strtr(base64_encode($donnees), '+/', '-_'), '=');
    }
}
