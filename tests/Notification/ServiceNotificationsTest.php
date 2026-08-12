<?php

namespace App\Tests\Notification;

use App\Notification\CanalNotification;
use App\Notification\Destinataire;
use App\Notification\EvenementNotifiable;
use App\Notification\MessageNotification;
use App\Notification\ServiceNotifications;
use App\Repository\AppareilMobileRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * L'arbitrage entre les canaux.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  LES TROIS PROPRIÉTÉS QUI COMPTENT
 *
 *  1. **Le push d'abord, le SMS seulement à défaut.** Un client qui a
 *     l'application n'a pas besoin d'un SMS payant pour la même information,
 *     et recevoir les deux agace.
 *  2. **Le SMS reste rare.** Il se facture à l'unité et arrive sans qu'on
 *     puisse le refuser : trois événements sur neuf le justifient.
 *  3. **Rien ne remonte jamais.** Notifier est un service rendu ; une panne
 *     de Firebase ne doit pas empêcher un collecteur de déclarer une
 *     livraison.
 * ─────────────────────────────────────────────────────────────────────────
 */
class ServiceNotificationsTest extends TestCase
{
    /**
     * Canal scriptable : dit s'il est configuré, s'il peut joindre, et
     * enregistre ce qu'on lui a demandé d'envoyer.
     */
    private function canal(
        string $nom,
        bool $configure = true,
        bool $peutJoindre = true,
        bool $reussit = true,
        ?\Throwable $leve = null,
        array &$envois = [],
    ): CanalNotification {
        return new class($nom, $configure, $peutJoindre, $reussit, $leve, $envois)
            implements CanalNotification {
            public function __construct(
                private string $nom,
                private bool $configure,
                private bool $peutJoindre,
                private bool $reussit,
                private ?\Throwable $leve,
                private array &$envois,
            ) {
            }

            public function nom(): string
            {
                return $this->nom;
            }

            public function estConfigure(): bool
            {
                return $this->configure;
            }

            public function peutJoindre(Destinataire $destinataire): bool
            {
                return $this->peutJoindre;
            }

            public function envoyer(Destinataire $d, MessageNotification $m): bool
            {
                if (null !== $this->leve) {
                    throw $this->leve;
                }

                $this->envois[] = $this->nom;

                return $this->reussit;
            }
        };
    }

    private function service(array $canaux): ServiceNotifications
    {
        return new ServiceNotifications(
            $canaux,
            $this->createMock(AppareilMobileRepository::class),
            new NullLogger(),
        );
    }

    private function message(
        EvenementNotifiable $evenement = EvenementNotifiable::COMMANDE_EN_LIVRAISON,
    ): MessageNotification {
        return MessageNotification::pour($evenement, 'marche', 42);
    }

    private function avecTout(): Destinataire
    {
        return new Destinataire('Aya K.', ['jeton-1'], '0700000000', 5);
    }

    // -----------------------------------------------------------------
    // L'ordre des canaux
    // -----------------------------------------------------------------

    public function testLePushEstPrivilegieQuandLApplicationEstInstallee(): void
    {
        $envois = [];
        $service = $this->service([
            $this->canal('push', envois: $envois),
            $this->canal('sms', envois: $envois),
        ]);

        $service->envoyer($this->avecTout(), $this->message());

        self::assertSame(['push'], $envois, 'Le SMS ne doit pas doubler le push.');
    }

    public function testLeSmsPrendLeRelaisQuandLeDestinataireNaPasLApplication(): void
    {
        $envois = [];
        $service = $this->service([
            $this->canal('push', peutJoindre: false, envois: $envois),
            $this->canal('sms', envois: $envois),
        ]);

        $service->envoyer(
            new Destinataire('Aya K.', [], '0700000000'),
            $this->message(),
        );

        self::assertSame(['sms'], $envois);
    }

    public function testLeSmsPrendLeRelaisQuandLePushEchoue(): void
    {
        // L'appareil existe mais Firebase l'a refusé : le client doit être
        // prévenu quand même, quitte à payer un SMS.
        $envois = [];
        $service = $this->service([
            $this->canal('push', reussit: false, envois: $envois),
            $this->canal('sms', envois: $envois),
        ]);

        $service->envoyer($this->avecTout(), $this->message());

        self::assertSame(['push', 'sms'], $envois);
    }

