<?php

namespace App\Tests\Security\Google;

use App\Exception\ConnexionGoogleException;
use App\Security\Google\ClientOAuthGoogle;
use App\Security\Google\ConfigurationGoogle;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Le dialogue avec Google : ce qu'on lui envoie, et ce qu'on accepte de lui.
 *
 * Google n'est jamais appelé ici — un test qui dépend d'un service tiers
 * échoue les jours où ce service est lent, et ne prouve rien de plus. Ce qui
 * est vérifié, c'est **notre** moitié du protocole : les paramètres de l'URL
 * d'autorisation, le calcul du défi PKCE, et la façon dont on lit — ou refuse —
 * la réponse d'échange.
 */
final class ClientOAuthGoogleTest extends TestCase
{
    private const RETOUR = 'https://metho-services.ci/connexion/google/retour';

    private function client(?MockHttpClient $http = null, bool $configure = true): ClientOAuthGoogle
    {
        return new ClientOAuthGoogle(
            $http ?? new MockHttpClient(),
            $configure
                ? new ConfigurationGoogle('client-de-test.apps.googleusercontent.com', 'secret-de-test')
                : new ConfigurationGoogle(),
            new NullLogger(),
        );
    }

    // -----------------------------------------------------------------
    //  L'aller
    // -----------------------------------------------------------------

    public function testLUrlDAutorisationPorteLesParametresAttendus(): void
    {
        $url = $this->client()->urlDAutorisation(self::RETOUR, 'etat-du-jour', 'verificateur-du-jour');

        self::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $url);

        parse_str((string) parse_url($url, \PHP_URL_QUERY), $parametres);

