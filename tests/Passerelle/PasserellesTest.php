<?php

namespace App\Tests\Passerelle;

use App\Entity\Client;
use App\Entity\MontantFige;
use App\Entity\Paiement;
use App\Entity\Prestation;
use App\Enum\MoyenPaiement;
use App\Enum\StatutPaiement;
use App\Enum\TypePaiement;
use App\Enum\TypePrestation;
use App\Exception\PasserelleNonConfigureeException;
use App\Exception\SignatureWebhookInvalideException;
use App\Exception\TransactionPasserelleException;
use App\Passerelle\ConfigurationPasserelle;
use App\Passerelle\MtnMomoGateway;
use App\Passerelle\OrangeMoneyGateway;
use App\Passerelle\Passerelles;
use App\Passerelle\PaymentGatewayInterface;
use App\Passerelle\ReferenceInterne;
use App\Passerelle\SignatureWebhook;
use App\Passerelle\WaveGateway;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Chaque opérateur est éprouvé sur les trois gestes qui lui sont propres :
 * ouvrir une transaction, authentifier une notification, et traduire son
 * vocabulaire de statuts.
 *
 * Aucun appel réseau réel : le client HTTP est simulé. Ce qui est vérifié,
 * c'est ce que l'application **envoie** et ce qu'elle **comprend**, pas la
 * disponibilité des opérateurs.
 */
class PasserellesTest extends TestCase
{
    private const SECRET = 'secret-de-webhook';

    // ---------------------------------------------------------------------
    // Registre
    // ---------------------------------------------------------------------

    public function testLeRegistreResoutChaqueMoyenEtChaqueSegmentDUrl(): void
    {
        $registre = new Passerelles([$this->wave(), $this->orange(), $this->mtn()]);

        $this->assertInstanceOf(WaveGateway::class, $registre->pour(MoyenPaiement::WAVE));
        $this->assertInstanceOf(OrangeMoneyGateway::class, $registre->pour(MoyenPaiement::ORANGE_MONEY));
        $this->assertInstanceOf(MtnMomoGateway::class, $registre->pour(MoyenPaiement::MTN_MOMO));

        // Le segment d'URL admet le tiret comme le souligné.
        $this->assertSame(MoyenPaiement::ORANGE_MONEY, $registre->parSegment('orange-money')->moyen());
        $this->assertSame(MoyenPaiement::ORANGE_MONEY, $registre->parSegment('orange_money')->moyen());
        $this->assertSame(MoyenPaiement::MTN_MOMO, $registre->parSegment('MTN-MOMO')->moyen());
    }

    public function testUnSegmentInconnuNeResoutRien(): void
    {
        $this->expectException(PasserelleNonConfigureeException::class);

        (new Passerelles([$this->wave()]))->parSegment('paypal');
    }

    public function testLEspeceNEstCouverteParAucunePasserelle(): void
    {
        $registre = new Passerelles([$this->wave(), $this->orange(), $this->mtn()]);

        $this->assertFalse($registre->couvre(MoyenPaiement::ESPECES));
        $this->assertFalse(MoyenPaiement::ESPECES->estElectronique());
    }

    public function testSeulesLesPasserellesAvecClesSontProposees(): void
    {
        $registre = new Passerelles([
            $this->wave(),
            $this->orange(configuration: new ConfigurationPasserelle()), // sans clés
            $this->mtn(),
        ]);

        $this->assertSame(
            [MoyenPaiement::WAVE, MoyenPaiement::MTN_MOMO],
            $registre->moyensDisponibles(),
        );
    }

    // ---------------------------------------------------------------------
    // Wave
    // ---------------------------------------------------------------------

