<?php

namespace App\Security\Google;

use App\Exception\ConnexionGoogleException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Clés publiques de signature de Google, téléchargées et mises en cache.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  POURQUOI CE FICHIER PLUTÔT QU'UNE BIBLIOTHÈQUE
 *
 *  Même raison que App\Notification\JetonGoogle : les bibliothèques Google
 *  apportent une vingtaine de dépendances transitives pour un mécanisme qui
 *  tient en une page. Ici, il s'agit de lire un document JWKS et d'en tirer
 *  des clés publiques RSA.
 *
 *  La seule partie ingrate est la conversion JWK → PEM. Un JWK décrit une clé
 *  RSA par deux entiers en base64url (`n`, le module ; `e`, l'exposant), là où
 *  OpenSSL attend une structure DER. Les quelques primitives ASN.1 nécessaires
 *  sont écrites plus bas ; elles sont éprouvées par
 *  tests/Securite/ClesPubliquesGoogleTest.php, qui reconstitue une clé
 *  produite par OpenSSL et vérifie qu'on retombe sur la même.
 *
 *  Le JWKS est le point de vérité **publié** par Google : c'est lui que
 *  désigne son document de découverte OpenID, et c'est celui qui survivra à
 *  l'arrêt des points d'entrée hérités.
 * ═════════════════════════════════════════════════════════════════════════
 *
 * Les clés sont mises en cache, sans quoi chaque connexion coûterait un
 * aller-retour supplémentaire chez Google pour un document qui change
 * quelques fois par semaine. La durée de vie est celle que Google annonce
 * lui-même dans son en-tête `Cache-Control`.
 */
final class ClesPubliquesGoogle implements ClesDeSignatureGoogle
{
    /**
     * Document JWKS de Google, tel que le désigne son document de découverte
     * OpenID (`jwks_uri`).
     */
    private const URL_JWKS = 'https://www.googleapis.com/oauth2/v3/certs';

    private const CLE_CACHE = 'securite.cles_google';

    /**
     * Bornes de la durée de mise en cache.
     *
     * Google annonce plusieurs heures. On ne le suit ni en deçà — recharger
     * à chaque connexion n'apporte rien —, ni au-delà : un jeu de clés gardé
     * trop longtemps finirait par ne plus contenir celle du jour.
     */
    private const DUREE_MINIMALE = 300;
    private const DUREE_MAXIMALE = 86400;
    private const DUREE_PAR_DEFAUT = 3600;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly CacheItemPoolInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function clePublique(string $identifiant): ?string
    {
        $cles = $this->cles();

        if (isset($cles[$identifiant])) {
            return $cles[$identifiant];
        }

        // Identifiant inconnu : le plus souvent, Google a simplement changé
        // de clé depuis notre dernier téléchargement. On recharge une fois,
        // et une seule — sans quoi un jeton forgé avec un `kid` inventé
        // ferait appeler Google à chaque tentative.
        $this->logger->info('Clé Google {kid} inconnue du cache — rechargement.', ['kid' => $identifiant]);

        return $this->cles(rafraichir: true)[$identifiant] ?? null;
    }

    /**
     * @return array<string, string> identifiant de clé => PEM
     */
    private function cles(bool $rafraichir = false): array
    {
        $entree = $this->cache->getItem(self::CLE_CACHE);

        if (!$rafraichir && $entree->isHit()) {
            /** @var array<string, string> $enCache */
            $enCache = $entree->get();

            return $enCache;
        }

        [$cles, $duree] = $this->telecharger();

        $entree->set($cles);
        $entree->expiresAfter($duree);
        $this->cache->save($entree);

        return $cles;
    }

    /**
     * @return array{array<string, string>, int}
     */
    private function telecharger(): array
    {
        try {
            $reponse = $this->http->request('GET', self::URL_JWKS);
            $document = $reponse->toArray();
            $enTetes = $reponse->getHeaders();
        } catch (HttpExceptionInterface $echec) {
            throw new ConnexionGoogleException(
                'Les clés de signature de Google sont injoignables : '.$echec->getMessage(),
                precedente: $echec,
            );
        }

        $cles = [];

        foreach ($document['keys'] ?? [] as $jwk) {
            $identifiant = (string) ($jwk['kid'] ?? '');
            $pem = is_array($jwk) ? self::pemDepuisJwk($jwk) : null;

            if ('' !== $identifiant && null !== $pem) {
                $cles[$identifiant] = $pem;
            }
        }

        if ([] === $cles) {
            throw new ConnexionGoogleException('Google n\'a publié aucune clé de signature exploitable.');
        }

        return [$cles, self::dureeDeVie($enTetes)];
    }

    /**
     * Durée annoncée par Google dans `Cache-Control: max-age=…`, bornée.
     *
     * @param array<string, list<string>> $enTetes
     */
    private static function dureeDeVie(array $enTetes): int
    {
        $controle = implode(' ', $enTetes['cache-control'] ?? []);

        if (1 !== preg_match('/max-age=(\d+)/i', $controle, $trouve)) {
            return self::DUREE_PAR_DEFAUT;
        }

        return max(self::DUREE_MINIMALE, min(self::DUREE_MAXIMALE, (int) $trouve[1]));
    }

    // -----------------------------------------------------------------
    //  JWK → PEM
    // -----------------------------------------------------------------

    /**
     * Convertit une clé RSA décrite en JWK en clé publique PEM.
     *
     * La structure produite est un `SubjectPublicKeyInfo` : l'enveloppe que
     * `openssl_pkey_get_public()` sait lire, et donc celle qu'attend le
     * vérificateur de signature.
     *
     *   SEQUENCE {
     *     SEQUENCE { OID rsaEncryption, NULL }
     *     BIT STRING { SEQUENCE { INTEGER module, INTEGER exposant } }
     *   }
     *
     * @param array<string, mixed> $jwk
     */
    public static function pemDepuisJwk(array $jwk): ?string
    {
        if ('RSA' !== ($jwk['kty'] ?? null)) {
            return null;
        }

        $module = self::base64Url((string) ($jwk['n'] ?? ''));
        $exposant = self::base64Url((string) ($jwk['e'] ?? ''));

        if ('' === $module || '' === $exposant) {
            return null;
        }

        // SEQUENCE { OID 1.2.840.113549.1.1.1 (rsaEncryption), NULL }
        $algorithme = (string) hex2bin('300d06092a864886f70d0101010500');

        $cleRsa = self::sequence(self::entier($module).self::entier($exposant));
        $enveloppe = self::sequence($algorithme.self::chaineDeBits($cleRsa));

        return "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split(base64_encode($enveloppe), 64, "\n")
            ."-----END PUBLIC KEY-----\n";
    }

    private static function base64Url(string $valeur): string
    {
        if ('' === $valeur) {
            return '';
        }

        return (string) base64_decode(strtr($valeur, '-_', '+/'), strict: false);
    }

    /**
     * Longueur DER : forme courte en deçà de 128 octets, forme longue au-delà.
     */
    private static function longueur(int $taille): string
    {
        if ($taille < 0x80) {
            return chr($taille);
        }

        $octets = ltrim(pack('N', $taille), "\x00");

        return chr(0x80 | strlen($octets)).$octets;
    }

    private static function element(int $etiquette, string $contenu): string
    {
        return chr($etiquette).self::longueur(strlen($contenu)).$contenu;
    }

    private static function sequence(string $contenu): string
    {
        return self::element(0x30, $contenu);
    }

    /**
     * Entier DER, toujours signé positivement : un octet de tête dont le bit
     * de poids fort est allumé serait lu comme un nombre négatif, d'où le
     * zéro ajouté devant.
     */
    private static function entier(string $contenu): string
    {
        $contenu = ltrim($contenu, "\x00");

        if ('' === $contenu) {
            $contenu = "\x00";
        }

        if (0 !== (ord($contenu[0]) & 0x80)) {
            $contenu = "\x00".$contenu;
        }

        return self::element(0x02, $contenu);
    }

    /**
     * Le premier octet d'une chaîne de bits compte les bits inutilisés du
     * dernier octet — ici toujours zéro, le contenu étant un nombre entier
     * d'octets.
     */
    private static function chaineDeBits(string $contenu): string
    {
        return self::element(0x03, "\x00".$contenu);
    }
}