        self::assertSame('client-de-test.apps.googleusercontent.com', $parametres['client_id']);
        self::assertSame(self::RETOUR, $parametres['redirect_uri']);
        self::assertSame('code', $parametres['response_type']);
        self::assertSame('etat-du-jour', $parametres['state']);
        self::assertSame('S256', $parametres['code_challenge_method']);
        self::assertSame(
            ClientOAuthGoogle::defi('verificateur-du-jour'),
            $parametres['code_challenge'],
            'Seul le condensé du secret PKCE part chez Google.',
        );
    }

    /**
     * Le secret PKCE ne doit jamais partir en clair : c'est tout l'intérêt du
     * mécanisme. Un défi égal au vérificateur signalerait un `S256` oublié.
     */
    public function testLeSecretPkceNePartJamaisEnClair(): void
    {
        $url = $this->client()->urlDAutorisation(self::RETOUR, 'etat', 'le-secret-a-ne-pas-divulguer');

        self::assertStringNotContainsString('le-secret-a-ne-pas-divulguer', $url);
    }

    /**
     * Rien de plus que l'identification n'est demandé : chaque autorisation
     * supplémentaire est une case de plus à cocher pour le visiteur.
     */
    public function testSeulesLesTroisPorteesDIdentificationSontDemandees(): void
    {
        $url = $this->client()->urlDAutorisation(self::RETOUR, 'etat', 'verificateur');

        parse_str((string) parse_url($url, \PHP_URL_QUERY), $parametres);

        self::assertSame('openid email profile', $parametres['scope']);
        self::assertSame('online', $parametres['access_type'], 'Aucun jeton de renouvellement n\'est utile.');
    }

    /**
     * Sur un téléphone partagé, enchaîner silencieusement sur la dernière
     * session Google connecterait la mauvaise personne.
     */
    public function testLeSelecteurDeCompteEstToujoursPropose(): void
    {
        $url = $this->client()->urlDAutorisation(self::RETOUR, 'etat', 'verificateur');

        parse_str((string) parse_url($url, \PHP_URL_QUERY), $parametres);

        self::assertSame('select_account', $parametres['prompt']);
    }

    /**
     * Vecteur de la RFC 7636, § appendice B. Le défi PKCE est un format
     * imposé : s'il diverge d'un caractère, Google refuse l'échange, et le
     * message qu'il rend n'a rien d'explicite.
     */
    public function testLeDefiPkceSuitLeVecteurDeLaRfc(): void
    {
        self::assertSame(
            'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
            ClientOAuthGoogle::defi('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'),
        );
    }

    /**
     * La RFC 7636 exige entre 43 et 128 caractères de l'alphabet non réservé.
     */
    public function testLeVerificateurPkceRespecteLaLongueurExigee(): void
    {
        $verificateur = ClientOAuthGoogle::verificateur();

        self::assertGreaterThanOrEqual(43, strlen($verificateur));
        self::assertLessThanOrEqual(128, strlen($verificateur));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9\-._~]+$/', $verificateur);
    }

    public function testDeuxEtatsConsecutifsDifferent(): void
    {
        self::assertNotSame(ClientOAuthGoogle::etat(), ClientOAuthGoogle::etat());
    }

    // -----------------------------------------------------------------
    //  Le retour
    // -----------------------------------------------------------------

    public function testLEchangeRendLeJetonDIdentite(): void
    {
        $http = new MockHttpClient(new MockResponse(
            json_encode(['access_token' => 'peu-importe', 'id_token' => 'le-jeton-attendu']) ?: '',
            ['response_headers' => ['content-type' => 'application/json']],
        ));

        self::assertSame(
            'le-jeton-attendu',
            $this->client($http)->echangerLeCode('le-code', self::RETOUR, 'verificateur'),
        );
    }

    /**
     * Le secret client et le vérificateur PKCE doivent accompagner le code,
     * sans quoi Google refuse — et le refus, côté visiteur, ressemble à une
     * panne inexpliquée.
     */
    public function testLEchangeTransmetLeSecretEtLeVerificateur(): void
    {
        $corps = null;
        $http = new MockHttpClient(function (string $methode, string $url, array $options) use (&$corps) {
            $corps = $options['body'] ?? null;

            return new MockResponse(
                json_encode(['id_token' => 'jeton']) ?: '',
                ['response_headers' => ['content-type' => 'application/json']],
            );
        });

        $this->client($http)->echangerLeCode('le-code', self::RETOUR, 'le-verificateur');

        self::assertIsString($corps);
        parse_str($corps, $envoye);

        self::assertSame('le-code', $envoye['code']);
        self::assertSame('secret-de-test', $envoye['client_secret']);
        self::assertSame('le-verificateur', $envoye['code_verifier']);
        self::assertSame('authorization_code', $envoye['grant_type']);
        self::assertSame(self::RETOUR, $envoye['redirect_uri']);
    }

    public function testUnEchangeRefuseParGoogleEstUneErreurDeConnexion(): void
    {
        $http = new MockHttpClient(new MockResponse(
            json_encode(['error' => 'invalid_grant']) ?: '',
            ['http_code' => 400, 'response_headers' => ['content-type' => 'application/json']],
        ));

        $this->expectException(ConnexionGoogleException::class);

        $this->client($http)->echangerLeCode('code-perime', self::RETOUR, 'verificateur');
    }

    /**
     * Une réponse 200 sans jeton d'identité : le cas le plus sournois, parce
     * qu'aucune couche inférieure ne le signalera.
     */
    public function testUneReponseSansJetonDIdentiteEstRefusee(): void
    {
        $http = new MockHttpClient(new MockResponse(
            json_encode(['access_token' => 'seulement-un-jeton-d-acces']) ?: '',
            ['response_headers' => ['content-type' => 'application/json']],
        ));

        $this->expectException(ConnexionGoogleException::class);

        $this->client($http)->echangerLeCode('le-code', self::RETOUR, 'verificateur');
    }

    // -----------------------------------------------------------------
    //  Sans identifiants
    // -----------------------------------------------------------------

    public function testSansConfigurationAucuneUrlNEstProduite(): void
    {
        $this->expectException(ConnexionGoogleException::class);

        $this->client(configure: false)->urlDAutorisation(self::RETOUR, 'etat', 'verificateur');
    }

    public function testSansConfigurationAucunEchangeNEstTente(): void
    {
        $this->expectException(ConnexionGoogleException::class);

        $this->client(configure: false)->echangerLeCode('le-code', self::RETOUR, 'verificateur');
    }
}
