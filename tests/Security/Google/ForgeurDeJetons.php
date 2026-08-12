<?php

namespace App\Tests\Security\Google;

use App\Security\Google\ClesDeSignatureGoogle;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\Hmac\Sha256 as Hmac256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256 as Rsa256;
use Lcobucci\JWT\Token\Builder;

/**
 * Fabrique de jetons d'identité, pour éprouver le vérificateur.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  POURQUOI FORGER PLUTÔT QU'ENREGISTRER
 *
 *  On pourrait capturer un vrai jeton Google et le rejouer. Il expirerait le
 *  jour même, et surtout il ne permettrait de tester qu'un seul cas : le bon.
 *
 *  Ce qui compte, ce sont les mauvais. On génère donc une paire de clés dont
 *  les tests sont maîtres, et on fabrique à volonté le jeton expiré, celui
 *  destiné à une autre application, celui signé par quelqu'un d'autre, celui
 *  dont l'adresse n'est pas vérifiée. Chacun doit être refusé, et pour la
 *  bonne raison.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  POURQUOI UNE PAIRE DE CLÉS FIGÉE PLUTÔT QUE GÉNÉRÉE
 *
 *  `openssl_pkey_new()` exige un fichier `openssl.cnf` que toutes les
 *  installations ne fournissent pas — celle de XAMPP, sur laquelle ce projet
 *  se développe, ne le trouve pas et la génération échoue. La lecture de clés
 *  et la vérification de signatures, elles, fonctionnent partout.
 *
 *  La paire est donc lue depuis deux fichiers voisins. Elle est fixe, ce qui
 *  rend les tests déterministes et immédiats, et elle n'est un secret pour
 *  personne : elle ne signe que des jetons de test.
 * ─────────────────────────────────────────────────────────────────────────
 */
final class ForgeurDeJetons
{
    public const IDENTIFIANT_CLE = 'cle-de-test';
    public const CLIENT = 'client-de-test.apps.googleusercontent.com';
    public const EMETTEUR = 'https://accounts.google.com';

    private static ?string $privee = null;
    private static ?string $publique = null;

    /**
     * Le jeu de clés que verra le vérificateur : celui-ci ne connaît que
     * l'interface, on lui donne donc la nôtre.
     */
    public static function clesDeSignature(): ClesDeSignatureGoogle
    {
        return new class implements ClesDeSignatureGoogle {
            public function clePublique(string $identifiant): ?string
            {
                return ForgeurDeJetons::IDENTIFIANT_CLE === $identifiant
                    ? ForgeurDeJetons::clePublique()
                    : null;
            }
        };
    }

    /**
     * Jeton conforme, que l'on déforme ensuite cas par cas.
     *
     * @param array<string, mixed> $revendications à ajouter ou à écraser
     */
    public static function jeton(
        array $revendications = [],
        ?\DateTimeImmutable $emisLe = null,
        ?\DateTimeImmutable $expireLe = null,
        ?string $emetteur = null,
        ?string $destinataire = null,
        ?string $identifiantCle = null,
        ?Signer $signataire = null,
        ?string $cle = null,
    ): string {
        $emisLe ??= new \DateTimeImmutable('2026-08-10 12:00:00');
        $expireLe ??= $emisLe->modify('+1 hour');

        $defauts = [
            'email' => 'awa.kouassi@gmail.com',
            'email_verified' => true,
            'given_name' => 'Awa',
            'family_name' => 'Kouassi',
            'name' => 'Awa Kouassi',
        ];

        $constructeur = (new Builder(new JoseEncoder(), ChainedFormatter::default()))
            ->issuedBy($emetteur ?? self::EMETTEUR)
            ->permittedFor($destinataire ?? self::CLIENT)
            ->relatedTo('117000000000000000042')
            ->issuedAt($emisLe)
            ->expiresAt($expireLe)
            ->withHeader('kid', $identifiantCle ?? self::IDENTIFIANT_CLE)
        ;

        foreach (array_merge($defauts, $revendications) as $nom => $valeur) {
            // `sub` est une revendication enregistrée : lcobucci refuse qu'on
            // la pose par withClaim(), d'où le passage par relatedTo().
            $constructeur = 'sub' === $nom
                ? $constructeur->relatedTo((string) $valeur)
                : $constructeur->withClaim($nom, $valeur);
        }

        return $constructeur
            ->getToken(
                $signataire ?? new Rsa256(),
                InMemory::plainText($cle ?? self::clePrivee()),
            )
            ->toString()
        ;
    }

    /**
     * Jeton signé par un HMAC au lieu de RSA — la substitution d'algorithme.
     *
     * La clé employée est la **clé publique**, celle que tout le monde peut
     * lire : c'est précisément ce qui rend l'attaque possible sur un
     * vérificateur qui accepterait l'algorithme annoncé par le jeton.
     */
    public static function jetonHmac(): string
    {
        return self::jeton(
            signataire: new Hmac256(),
            cle: self::clePublique(),
        );
    }

    public static function clePrivee(): string
    {
        self::produireLesCles();

        return (string) self::$privee;
    }

    public static function clePublique(): string
    {
        self::produireLesCles();

        return (string) self::$publique;
    }

    private static function produireLesCles(): void
    {
        if (null !== self::$privee) {
            return;
        }

        self::$privee = self::lire('cle-de-test.priv.pem');
        self::$publique = self::lire('cle-de-test.pub.pem');
    }

    private static function lire(string $fichier): string
    {
        $contenu = file_get_contents(__DIR__.'/'.$fichier);

        if (false === $contenu) {
            throw new \RuntimeException(sprintf('Clé de test introuvable : %s.', $fichier));
        }

        return $contenu;
    }

    /**
     * La même clé publique, décrite en JWK — la forme sous laquelle Google la
     * publie. Sert à éprouver la conversion JWK → PEM.
     *
     * @return array<string, string>
     */
    public static function jwkDeLaClePublique(): array
    {
        $details = openssl_pkey_get_details(
            openssl_pkey_get_public(self::clePublique()) ?: throw new \RuntimeException('Clé illisible.'),
        );

        return [
            'kty' => 'RSA',
            'alg' => 'RS256',
            'use' => 'sig',
            'kid' => self::IDENTIFIANT_CLE,
            'n' => self::base64Url((string) $details['rsa']['n']),
            'e' => self::base64Url((string) $details['rsa']['e']),
        ];
    }

    private static function base64Url(string $octets): string
    {
        return rtrim(strtr(base64_encode($octets), '+/', '-_'), '=');
    }
}