    public function testWaveOuvreUneSessionEtRendUneUrlDePaiement(): void
    {
        $requetes = [];
        $passerelle = $this->wave(reponses: [
            new MockResponse(json_encode([
                'id' => 'cos-1a2b3c',
                'wave_launch_url' => 'https://pay.wave.com/c/cos-1a2b3c',
                'payment_status' => 'processing',
            ]), ['http_code' => 201]),
        ], requetes: $requetes);

        $initiation = $passerelle->initier($this->paiement(50000), '+2250700000000', 'https://metho.ci/retour');

        $this->assertTrue(ReferenceInterne::estValide($initiation->referenceInterne));
        $this->assertSame('cos-1a2b3c', $initiation->referenceOperateur);
        $this->assertSame('https://pay.wave.com/c/cos-1a2b3c', $initiation->urlPaiement);
        $this->assertTrue($initiation->exigeUneRedirection());

        // Ce que Wave a réellement reçu.
        $envoye = json_decode($requetes[0]['options']['body'], true);
        $this->assertSame('50000', $envoye['amount']);
        $this->assertSame('XOF', $envoye['currency']);
        $this->assertSame($initiation->referenceInterne, $envoye['client_reference']);
    }

    public function testWaveSansUrlDePaiementEstUneErreur(): void
    {
        $passerelle = $this->wave(reponses: [
            new MockResponse(json_encode(['id' => 'cos-1']), ['http_code' => 201]),
        ]);

        $this->expectException(TransactionPasserelleException::class);
        $this->expectExceptionMessageMatches('/URL de paiement/');

        $passerelle->initier($this->paiement(50000), '+2250700000000', 'https://metho.ci/retour');
    }

    public function testWaveAuthentifieSaNotificationHorodatee(): void
    {
        $corps = json_encode([
            'type' => 'checkout.session.completed',
            'data' => ['id' => 'cos-1', 'client_reference' => 'ref-1', 'payment_status' => 'succeeded', 'amount' => '50000'],
        ]);
        $horodatage = time();
        $signature = sprintf('t=%d, v1=%s', $horodatage, hash_hmac('sha256', $horodatage.$corps, self::SECRET));

        $passerelle = $this->wave();
        $requete = $this->requete($corps, [WaveGateway::EN_TETE_SIGNATURE => $signature]);

        $passerelle->verifierSignature($requete);

        $evenement = $passerelle->interpreter($requete);
        $this->assertSame('ref-1', $evenement->referenceInterne);
        $this->assertSame(StatutPaiement::CONFIRME, $evenement->statut);
        $this->assertSame('cos-1', $evenement->referenceOperateur);
        $this->assertSame(50000, $evenement->montant);
    }

    public function testWaveRefuseUneNotificationSansEnTeteDeSignature(): void
    {
        $this->expectException(SignatureWebhookInvalideException::class);
        $this->expectExceptionMessageMatches('/Wave-Signature/');

        $this->wave()->verifierSignature($this->requete('{"data":{}}'));
    }

    public function testWaveRefuseDeVerifierSansSecretConfigure(): void
    {
        $sansSecret = $this->wave(configuration: new ConfigurationPasserelle(
            cleApi: 'cle',
            urlBase: 'https://api.wave.test',
        ));

        $this->expectException(PasserelleNonConfigureeException::class);

        $sansSecret->verifierSignature($this->requete('{}', [WaveGateway::EN_TETE_SIGNATURE => 't=1, v1=x']));
    }

    public function testWaveRefuseUneNotificationSansClientReference(): void
    {
        $this->expectException(TransactionPasserelleException::class);
        $this->expectExceptionMessageMatches('/client_reference/');

        $this->wave()->interpreter($this->requete('{"data":{"payment_status":"succeeded"}}'));
    }

    // ---------------------------------------------------------------------
    // Orange Money
    // ---------------------------------------------------------------------

    public function testOrangeMoneyOuvreUneCommandeEtConserveLePayToken(): void
    {
        $requetes = [];
        $passerelle = $this->orange(reponses: [
            new MockResponse(json_encode([
                'payment_url' => 'https://webpayment.orange.ci/pay/1234',
                'pay_token' => 'tok-9876',
                'notif_token' => 'notif-1',
            ])),
        ], requetes: $requetes);

        $initiation = $passerelle->initier($this->paiement(75000), '+2250700000000', 'https://metho.ci/retour');

        $this->assertSame('tok-9876', $initiation->referenceOperateur);
        $this->assertSame('https://webpayment.orange.ci/pay/1234', $initiation->urlPaiement);

        $envoye = json_decode($requetes[0]['options']['body'], true);
        $this->assertSame(75000, $envoye['amount']);
        $this->assertSame($initiation->referenceInterne, $envoye['order_id']);
        $this->assertSame('cle-marchand', $envoye['merchant_key']);
    }

