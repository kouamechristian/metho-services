<?php

namespace App\Tests\Security\Google;

use App\Security\Google\ClesPubliquesGoogle;
use PHPUnit\Framework\TestCase;

/**
 * Conversion JWK → PEM.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  CE QUE CES TESTS ATTRAPENT
 *
 *  Google publie ses clés en JWK : deux grands entiers en base64url. OpenSSL,
 *  lui, attend une structure DER. Entre les deux, une poignée de primitives
 *  ASN.1 écrites à la main — le genre de code où une erreur d'un octet donne
 *  une clé qui *ressemble* à une clé et refuse toutes les signatures.
 *
 *  La vérification est donc un aller-retour : on part d'une clé produite par
 *  OpenSSL, on la décrit en JWK comme le ferait Google, on la reconvertit, et
 *  on exige de retomber exactement sur la même. Si un octet se perd en route,
 *  la comparaison le dit — et le dit *ici*, plutôt qu'en production sous la
 *  forme « toutes les connexions Google échouent ».
 * ─────────────────────────────────────────────────────────────────────────
 */
final class ClesPubliquesGoogleTest extends TestCase
{
    public function testUneCleReconvertieEstIdentiqueALOriginale(): void
    {
        $attendue = ForgeurDeJetons::clePublique();

        $obtenue = ClesPubliquesGoogle::pemDepuisJwk(ForgeurDeJetons::jwkDeLaClePublique());

        self::assertNotNull($obtenue, 'La conversion doit aboutir sur une clé RSA valide.');
        self::assertSame(
            self::normaliser($attendue),
            self::normaliser($obtenue),
            'La clé reconstruite depuis le JWK doit être exactement celle produite par OpenSSL.',
        );
    }

    /**
     * Le vrai juge : OpenSSL accepte-t-il la clé reconstruite, et vérifie-t-il
     * une signature avec ?
     */
    public function testLaCleReconstruiteVerifieUneSignature(): void
    {
        $pem = (string) ClesPubliquesGoogle::pemDepuisJwk(ForgeurDeJetons::jwkDeLaClePublique());

        openssl_sign('message à signer', $signature, ForgeurDeJetons::clePrivee(), \OPENSSL_ALGO_SHA256);

        self::assertSame(
            1,
            openssl_verify('message à signer', $signature, $pem, \OPENSSL_ALGO_SHA256),
            'La clé issue du JWK doit vérifier une signature produite par la clé privée correspondante.',
        );
    }

    /**
     * Un module dont le premier octet a le bit de poids fort allumé doit
     * recevoir un zéro devant, faute de quoi il serait lu comme un nombre
     * négatif. C'est l'erreur classique de l'encodage DER, et elle ne se
     * manifeste que sur la moitié des clés — donc une fois sur deux, au
     * hasard, en production.
     */
    public function testUnModuleDeBitFortAllumeResteUnNombrePositif(): void
    {
        $jwk = [
            'kty' => 'RSA',
            // 0xFF… : bit de poids fort à 1.
            'n' => rtrim(strtr(base64_encode(str_repeat("\xFF", 256)), '+/', '-_'), '='),
            'e' => 'AQAB',
        ];

        $pem = ClesPubliquesGoogle::pemDepuisJwk($jwk);

        self::assertNotNull($pem);
        self::assertNotFalse(
            openssl_pkey_get_public($pem),
            'OpenSSL doit savoir lire la clé : sans l\'octet de tête, l\'entier serait négatif.',
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function jwkInexploitables(): iterable
    {
        yield 'clé elliptique' => [['kty' => 'EC', 'crv' => 'P-256', 'x' => 'AQAB', 'y' => 'AQAB']];
        yield 'module absent' => [['kty' => 'RSA', 'e' => 'AQAB']];
        yield 'exposant absent' => [['kty' => 'RSA', 'n' => 'AQAB']];
        yield 'type absent' => [['n' => 'AQAB', 'e' => 'AQAB']];
    }

    /**
     * Un JWK qu'on ne sait pas convertir est écarté, pas converti de travers :
     * une clé approximative signalerait des signatures invalides sans qu'on
     * sache pourquoi.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('jwkInexploitables')]
    public function testUnJwkInexploitableEstEcarte(array $jwk): void
    {
        self::assertNull(ClesPubliquesGoogle::pemDepuisJwk($jwk));
    }

    /**
     * Les retours à la ligne du PEM diffèrent d'une plateforme à l'autre ;
     * seule la matière compte.
     */
    private static function normaliser(string $pem): string
    {
        return preg_replace('/\s+/', '', $pem) ?? '';
    }
}
