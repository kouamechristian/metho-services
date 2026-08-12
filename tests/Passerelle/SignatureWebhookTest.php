<?php

namespace App\Tests\Passerelle;

use App\Exception\SignatureWebhookInvalideException;
use App\Passerelle\SignatureWebhook;
use PHPUnit\Framework\TestCase;

/**
 * La signature est la **seule** authentification d'un endpoint public : ce
 * test est celui qui empêche quiconque de déclarer ses règlements confirmés.
 *
 * Sont éprouvés, dans l'ordre des attaques les plus probables : la signature
 * absente, la signature d'un autre, la charge utile modifiée après signature,
 * et le rejeu d'une notification authentique mais périmée.
 */
class SignatureWebhookTest extends TestCase
{
    private const SECRET = 'secret-de-webhook-tres-long-et-aleatoire';

    private SignatureWebhook $signatures;

    protected function setUp(): void
    {
        $this->signatures = new SignatureWebhook();
    }

    // ---------------------------------------------------------------------
    // Signature simple
    // ---------------------------------------------------------------------

    public function testUneSignatureValideEstAcceptee(): void
    {
        $corps = '{"order_id":"abc","status":"SUCCESS"}';

        $this->signatures->verifier($corps, $this->signer($corps), self::SECRET);
        $this->addToAssertionCount(1);
    }

    public function testLePrefixeDAlgorithmeEstTolere(): void
    {
        $corps = '{"order_id":"abc"}';

        $this->signatures->verifier($corps, 'sha256='.$this->signer($corps), self::SECRET);
        $this->addToAssertionCount(1);
    }

    public function testLaCasseDuCondensatNEmpechePasLaVerification(): void
    {
        $corps = '{"order_id":"abc"}';

        $this->signatures->verifier($corps, strtoupper($this->signer($corps)), self::SECRET);
        $this->addToAssertionCount(1);
    }

    public function testUneSignatureAbsenteEstRefusee(): void
    {
        $this->expectException(SignatureWebhookInvalideException::class);
        $this->expectExceptionMessageMatches('/absente/');

        $this->signatures->verifier('{"a":1}', '', self::SECRET);
    }

    public function testUneSignatureFabriqueeAvecUnAutreSecretEstRefusee(): void
    {
        $corps = '{"order_id":"abc","status":"SUCCESS"}';
        $forgee = hash_hmac('sha256', $corps, 'secret-de-lattaquant');

        $this->expectException(SignatureWebhookInvalideException::class);
        $this->expectExceptionMessageMatches('/invalide/');

        $this->signatures->verifier($corps, $forgee, self::SECRET);
    }

    /**
     * Le cas qui compte vraiment : une notification authentique interceptée,
     * puis modifiée pour gonfler le montant.
     */
    public function testUneChargeUtileAltereeApresSignatureEstRefusee(): void
    {
        $original = '{"order_id":"abc","amount":1000}';
        $signature = $this->signer($original);
        $altere = '{"order_id":"abc","amount":900000}';

        $this->expectException(SignatureWebhookInvalideException::class);

        $this->signatures->verifier($altere, $signature, self::SECRET);
    }

    /**
     * Un seul octet de différence suffit — y compris un espace, ce qui
     * justifie de signer le corps **brut** et jamais une charge re-sérialisée.
     */
    public function testUnEspaceDeDifferenceSuffitAInvaliderLaSignature(): void
    {
        $corps = '{"order_id":"abc"}';
        $signature = $this->signer($corps);

        $this->expectException(SignatureWebhookInvalideException::class);

        $this->signatures->verifier('{"order_id": "abc"}', $signature, self::SECRET);
    }

    // ---------------------------------------------------------------------
    // Signature horodatée
    // ---------------------------------------------------------------------

