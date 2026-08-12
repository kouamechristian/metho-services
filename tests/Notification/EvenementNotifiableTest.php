<?php

namespace App\Tests\Notification;

use App\Notification\CanalSms;
use App\Notification\Destinataire;
use App\Notification\EvenementNotifiable;
use App\Notification\MessageNotification;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Le contenu des notifications, et ce qu'il ne doit jamais contenir.
 */
class EvenementNotifiableTest extends TestCase
{
    /**
     * ─────────────────────────────────────────────────────────────────────
     *  LA PROPRIÉTÉ LA PLUS IMPORTANTE DE TOUT CE MODULE
     *
     *  Une notification s'affiche sur un écran **verrouillé**, à la vue de
     *  qui passe dans la rue. Y publier un montant, une adresse ou un
     *  téléphone reviendrait à les afficher en public.
     *
     *  Ce test ne peut pas prouver l'absence de toute donnée sensible — mais
     *  il attrape le cas concret : un chiffre glissé dans un texte. Le jour
     *  où quelqu'un écrira « Votre commande de 25 000 F arrive », il tombera.
     * ─────────────────────────────────────────────────────────────────────
     */
    public function testAucunTexteNeDivulgueDeMontant(): void
    {
        foreach (EvenementNotifiable::cases() as $evenement) {
            // Le titre porte « %s » pour le numéro de dossier, et lui seul.
            $titreSansJeton = str_replace('%s', '', $evenement->titre());

            self::assertDoesNotMatchRegularExpression(
                '/\d/',
                $titreSansJeton,
                sprintf('Le titre de %s contient un chiffre.', $evenement->value),
            );
            self::assertDoesNotMatchRegularExpression(
                '/\d/',
                $evenement->corps(),
                sprintf('Le corps de %s contient un chiffre.', $evenement->value),
            );
        }
    }

    /**
     * Aucune donnée du dossier ne s'injecte dans ces textes — sauf son numéro.
     *
     * ─────────────────────────────────────────────────────────────────────
     *  POURQUOI CETTE FORMULATION, ET NON UNE LISTE DE MOTS INTERDITS
     *
     *  Une liste noire attrape « adresse » dans « en route vers votre
     *  adresse », qui ne divulgue rien, et laisse passer « Livraison à
     *  %lieu% », qui divulgue tout. Elle se trompe dans les deux sens.
     *
     *  Ce qui compte n'est pas le vocabulaire mais la **forme** : ces textes
     *  sont des constantes. Le seul emplacement variable est le `%s` du
     *  titre, où va le numéro du dossier. Tant que c'est vrai, rien du
     *  dossier ne peut fuir sur un écran verrouillé.
     * ─────────────────────────────────────────────────────────────────────
     */
    public function testSeulLeNumeroDuDossierSInjecteDansCesTextes(): void
    {
        foreach (EvenementNotifiable::cases() as $evenement) {
            self::assertSame(
                1,
                substr_count($evenement->titre(), '%'),
                sprintf('%s : le titre ne doit porter qu\'un seul emplacement.',
                    $evenement->value),
            );

            self::assertStringNotContainsString(
                '%',
                $evenement->corps(),
                sprintf('%s : le corps doit être une constante, sans emplacement.',
                    $evenement->value),
            );
        }
    }

    /**
     * Aucune somme d'argent, même en toutes lettres.
     *
     * Le montant est la donnée qu'on est le plus tenté d'ajouter — « votre
     * commande de 25 000 F arrive » est plus informatif. Elle est aussi celle
     * qu'on ne veut surtout pas afficher devant qui passe.
     */
    public function testAucunTexteNeMentionneUneSomme(): void
    {
        foreach (EvenementNotifiable::cases() as $evenement) {
            $texte = $evenement->titre().' '.$evenement->corps();

            foreach (['FCFA', 'francs', 'montant'] as $mot) {
                self::assertStringNotContainsStringIgnoringCase(
                    $mot,
                    $texte,
                    sprintf('%s mentionne « %s ».', $evenement->value, $mot),
                );
            }
        }
    }

    public function testChaqueEvenementPorteUnTitreEtUnCorps(): void
    {
        foreach (EvenementNotifiable::cases() as $evenement) {
            self::assertStringContainsString('%s', $evenement->titre(),
                sprintf('%s : le titre doit porter le numéro du dossier.', $evenement->value));
            self::assertNotEmpty($evenement->corps(), $evenement->value);
        }
    }

    /**
     * Un titre trop long est tronqué par Android, et la fin porte souvent
     * l'information utile.
     */
    public function testLesTitresTiennentSurUneLigne(): void
    {
        foreach (EvenementNotifiable::cases() as $evenement) {
            $rendu = sprintf($evenement->titre(), '12345');

            self::assertLessThanOrEqual(
                48,
                mb_strlen($rendu),
                sprintf('Titre trop long pour %s : « %s ».', $evenement->value, $rendu),
            );
        }
    }