    public function testUnCanalNonConfigureEstIgnoreEnSilence(): void
    {
        // C'est ce qui permet de déployer sans passerelle SMS sans rien casser.
        $envois = [];
        $service = $this->service([
            $this->canal('push', configure: false, envois: $envois),
            $this->canal('sms', envois: $envois),
        ]);

        $service->envoyer($this->avecTout(), $this->message());

        self::assertSame(['sms'], $envois);
    }

    // -----------------------------------------------------------------
    // Le SMS reste rare
    // -----------------------------------------------------------------

    public function testUnEvenementQuiNeJustifiePasDeSmsNenDeclenchePas(): void
    {
        $envois = [];
        $service = $this->service([
            $this->canal('push', peutJoindre: false, envois: $envois),
            $this->canal('sms', envois: $envois),
        ]);

        // « Agent affecté » n'appelle ni action ni présence : le client
        // l'apprendra en ouvrant l'application, ou par l'appel du collecteur.
        $service->envoyer(
            new Destinataire('Aya K.', [], '0700000000'),
            $this->message(EvenementNotifiable::COMMANDE_AFFECTEE),
        );

        self::assertSame([], $envois);
    }

    public function testSeulsTroisEvenementsJustifientUnSms(): void
    {
        $avecSms = array_filter(
            EvenementNotifiable::cases(),
            static fn (EvenementNotifiable $e): bool => $e->justifieUnSms(),
        );

        self::assertCount(3, $avecSms);
        self::assertContains(EvenementNotifiable::COMMANDE_CONFIRMEE, $avecSms);
        self::assertContains(EvenementNotifiable::COMMANDE_EN_LIVRAISON, $avecSms);
        self::assertContains(EvenementNotifiable::COMMANDE_LIVREE, $avecSms);
    }

    public function testLeSmsPeutEtreInterditPourUnDestinataire(): void
    {
        // Cas de l'agent : il a l'application, c'est son outil de travail.
        // Lui envoyer un SMS payant à chaque affectation coûterait sans rien
        // apporter.
        $envois = [];
        $service = $this->service([
            $this->canal('push', peutJoindre: false, envois: $envois),
            $this->canal('sms', envois: $envois),
        ]);

        $service->envoyer(
            new Destinataire('Koffi N.', [], '0700000000'),
            $this->message(EvenementNotifiable::COMMANDE_LIVREE),
            avecSms: false,
        );

        self::assertSame([], $envois);
    }

    // -----------------------------------------------------------------
    // Rien ne remonte jamais
    // -----------------------------------------------------------------

    public function testUnCanalQuiLeveNeFaitPasEchouerLEnvoi(): void
    {
        $envois = [];
        $service = $this->service([
            $this->canal('push', leve: new \RuntimeException('Firebase HS'), envois: $envois),
            $this->canal('sms', envois: $envois),
        ]);

        // Le contrat dit qu'un canal ne lève pas ; on ne fait pas confiance
        // sur parole. L'exception est absorbée, et le SMS prend le relais.
        $service->envoyer($this->avecTout(), $this->message());

        self::assertSame(['sms'], $envois);
    }

    public function testUnDestinataireInjoignableNeFaitRienEchouer(): void
    {
        $envois = [];
        $service = $this->service([$this->canal('push', envois: $envois)]);

        // Un client saisi au comptoir sans téléphone, cela existe.
        $service->envoyer(new Destinataire('Sans contact'), $this->message());

        self::assertSame([], $envois);
    }

    public function testAucunCanalDisponibleNeFaitRienEchouer(): void
    {
        $this->expectNotToPerformAssertions();

        $this->service([])->envoyer($this->avecTout(), $this->message());
    }

    // -----------------------------------------------------------------
    // Diagnostic
    // -----------------------------------------------------------------

    public function testSeulsLesCanauxConfiguresSontAnnonces(): void
    {
        $service = $this->service([
            $this->canal('push'),
            $this->canal('sms', configure: false),
        ]);

        self::assertSame(['push'], $service->canauxConfigures());
    }
}