    public function testUneSignatureHorodateeValideEstAcceptee(): void
    {
        $corps = '{"data":{"client_reference":"abc"}}';
        $horodatage = time();

        $this->signatures->verifierHorodatee(
            $corps,
            $this->enTeteHorodate($corps, $horodatage),
            self::SECRET,
        );
        $this->addToAssertionCount(1);
    }

    public function testLOrdreDesElementsDeLEnTeteEstIndifferent(): void
    {
        $corps = '{"data":{}}';
        $horodatage = time();
        $condensat = hash_hmac('sha256', $horodatage.$corps, self::SECRET);

        $this->signatures->verifierHorodatee(
            $corps,
            sprintf('v1=%s, t=%d', $condensat, $horodatage),
            self::SECRET,
        );
        $this->addToAssertionCount(1);
    }

    public function testUnEnTeteHorodateMalFormeEstRefuse(): void
    {
        foreach (['', 'n-importe-quoi', 't=1735689600', 'v1=abcdef'] as $enTete) {
            try {
                $this->signatures->verifierHorodatee('{"a":1}', $enTete, self::SECRET);
                $this->fail(sprintf('L\'en-tête « %s » aurait dû être refusé.', $enTete));
            } catch (SignatureWebhookInvalideException $refus) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Le rejeu : la signature est authentique, mais la notification date. Sans
     * fenêtre de tolérance, une capture servirait indéfiniment.
     */
    public function testUneNotificationRejoueeHorsFenetreEstRefusee(): void
    {
        $corps = '{"data":{"client_reference":"abc"}}';
        $vieux = time() - SignatureWebhook::TOLERANCE_SECONDES - 60;

        $this->expectException(SignatureWebhookInvalideException::class);
        $this->expectExceptionMessageMatches('/tolérance/');

        $this->signatures->verifierHorodatee($corps, $this->enTeteHorodate($corps, $vieux), self::SECRET);
    }

    public function testUneNotificationDateeDuFuturEstRefusee(): void
    {
        $corps = '{"data":{}}';
        $futur = time() + SignatureWebhook::TOLERANCE_SECONDES + 60;

        $this->expectException(SignatureWebhookInvalideException::class);

        $this->signatures->verifierHorodatee($corps, $this->enTeteHorodate($corps, $futur), self::SECRET);
    }

    public function testUneNotificationDansLaFenetreResteAcceptee(): void
    {
        $corps = '{"data":{}}';

        foreach ([-SignatureWebhook::TOLERANCE_SECONDES + 5, -30, 0, 30] as $decalage) {
            $horodatage = time() + $decalage;

            $this->signatures->verifierHorodatee(
                $corps,
                $this->enTeteHorodate($corps, $horodatage),
                self::SECRET,
            );
            $this->addToAssertionCount(1);
        }
    }

    /**
     * L'horodatage entre dans le condensat : le déplacer invalide la
     * signature. Sans cela, il suffirait de réécrire « t » pour rafraîchir
     * une capture.
     */
    public function testDeplacerLHorodatageInvalideLaSignature(): void
    {
        $corps = '{"data":{}}';
        $horodatage = time();
        $condensat = hash_hmac('sha256', $horodatage.$corps, self::SECRET);

        $this->expectException(SignatureWebhookInvalideException::class);

        $this->signatures->verifierHorodatee(
            $corps,
            sprintf('t=%d, v1=%s', $horodatage - 10, $condensat),
            self::SECRET,
        );
    }

    public function testUnHorodatageIllisibleEstRefuse(): void
    {
        $this->expectException(SignatureWebhookInvalideException::class);
        $this->expectExceptionMessageMatches('/[Hh]orodatage/');

        $this->signatures->verifierFraicheur(0);
    }

    private function signer(string $corps): string
    {
        return hash_hmac('sha256', $corps, self::SECRET);
    }

    private function enTeteHorodate(string $corps, int $horodatage): string
    {
        return sprintf('t=%d, v1=%s', $horodatage, hash_hmac('sha256', $horodatage.$corps, self::SECRET));
    }
}
