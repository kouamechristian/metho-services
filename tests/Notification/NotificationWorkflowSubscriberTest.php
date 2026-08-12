<?php

namespace App\Tests\Notification;

use App\Entity\Client;
use App\Entity\CommandeMarche;
use App\Entity\MontantFige;
use App\Entity\Prestation;
use App\Enum\TypePrestation;
use App\EventSubscriber\NotificationWorkflowSubscriber;
use App\Message\NotificationAEnvoyer;
use App\Notification\EvenementNotifiable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\Event\CompletedEvent;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\Transition;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Le branchement entre les workflows et les notifications.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  CE QU'IL FAUT VÉRIFIER ICI
 *
 *  Une commande passe « en livraison » depuis trois endroits : le back
 *  office, l'API mobile de l'agent, et demain peut-être un traitement
 *  automatique. Brancher la notification sur la **machine à états** plutôt
 *  que sur les appelants est ce qui garantit qu'aucun chemin n'est oublié.
 *
 *  Restent deux risques que ces tests couvrent :
 *
 *   • notifier trop — chaque transition déclenchant un message, jusqu'à ce
 *     que l'utilisateur coupe tout ;
 *   • faire échouer une transition parce que la mise en file a échoué.
 * ═════════════════════════════════════════════════════════════════════════
 */
class NotificationWorkflowSubscriberTest extends TestCase
{
    /** @var list<NotificationAEnvoyer> */
    private array $misEnFile = [];

    private function abonne(?\Throwable $busEnPanne = null): NotificationWorkflowSubscriber
    {
        $bus = $this->createMock(MessageBusInterface::class);

        if (null !== $busEnPanne) {
            $bus->method('dispatch')->willThrowException($busEnPanne);
        } else {
            $bus->method('dispatch')->willReturnCallback(
                function (object $message): Envelope {
                    $this->misEnFile[] = $message;

                    return new Envelope($message);
                },
            );
        }

        return new NotificationWorkflowSubscriber($bus);
    }

    private function commande(int $id = 42): CommandeMarche
    {
        $commande = new CommandeMarche(
            (new Client())->setNom('Aya K.')->setLieuHabitation('Cocody'),
            new MontantFige(2000, 'Frais de service'),
        );

        // L'identifiant est la clé du message : un dossier sans identifiant
        // n'a pas encore été enregistré, et n'a rien à notifier.
        (new \ReflectionProperty(CommandeMarche::class, 'id'))->setValue($commande, $id);

        return $commande;
    }

    private function declencher(
        object $sujet,
        string $workflow,
        string $transition,
        NotificationWorkflowSubscriber $abonne,
    ): void {
        // `getWorkflowName()` interroge la machine à états elle-même : le
        // nom ne voyage pas dans le contexte de l'événement.
        $machine = $this->createMock(WorkflowInterface::class);
        $machine->method('getName')->willReturn($workflow);

        $abonne->surTransition(new CompletedEvent(
            $sujet,
            new Marking(['nouvelle' => 1]),
            new Transition($transition, 'depuis', 'vers'),
            $machine,
        ));
    }

    /**
     * @return list<EvenementNotifiable>
     */
    private function evenementsMisEnFile(): array
    {
        return array_map(
            static fn (NotificationAEnvoyer $m): EvenementNotifiable => $m->evenement,
            $this->misEnFile,
        );
    }

    protected function setUp(): void
    {
        $this->misEnFile = [];
    }

    // -----------------------------------------------------------------
    // Les quatre étapes clés du pôle Marché
    // -----------------------------------------------------------------

    public function testLesQuatreEtapesClesDeclenchentUneNotificationClient(): void
    {
        $attendu = [
            'enregistrer_paiement' => EvenementNotifiable::COMMANDE_CONFIRMEE,
            'affecter_collecteur' => EvenementNotifiable::COMMANDE_AFFECTEE,
            'partir_en_livraison' => EvenementNotifiable::COMMANDE_EN_LIVRAISON,
            'livrer' => EvenementNotifiable::COMMANDE_LIVREE,
        ];

        foreach ($attendu as $transition => $evenement) {
            $this->misEnFile = [];
            $this->declencher($this->commande(), 'commande_marche', $transition, $this->abonne());

            self::assertContains($evenement, $this->evenementsMisEnFile(),
                sprintf('« %s » doit notifier le client.', $transition));
        }
    }