    public function testOrangeMoneyAuthentifieEtTraduitSaNotification(): void
    {
        $corps = json_encode(['order_id' => 'ref-2', 'status' => 'SUCCESS', 'txnid' => 'OM-42', 'amount' => 75000]);
        $passerelle = $this->orange();
        $requete = $this->requete($corps, [
            OrangeMoneyGateway::EN_TETE_SIGNATURE => hash_hmac('sha256', $corps, self::SECRET),
        ]);

        $passerelle->verifierSignature($requete);

        $evenement = $passerelle->interpreter($requete);
        $this->assertSame('ref-2', $evenement->referenceInterne);
        $this->assertSame(StatutPaiement::CONFIRME, $evenement->statut);
        $this->assertSame('OM-42', $evenement->referenceOperateur);
        $this->assertSame(75000, $evenement->montant);
    }

    public function testOrangeMoneyRefuseUneSignatureErronee(): void
    {
        $corps = '{"order_id":"ref-2","status":"SUCCESS"}';

        $this->expectException(SignatureWebhookInvalideException::class);

        $this->orange()->verifierSignature($this->requete($corps, [
            OrangeMoneyGateway::EN_TETE_SIGNATURE => hash_hmac('sha256', $corps, 'mauvais-secret'),
        ]));
    }

    // ---------------------------------------------------------------------
    // MTN MoMo
    // ---------------------------------------------------------------------

    public function testMtnEmetUneDemandeSurLeTelephoneSansUrlDePaiement(): void
    {
        $requetes = [];
        $passerelle = $this->mtn(reponses: [
            new MockResponse(json_encode(['access_token' => 'jeton-1', 'expires_in' => 3600])),
            new MockResponse('', ['http_code' => 202]),
        ], requetes: $requetes);

        $initiation = $passerelle->initier($this->paiement(30000), '+225 07 00 00 00 00', 'https://metho.ci/callback');

        // MTN impose un UUID : c'est aussi la clé d'interrogation du statut.
        $this->assertTrue(ReferenceInterne::estValide($initiation->referenceInterne));
        $this->assertSame($initiation->referenceInterne, $initiation->referenceOperateur);
        $this->assertFalse($initiation->exigeUneRedirection(), 'Le client valide sur son téléphone.');

        // Le jeton est demandé d'abord, la transaction ensuite.
        $this->assertStringContainsString('/collection/token/', $requetes[0]['url']);
        $this->assertStringContainsString('/collection/v1_0/requesttopay', $requetes[1]['url']);

        $envoye = json_decode($requetes[1]['options']['body'], true);
        $this->assertSame('30000', $envoye['amount']);
        // Numéro ramené au MSISDN attendu : ni « + », ni espaces, ni zéro initial.
        $this->assertSame('2250700000000', $envoye['payer']['partyId']);
        $this->assertSame($initiation->referenceInterne, $envoye['externalId']);
    }

    public function testLeJetonMtnEstReutiliseTantQuIlEstValide(): void
    {
        $requetes = [];
        $passerelle = $this->mtn(reponses: [
            new MockResponse(json_encode(['access_token' => 'jeton-1', 'expires_in' => 3600])),
            new MockResponse('', ['http_code' => 202]),
            new MockResponse('', ['http_code' => 202]),
        ], requetes: $requetes);

        $passerelle->initier($this->paiement(1000), '+2250700000000', 'https://metho.ci/callback');
        $passerelle->initier($this->paiement(2000), '+2250700000000', 'https://metho.ci/callback');

        $this->assertCount(3, $requetes, 'Un seul jeton pour deux transactions.');
        $this->assertSame(1, substr_count(implode(' ', array_column($requetes, 'url')), '/collection/token/'));
    }

    /**
     * MTN ne signant pas ses callbacks de façon normalisée, la notification
     * n'est qu'un signal : l'état réel est relu auprès de l'API.
     */
    public function testMtnExigeUneConfirmationParStatut(): void
    {
        $this->assertTrue($this->mtn()->exigeUneConfirmationParStatut());
        $this->assertFalse($this->wave()->exigeUneConfirmationParStatut());
        $this->assertFalse($this->orange()->exigeUneConfirmationParStatut());
    }

