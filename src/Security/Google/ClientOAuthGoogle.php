<?php

namespace App\Security\Google;

use App\Exception\ConnexionGoogleException;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Le dialogue avec Google : envoyer le visiteur choisir son compte, puis
 * échanger le code rapporté contre un jeton d'identité.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  POURQUOI LE FLUX PAR REDIRECTION, ET NON LE BOUTON JAVASCRIPT
 *
 *  Google propose deux mécanismes. Le bouton « Sign in with Google » renvoie
 *  le jeton d'identité **dans le navigateur**, par une requête POST venue de
 *  son domaine ; le flux d'autorisation, lui, renvoie un code par une simple
 *  redirection, que le serveur échange ensuite de serveur à serveur.
 *
 *  Le second est retenu pour trois raisons :
 *
 *   • Le cookie de session de l'application est en `SameSite=lax`
 *     (config/packages/framework.yaml). Une redirection en GET l'emporte avec
 *     elle ; une soumission POST venue d'un autre domaine, non. Le premier
 *     mécanisme demanderait donc d'assouplir le cookie de session — payer en
 *     protection CSRF de tout le site le confort d'un bouton.
 *   • Il ne dépend d'aucun script tiers. Le site n'a rien à charger depuis
 *     Google, et fonctionne quand ce script est bloqué.
 *   • Le jeton arrive par une connexion TLS directe avec Google, et non par
 *     le navigateur du visiteur.
 *
 *  Sa signature est **malgré tout** vérifiée (voir VerificateurJetonGoogle) :
 *  le canal direct rend la vérification théoriquement superflue ici, mais
 *  c'est le même vérificateur qui servira aux jetons de l'application mobile,
 *  lesquels transitent, eux, par le téléphone.
 * ═════════════════════════════════════════════════════════════════════════
 *
 *  DEUX SECRETS À USAGE UNIQUE VOYAGENT AVEC LA DEMANDE
 *
 *  `state` — une valeur aléatoire déposée en session et redemandée au retour.
 *  Sans elle, n'importe qui pourrait envoyer un visiteur sur notre URL de
 *  retour avec *son* code d'autorisation et le connecter à son insu sous un
 *  autre compte.
 *
 *  `code_verifier` (PKCE) — un second secret dont seul le condensé part chez
 *  Google. Un code d'autorisation intercepté ne vaut alors rien sans lui.
 *  PKCE n'est pas exigé d'un client confidentiel comme celui-ci, qui garde un
 *  secret ; il coûte dix lignes et ferme le cas où le code fuiterait par un
 *  journal de serveur ou un en-tête `Referer`.
 * ═════════════════════════════════════════════════════════════════════════
 */
final class ClientOAuthGoogle
{
    private const URL_AUTORISATION = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const URL_JETONS = 'https://oauth2.googleapis.com/token';

    /**
     * `openid` déclenche l'émission du jeton d'identité ; `email` et `profile`
     * y ajoutent l'adresse et le nom. Rien de plus n'est demandé : chaque
     * autorisation supplémentaire est une case de plus à cocher pour le
     * visiteur, et une donnée de plus à justifier.
     */
    private const PORTEE = 'openid email profile';

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly ConfigurationGoogle $configuration,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * URL vers laquelle envoyer le visiteur pour qu'il choisisse son compte.
     */
    public function urlDAutorisation(string $urlDeRetour, string $etat, string $verificateur): string
    {
        if (!$this->configuration->estConfiguree()) {
            throw new ConnexionGoogleException('La connexion par Google n\'est pas configurée.');
        }

        return self::URL_AUTORISATION.'?'.http_build_query([
            'client_id' => $this->configuration->identifiantClient,
            'redirect_uri' => $urlDeRetour,
            'response_type' => 'code',
            'scope' => self::PORTEE,
            'state' => $etat,
            'code_challenge' => self::defi($verificateur),
            'code_challenge_method' => 'S256',
            // Aucun jeton de renouvellement : l'application n'appelle jamais
            // Google pour le compte du visiteur, elle ne fait que l'identifier
            // à l'instant de la connexion.
            'access_type' => 'online',
            // Le sélecteur de compte est toujours proposé. Sur un téléphone
            // partagé, enchaîner silencieusement sur la dernière session
            // Google connecterait la mauvaise personne.
            'prompt' => 'select_account',
        ], arg_separator: '&', encoding_type: \PHP_QUERY_RFC3986);
    }

    /**
     * Échange le code d'autorisation contre le jeton d'identité.
     *
     * @return string le jeton d'identité brut, qui reste à vérifier
     *
     * @throws ConnexionGoogleException
     */
    public function echangerLeCode(string $code, string $urlDeRetour, string $verificateur): string
    {
        if (!$this->configuration->estConfiguree()) {
            throw new ConnexionGoogleException('La connexion par Google n\'est pas configurée.');
        }

        try {
            $reponse = $this->http->request('POST', self::URL_JETONS, [
                'body' => [
                    'code' => $code,
                    'client_id' => $this->configuration->identifiantClient,
                    'client_secret' => $this->configuration->secretClient,
                    'redirect_uri' => $urlDeRetour,
                    'grant_type' => 'authorization_code',
                    'code_verifier' => $verificateur,
                ],
            ]);

            $charge = $reponse->toArray();
        } catch (HttpExceptionInterface $echec) {
            // Le corps de la réponse d'erreur de Google est instructif au
            // journal (« invalid_grant », « redirect_uri_mismatch »…) et ne
            // doit pas remonter à l'écran.
            $this->logger->warning('Échange du code Google refusé : {motif}', ['motif' => $echec->getMessage()]);

            throw new ConnexionGoogleException(
                'L\'échange du code d\'autorisation a échoué : '.$echec->getMessage(),
                precedente: $echec,
            );
        }

        $jeton = (string) ($charge['id_token'] ?? '');

        if ('' === $jeton) {
            throw new ConnexionGoogleException('Google n\'a rendu aucun jeton d\'identité.');
        }

        return $jeton;
    }

    // -----------------------------------------------------------------
    //  Les deux secrets à usage unique
    // -----------------------------------------------------------------

    /**
     * Valeur anti-rejeu déposée en session avant le départ chez Google, et
     * exigée identique au retour.
     */
    public static function etat(): string
    {
        return self::base64Url(random_bytes(32));
    }

    /**
     * Secret PKCE : 43 caractères de l'alphabet autorisé par la RFC 7636,
     * qui en exige entre 43 et 128.
     */
    public static function verificateur(): string
    {
        return self::base64Url(random_bytes(32));
    }

    /**
     * Condensé du secret PKCE — c'est lui, et non le secret, qui part chez
     * Google à l'aller.
     */
    public static function defi(string $verificateur): string
    {
        return self::base64Url(hash('sha256', $verificateur, binary: true));
    }

    /**
     * Base64 « URL-safe » sans remplissage, la forme qu'imposent OAuth 2.0 et
     * les JWT.
     */
    private static function base64Url(string $octets): string
    {
        return rtrim(strtr(base64_encode($octets), '+/', '-_'), '=');
    }
}