    public function testLesTransitionsInternesNeNotifientPersonne(): void
    {
        // Le client n'a rien à faire de « achats terminés » tant que la
        // livraison n'est pas partie. Notifier chaque étape reviendrait à
        // faire couper les notifications de l'application.
        foreach (['demarrer_course', 'terminer_achats', 'annuler'] as $transition) {
            $this->misEnFile = [];
            $this->declencher($this->commande(), 'commande_marche', $transition, $this->abonne());

            self::assertSame([], $this->misEnFile,
                sprintf('« %s » ne doit rien notifier.', $transition));
        }
    }

    public function testLAffectationAvertitLeClientEtLAgent(): void
    {
        $this->declencher(
            $this->commande(),
            'commande_marche',
            'affecter_collecteur',
            $this->abonne(),
        );

        $evenements = $this->evenementsMisEnFile();

        // Deux messages, deux destinataires : le client apprend qu'un
        // collecteur prend sa commande, l'agent qu'un travail lui échoit.
        self::assertCount(2, $this->misEnFile);
        self::assertContains(EvenementNotifiable::COMMANDE_AFFECTEE, $evenements);
        self::assertContains(EvenementNotifiable::MISSION_AFFECTEE, $evenements);
    }

    // -----------------------------------------------------------------
    // Les autres pôles
    // -----------------------------------------------------------------

    public function testLesTroisPolesSontCouverts(): void
    {
        $prestation = new Prestation(
            (new Client())->setNom('Aya K.'),
            TypePrestation::INFOGRAPHIE,
        );
        (new \ReflectionProperty(Prestation::class, 'id'))->setValue($prestation, 7);

        $this->declencher($prestation, 'prestation', 'confirmer', $this->abonne());

        self::assertContains(
            EvenementNotifiable::PRESTATION_CONFIRMEE,
            $this->evenementsMisEnFile(),
        );
        self::assertSame('prestation', $this->misEnFile[0]->pole);
    }

    // -----------------------------------------------------------------
    // Le message porte des identifiants, pas des entités
    // -----------------------------------------------------------------

    public function testLeMessageNePorteQueDesIdentifiants(): void
    {
        $this->declencher($this->commande(99), 'commande_marche', 'livrer', $this->abonne());

        $message = $this->misEnFile[0];

        // Une entité Doctrine sérialisée dans une file est une source
        // d'ennuis : références détachées, données périmées au traitement.
        self::assertSame(99, $message->dossierId);
        self::assertSame('marche', $message->pole);
    }

    public function testUnDossierSansIdentifiantNestPasNotifie(): void
    {
        // Il n'a pas encore été enregistré : le gestionnaire ne pourrait pas
        // le recharger.
        $commande = new CommandeMarche(new Client(), new MontantFige(0, ''));

        $this->declencher($commande, 'commande_marche', 'livrer', $this->abonne());

        self::assertSame([], $this->misEnFile);
    }

    public function testUnWorkflowInconnuNeDeclencheRien(): void
    {
        $this->declencher($this->commande(), 'workflow_invente', 'livrer', $this->abonne());

        self::assertSame([], $this->misEnFile);
    }

    // -----------------------------------------------------------------
    // Une notification ne fait jamais échouer une transition
    // -----------------------------------------------------------------

    public function testUneFileEnPanneNeFaitPasEchouerLaTransition(): void
    {
        $this->expectNotToPerformAssertions();

        // Le pire cas acceptable est une notification perdue. Un collecteur
        // qui ne peut pas déclarer une livraison parce que Redis est tombé,
        // non.
        $this->declencher(
            $this->commande(),
            'commande_marche',
            'livrer',
            $this->abonne(busEnPanne: new \RuntimeException('transport injoignable')),
        );
    }
}
