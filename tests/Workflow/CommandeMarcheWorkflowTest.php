<?php

namespace App\Tests\Workflow;

use App\Entity\Client;
use App\Entity\CommandeMarche;
use App\Entity\MontantFige;
use App\Enum\StatutCommandeMarche;
use App\Workflow\EnumMarkingStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Workflow\Definition;
use Symfony\Component\Workflow\StateMachine;
use Symfony\Component\Workflow\Transition;
use Symfony\Component\Yaml\Yaml;

/**
 * La machine à états est montée à partir du vrai workflow.yaml : le test
 * porte sur la configuration réellement déployée, et non sur une copie.
 *
 * Les habilitations ne sont pas évaluées ici — le guard qui les applique est
 * branché sur le dispatcher de l'application. Ce test vérifie l'enchaînement
 * des statuts et la conversion énumération ⇄ place.
 */
class CommandeMarcheWorkflowTest extends TestCase
{
    private const CONFIG = __DIR__.'/../../config/packages/workflow.yaml';

    private StateMachine $machine;

    /** @var array<string, mixed> */
    private array $config;

    protected function setUp(): void
    {
        $this->config = Yaml::parseFile(self::CONFIG)['framework']['workflows']['commande_marche'];

        $transitions = [];
        foreach ($this->config['transitions'] as $nom => $definition) {
            // Une machine à états n'accepte qu'une place de départ par
            // transition : FrameworkBundle éclate `from: [a, b]` en autant de
            // transitions homonymes. On reproduit ce montage, sans quoi le
            // test n'évaluerait pas la même machine que l'application.
            foreach ((array) $definition['from'] as $depuis) {
                $transitions[] = new Transition($nom, $depuis, $definition['to']);
            }
        }

        $this->machine = new StateMachine(
            new Definition($this->config['places'], $transitions),
            new EnumMarkingStore(StatutCommandeMarche::class),
            null,
            'commande_marche',
        );
    }

    public function testLesPlacesCorrespondentExactementAuxStatuts(): void
    {
        $places = $this->config['places'];
        sort($places);

        $statuts = array_map(static fn (StatutCommandeMarche $s): string => $s->value, StatutCommandeMarche::cases());
        sort($statuts);

        $this->assertSame(
            $statuts,
            $places,
            'workflow.yaml et StatutCommandeMarche ne décrivent pas les mêmes statuts.',
        );
    }

    public function testLeStatutInitialEstNouvelle(): void
    {
        $this->assertSame(StatutCommandeMarche::NOUVELLE->value, $this->config['initial_marking']);
        $this->assertSame(StatutCommandeMarche::NOUVELLE, $this->commande()->getStatut());
    }

    public function testLeMarkingStoreLitEtEcritLEnumeration(): void
    {
        $commande = $this->commande();

        $this->assertTrue($this->machine->can($commande, 'enregistrer_paiement'));

        $this->machine->apply($commande, 'enregistrer_paiement');

        $this->assertSame(
            StatutCommandeMarche::PAYEE,
            $commande->getStatut(),
            'Le statut doit rester une énumération après application d\'une transition.',
        );
    }

    public function testLeParcoursNominalVaJusquALaLivraison(): void
    {
        $commande = $this->commande();

        $parcours = [
            'enregistrer_paiement' => StatutCommandeMarche::PAYEE,
            'affecter_collecteur' => StatutCommandeMarche::AFFECTEE,
            'demarrer_course' => StatutCommandeMarche::EN_COURSE,
            'terminer_achats' => StatutCommandeMarche::ACHATS_TERMINES,
            'partir_en_livraison' => StatutCommandeMarche::EN_LIVRAISON,
            'livrer' => StatutCommandeMarche::LIVREE,
        ];

        foreach ($parcours as $transition => $attendu) {
            $this->assertTrue(
                $this->machine->can($commande, $transition),
                sprintf('« %s » devrait être possible.', $transition),
            );
            $this->machine->apply($commande, $transition);
            $this->assertSame($attendu, $commande->getStatut());
        }
    }

    public function testLesSautsDEtapeSontRefuses(): void
    {
        $commande = $this->commande();

        foreach (['affecter_collecteur', 'demarrer_course', 'livrer'] as $transition) {
            $this->assertFalse(
                $this->machine->can($commande, $transition),
                sprintf('« %s » ne doit pas être possible depuis NOUVELLE.', $transition),
            );
        }
    }

    public function testUneTransitionInterditeLeveUneException(): void
    {
        $this->expectException(\Symfony\Component\Workflow\Exception\NotEnabledTransitionException::class);

        $this->machine->apply($this->commande(), 'livrer');
    }

    public function testLAnnulationResteOuverteJusquALaLivraison(): void
    {
        foreach (['enregistrer_paiement', 'affecter_collecteur', 'demarrer_course',
            'terminer_achats', 'partir_en_livraison'] as $etape) {
            $commande = $this->commande();
            $this->avancerJusqua($commande, $etape);

            $this->assertTrue(
                $this->machine->can($commande, 'annuler'),
                sprintf('L\'annulation doit rester possible au statut « %s ».', $commande->getStatut()->value),
            );
        }
    }

    public function testUneCommandeLivreeNAdmetPlusAucuneTransition(): void
    {
        $commande = $this->commande();
        $this->avancerJusqua($commande, 'livrer');

        $this->assertSame(StatutCommandeMarche::LIVREE, $commande->getStatut());
        $this->assertSame([], $this->machine->getEnabledTransitions($commande));
        $this->assertTrue($commande->getStatut()->estFinal());
    }

    public function testUneCommandeAnnuleeNAdmetPlusAucuneTransition(): void
    {
        $commande = $this->commande();
        $this->machine->apply($commande, 'annuler');

        $this->assertSame(StatutCommandeMarche::ANNULEE, $commande->getStatut());
        $this->assertSame([], $this->machine->getEnabledTransitions($commande));
    }

    public function testChaqueTransitionEstAdosseeAUneHabilitation(): void
    {
        $reflexion = new \ReflectionClass(\App\Security\TransitionCommandeMarcheGuard::class);
        /** @var array<string, string> $habilitations */
        $habilitations = $reflexion->getConstant('HABILITATIONS');

        $declarees = array_keys($this->config['transitions']);
        sort($declarees);

        $gardees = array_keys($habilitations);
        sort($gardees);

        $this->assertSame(
            $declarees,
            $gardees,
            'Toute transition doit être adossée à une habilitation dans TransitionCommandeMarcheGuard.',
        );
    }

    private function avancerJusqua(CommandeMarche $commande, string $derniereTransition): void
    {
        foreach (['enregistrer_paiement', 'affecter_collecteur', 'demarrer_course',
            'terminer_achats', 'partir_en_livraison', 'livrer'] as $transition) {
            $this->machine->apply($commande, $transition);

            if ($transition === $derniereTransition) {
                return;
            }
        }
    }

    private function commande(): CommandeMarche
    {
        return new CommandeMarche(
            (new Client())->setNom('Client de test')->setLieuHabitation('Abidjan'),
            new MontantFige(2000, 'Frais de service marché'),
        );
    }
}