    public function testMtnAccepteUnCallbackNonSigneQuandAucunSecretNEstConfigure(): void
    {
        $sansSecret = $this->mtn(configuration: new ConfigurationPasserelle(
            cleApi: 'cle',
            urlBase: 'https://api.mtn.test',
        ));

        $sansSecret->verifierSignature($this->requete('{"externalId":"ref-3","status":"SUCCESSFUL"}'));
        $this->addToAssertionCount(1);
    }

    /**
     * Dès qu'un secret existe, la signature devient obligatoire : on ne
     * retombe jamais silencieusement sur le mode non signé.
     */
    public function testMtnExigeLaSignatureDesQuUnSecretEstConfigure(): void
    {
        $this->expectException(SignatureWebhookInvalideException::class);
        $this->expectExceptionMessageMatches('/absent/');

        $this->mtn()->verifierSignature($this->requete('{"externalId":"ref-3"}'));
    }

    public function testMtnInterrogeLeStatutDUneTransaction(): void
    {
        $passerelle = $this->mtn(reponses: [
            new MockResponse(json_encode(['access_token' => 'jeton-1', 'expires_in' => 3600])),
            new MockResponse(json_encode([
                'externalId' => 'ref-4',
                'status' => 'SUCCESSFUL',
                'amount' => '30000',
                'financialTransactionId' => 'FT-77',
            ])),
        ]);

        $paiement = $this->paiement(30000)->setReferenceInterne('ref-4');
        $evenement = $passerelle->verifierStatut($paiement);

        $this->assertSame('ref-4', $evenement->referenceInterne);
        $this->assertSame(StatutPaiement::CONFIRME, $evenement->statut);
        $this->assertSame('FT-77', $evenement->referenceOperateur);
        $this->assertSame(30000, $evenement->montant);
    }

    // ---------------------------------------------------------------------
    // Traduction des statuts
    // ---------------------------------------------------------------------

    /**
     * Un libellé que nous ne connaissons pas laisse la transaction en cours.
     * Le traiter comme un échec ferait échouer un paiement peut-être abouti —
     * l'erreur la plus coûteuse des trois.
     */
    public function testUnStatutInconnuLaisseLaTransactionEnCours(): void
    {
        $cas = [
            [$this->wave(), '{"data":{"client_reference":"r","payment_status":"quelque_chose_de_neuf"}}'],
            [$this->orange(), '{"order_id":"r","status":"NOUVEAU_STATUT"}'],
            [$this->mtn(), '{"externalId":"r","status":"INATTENDU"}'],
        ];

        foreach ($cas as [$passerelle, $corps]) {
            $evenement = $passerelle->interpreter($this->requete($corps));

            $this->assertSame(
                StatutPaiement::EN_ATTENTE,
                $evenement->statut,
                sprintf('%s devrait rester en attente.', $passerelle->moyen()->libelle()),
            );
            $this->assertTrue($evenement->estEnCours());
        }
    }

    public function testChaqueOperateurTraduitSesEchecs(): void
    {
        $cas = [
            [$this->wave(), '{"data":{"client_reference":"r","payment_status":"failed"}}'],
            [$this->orange(), '{"order_id":"r","status":"FAILED"}'],
            [$this->mtn(), '{"externalId":"r","status":"REJECTED"}'],
        ];

        foreach ($cas as [$passerelle, $corps]) {
            $evenement = $passerelle->interpreter($this->requete($corps));

            $this->assertTrue(
                $evenement->estEchec(),
                sprintf('%s devrait signaler un échec.', $passerelle->moyen()->libelle()),
            );
        }
    }

    // ---------------------------------------------------------------------
    // Configuration
    // ---------------------------------------------------------------------

    public function testUnePasserelleSansClesRefuseDInitier(): void
    {
        $vide = $this->wave(configuration: new ConfigurationPasserelle());

        $this->assertFalse($vide->estConfiguree());

        $this->expectException(PasserelleNonConfigureeException::class);
        $this->expectExceptionMessageMatches('/docs\/paiements\.md/');

        $vide->initier($this->paiement(1000), '+2250700000000', 'https://metho.ci/retour');
    }