    public function testLeSmsEstSigneEtTientEnUnSegment(): void
    {
        foreach (EvenementNotifiable::cases() as $evenement) {
            $sms = $evenement->sms('12345');

            // Un message anonyme se prend pour du démarchage.
            self::assertStringContainsString('Metho Services', $sms, $evenement->value);

            // 160 caractères par segment facturé. Au-delà, le coût double
            // pour une information qui tenait.
            self::assertLessThanOrEqual(
                160,
                mb_strlen($sms),
                sprintf('SMS de %s sur deux segments : %d caractères.',
                    $evenement->value, mb_strlen($sms)),
            );
        }
    }

    public function testLaChargeUtilePermetDOuvrirLeBonEcran(): void
    {
        $message = MessageNotification::pour(
            EvenementNotifiable::COMMANDE_EN_LIVRAISON,
            'marche',
            42,
        );

        self::assertSame('commande_en_livraison', $message->donnees['evenement']);
        self::assertSame('marche', $message->donnees['pole']);
        self::assertSame('42', $message->donnees['dossier']);
        self::assertStringContainsString('42', $message->titre);
    }

    public function testSeulesLesAffectationsVisentLAgent(): void
    {
        $versLAgent = array_filter(
            EvenementNotifiable::cases(),
            static fn (EvenementNotifiable $e): bool => $e->viseLAgent(),
        );

        // L'affectation est le seul moment où un travail échoit à l'agent.
        // La suite, c'est lui qui la déclenche.
        self::assertCount(2, $versLAgent);
        self::assertContains(EvenementNotifiable::MISSION_AFFECTEE, $versLAgent);
        self::assertContains(EvenementNotifiable::COURSE_AFFECTEE, $versLAgent);
    }
}

/**
 * La passerelle SMS : mise au format international et refus prudent.
 */
class CanalSmsTest extends TestCase
{
    private function canal(callable $reponse, string $url = 'https://sms.test/envoi'): CanalSms
    {
        return new CanalSms(
            new MockHttpClient($reponse),
            new NullLogger(),
            $url,
            'cle-secrete',
            'MethoServ',
        );
    }

    private function message(): MessageNotification
    {
        return MessageNotification::pour(
            EvenementNotifiable::COMMANDE_EN_LIVRAISON,
            'marche',
            42,
        );
    }

    public function testUnNumeroLocalEstMisAuFormatInternational(): void
    {
        $envoye = null;

        $canal = $this->canal(function ($methode, $url, $options) use (&$envoye) {
            $envoye = json_decode($options['body'], true);

            return new MockResponse('{"ok":true}', ['http_code' => 200]);
        });

        $canal->envoyer(
            new Destinataire('Aya K.', [], '07 00 00 00 00'),
            $this->message(),
        );

        // Les passerelles exigent l'international ; les clients saisissent le
        // format local. La conversion se fait ici, pas dans chaque écran.
        self::assertSame('+2250700000000', $envoye['to']);
        self::assertSame('MethoServ', $envoye['from']);
    }

    public function testUnNumeroDejaInternationalEstConserve(): void
    {
        $envoye = null;

        $canal = $this->canal(function ($methode, $url, $options) use (&$envoye) {
            $envoye = json_decode($options['body'], true);

            return new MockResponse('{}', ['http_code' => 200]);
        });

        $canal->envoyer(
            new Destinataire('Aya K.', [], '+225 07 00 00 00 00'),
            $this->message(),
        );

        self::assertSame('+2250700000000', $envoye['to']);
    }

    public function testUnNumeroInexploitableNestPasEnvoye(): void
    {
        $appels = 0;

        $canal = $this->canal(function () use (&$appels) {
            ++$appels;

            return new MockResponse('{}', ['http_code' => 200]);
        });

        // Mieux vaut ne rien envoyer que d'expédier vers un numéro
        // reconstitué au jugé : un SMS mal adressé arrive chez quelqu'un, et
        // il porte le nom de l'agence.
        $resultat = $canal->envoyer(
            new Destinataire('Douteux', [], '123'),
            $this->message(),
        );

        self::assertFalse($resultat);
        self::assertSame(0, $appels);
    }

    public function testUnePasserelleNonConfigureeNenvoieRien(): void
    {
        $canal = $this->canal(
            fn () => new MockResponse('{}', ['http_code' => 200]),
            url: '',
        );

        self::assertFalse($canal->estConfigure());
        self::assertFalse($canal->envoyer(
            new Destinataire('Aya K.', [], '0700000000'),
            $this->message(),
        ));
    }

    public function testUnRefusDeLaPasserelleNeLevePas(): void
    {
        $canal = $this->canal(
            fn () => new MockResponse('{"erreur":"quota"}', ['http_code' => 402]),
        );

        // Un canal ne lève jamais : son échec ne doit pas remonter à la
        // transaction qui l'a déclenché.
        self::assertFalse($canal->envoyer(
            new Destinataire('Aya K.', [], '0700000000'),
            $this->message(),
        ));
    }

    public function testUnePanneReseauNeLevePas(): void
    {
        $canal = $this->canal(function () {
            throw new \Symfony\Component\HttpClient\Exception\TransportException('injoignable');
        });

        self::assertFalse($canal->envoyer(
            new Destinataire('Aya K.', [], '0700000000'),
            $this->message(),
        ));
    }
}