    public function testLesReferencesInternesSontUniquesEtImprevisibles(): void
    {
        $references = [];

        for ($i = 0; $i < 200; ++$i) {
            $reference = ReferenceInterne::generer();
            $this->assertTrue(ReferenceInterne::estValide($reference));
            $references[$reference] = true;
        }

        $this->assertCount(200, $references, 'Deux références identiques rendraient un rattachement ambigu.');
        $this->assertFalse(ReferenceInterne::estValide('reference-1'));
    }

    // ---------------------------------------------------------------------
    // Fabriques
    // ---------------------------------------------------------------------

    /**
     * @param list<MockResponse>          $reponses
     * @param array<int, array{url: string, options: array<string, mixed>}> $requetes
     */
    private function wave(
        array $reponses = [],
        ?ConfigurationPasserelle $configuration = null,
        array &$requetes = [],
    ): WaveGateway {
        return new WaveGateway(
            $this->client($reponses, $requetes),
            $configuration ?? new ConfigurationPasserelle(
                cleApi: 'cle-wave',
                secretWebhook: self::SECRET,
                urlBase: 'https://api.wave.test',
            ),
            new SignatureWebhook(),
            new NullLogger(),
        );
    }

    /**
     * @param list<MockResponse> $reponses
     * @param array<int, array{url: string, options: array<string, mixed>}> $requetes
     */
    private function orange(
        array $reponses = [],
        ?ConfigurationPasserelle $configuration = null,
        array &$requetes = [],
    ): OrangeMoneyGateway {
        return new OrangeMoneyGateway(
            $this->client($reponses, $requetes),
            $configuration ?? new ConfigurationPasserelle(
                cleApi: 'cle-orange',
                secretWebhook: self::SECRET,
                urlBase: 'https://api.orange.test',
                identifiantMarchand: 'cle-marchand',
            ),
            new SignatureWebhook(),
            new NullLogger(),
        );
    }

    /**
     * @param list<MockResponse> $reponses
     * @param array<int, array{url: string, options: array<string, mixed>}> $requetes
     */
    private function mtn(
        array $reponses = [],
        ?ConfigurationPasserelle $configuration = null,
        array &$requetes = [],
    ): MtnMomoGateway {
        return new MtnMomoGateway(
            $this->client($reponses, $requetes),
            $configuration ?? new ConfigurationPasserelle(
                cleApi: 'cle-mtn',
                secretWebhook: self::SECRET,
                urlBase: 'https://api.mtn.test',
                identifiantMarchand: 'utilisateur-mtn',
                cleAbonnement: 'abonnement-mtn',
                environnement: 'sandbox',
            ),
            new SignatureWebhook(),
            new NullLogger(),
        );
    }

    /**
     * @param list<MockResponse>                                            $reponses
     * @param array<int, array{url: string, options: array<string, mixed>}> $requetes
     */
    private function client(array $reponses, array &$requetes): MockHttpClient
    {
        return new MockHttpClient(
            function (string $methode, string $url, array $options) use (&$reponses, &$requetes): MockResponse {
                $requetes[] = ['methode' => $methode, 'url' => $url, 'options' => $options];

                return array_shift($reponses) ?? new MockResponse('{}');
            }
        );
    }

    /**
     * @param array<string, string> $enTetes
     */
    private function requete(string $corps, array $enTetes = []): Request
    {
        $serveur = [];

        foreach ($enTetes as $nom => $valeur) {
            $serveur['HTTP_'.strtoupper(str_replace('-', '_', $nom))] = $valeur;
        }

        return new Request([], [], [], [], [], $serveur, $corps);
    }

    private function paiement(int $montant): Paiement
    {
        return new Paiement(
            new Prestation(
                (new Client())->setNom('Kouassi SARL')->setLieuHabitation('Abidjan'),
                TypePrestation::AUDIOVISUEL,
                new MontantFige($montant, 'Reportage'),
            ),
            $montant,
            MoyenPaiement::WAVE,
            TypePaiement::ACOMPTE,
        );
    }
}
