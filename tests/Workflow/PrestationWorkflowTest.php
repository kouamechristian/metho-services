<?php

namespace App\Tests\Workflow;

use App\Entity\Client;
use App\Entity\Livrable;
use App\Entity\MontantFige;
use App\Entity\Prestation;
use App\Enum\StatutPrestation;
use App\Enum\TypePrestation;
use App\Security\TransitionPrestationGuard;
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
 * branché sur le dispatcher de l'application.
 */
class PrestationWorkflowTest extends TestCase
{
    private const CONFIG = __DIR__.'/../../config/packages/workflow.yaml';

    private StateMachine $machine;

    /** @var array<string, mixed> */
    private array $config;

    protected function setUp(): void
    {
        $this->config = Yaml::parseFile(self::CONFIG)['framework']['workflows']['prestation'];

        $transitions = [];
        foreach ($this->config['transitions'] as $nom => $definition) {
            // FrameworkBundle éclate `from: [a, b]` en autant de transitions
            // homonymes pour une machine à états : on reproduit ce montage.
            foreach ((array) $definition['from'] as $depuis) {
                $transitions[] = new Transition($nom, $depuis, $definition['to']);
            }
        }

        $this->machine = new StateMachine(
            new Definition($this->config['places'], $transitions),
            new EnumMarkingStore(StatutPrestation::class),
            null,
            'prestation',
        );
    }

    public function testLesPlacesCorrespondentExactementAuxStatuts(): void
    {
        $places = $this->config['places'];
        sort($places);

        $statuts = array_map(static fn (StatutPrestation $s): string => $s->value, StatutPrestation::cases());
        sort($statuts);

        $this->assertSame(
            $statuts,
            $places,
            'workflow.yaml et StatutPrestation ne décrivent pas les mêmes statuts.',
        );
    }

    public function testLeStatutInitialEstDevis(): void
    {
        $this->assertSame(StatutPrestation::DEVIS->value, $this->config['initial_marking']);
        $this->assertSame(StatutPrestation::DEVIS, $this->prestation()->getStatut());
    }

    public function testLeParcoursNominalVaDuDevisALaFacture(): void
    {
        $prestation = $this->prestation();

        $parcours = [
            'confirmer' => StatutPrestation::CONFIRMEE,
            'planifier' => StatutPrestation::PLANIFIEE,
            'demarrer_realisation' => StatutPrestation::EN_REALISATION,
            'livrer' => StatutPrestation::LIVREE,
            'facturer' => StatutPrestation::FACTUREE,
        ];

        foreach ($parcours as $transition => $attendu) {
            $this->assertTrue(
                $this->machine->can($prestation, $transition),
                sprintf('« %s » devrait être possible.', $transition),
            );
            $this->machine->apply($prestation, $transition);
            $this->assertSame($attendu, $prestation->getStatut());
        }
    }

    public function testLeMarkingStoreConserveUnStatutType(): void
    {
        $prestation = $this->prestation();
        $this->machine->apply($prestation, 'confirmer');

        $this->assertInstanceOf(StatutPrestation::class, $prestation->getStatut());
        $this->assertSame(StatutPrestation::CONFIRMEE, $prestation->getStatut());
    }

    public function testLesSautsDEtapeSontRefuses(): void
    {
        $prestation = $this->prestation();

        foreach (['planifier', 'demarrer_realisation', 'livrer', 'facturer'] as $transition) {
            $this->assertFalse(
                $this->machine->can($prestation, $transition),
                sprintf('« %s » ne doit pas être possible depuis DEVIS.', $transition),
            );
        }
    }

    public function testUneTransitionInterditeLeveUneException(): void
    {
        $this->expectException(\Symfony\Component\Workflow\Exception\NotEnabledTransitionException::class);

        $this->machine->apply($this->prestation(), 'facturer');
    }

    public function testLAnnulationResteOuverteJusquALaFacturation(): void
    {
        foreach ([null, 'confirmer', 'planifier', 'demarrer_realisation', 'livrer'] as $etape) {
            $prestation = $this->prestation();

            if (null !== $etape) {
                $this->avancerJusqua($prestation, $etape);
            }

            $this->assertTrue(
                $this->machine->can($prestation, 'annuler'),
                sprintf('L\'annulation doit rester possible au statut « %s ».', $prestation->getStatut()->value),
            );
        }
    }

    public function testUnePrestationFactureeNAdmetPlusAucuneTransition(): void
    {
        $prestation = $this->prestation();
        $this->avancerJusqua($prestation, 'facturer');

        $this->assertSame(StatutPrestation::FACTUREE, $prestation->getStatut());
        $this->assertSame([], $this->machine->getEnabledTransitions($prestation));
        $this->assertTrue($prestation->getStatut()->estFinal());
    }

    public function testUnePrestationAnnuleeNAdmetPlusAucuneTransition(): void
    {
        $prestation = $this->prestation();
        $this->machine->apply($prestation, 'annuler');

        $this->assertSame(StatutPrestation::ANNULEE, $prestation->getStatut());
        $this->assertSame([], $this->machine->getEnabledTransitions($prestation));
    }

    public function testChaqueTransitionEstAdosseeAUneHabilitation(): void
    {
        $reflexion = new \ReflectionClass(TransitionPrestationGuard::class);
        /** @var array<string, string> $habilitations */
        $habilitations = $reflexion->getConstant('HABILITATIONS');

        $declarees = array_keys($this->config['transitions']);
        sort($declarees);

        $gardees = array_keys($habilitations);
        sort($gardees);

        $this->assertSame(
            $declarees,
            $gardees,
            'Toute transition doit être adossée à une habilitation dans TransitionPrestationGuard.',
        );
    }

    /**
     * La règle « tous les livrables remis » est portée par le guard, qui
     * n'est pas branché ici : on vérifie donc directement le prédicat dont
     * il se sert.
     */
    public function testLaConditionDeLivraisonExigeTousLesLivrablesRemis(): void
    {
        $prestation = $this->prestation();
        $this->assertFalse($prestation->tousLivrablesRemis(), 'Sans livrable, rien n\'est remis.');

        $premier = new Livrable('Montage vidéo');
        $second = new Livrable('Rushes');
        $prestation->addLivrable($premier);
        $prestation->addLivrable($second);
        $this->assertFalse($prestation->tousLivrablesRemis());

        $premier->marquerLivre();
        $this->assertFalse($prestation->tousLivrablesRemis());

        $second->marquerLivre();
        $this->assertTrue($prestation->tousLivrablesRemis());
    }

    private function avancerJusqua(Prestation $prestation, string $derniereTransition): void
    {
        foreach (['confirmer', 'planifier', 'demarrer_realisation', 'livrer', 'facturer'] as $transition) {
            $this->machine->apply($prestation, $transition);

            if ($transition === $derniereTransition) {
                return;
            }
        }
    }

    private function prestation(): Prestation
    {
        return new Prestation(
            (new Client())->setNom('Client de test')->setLieuHabitation('Abidjan'),
            TypePrestation::AUDIOVISUEL,
            new MontantFige(17000, 'Reportage audiovisuel — 1 min 30'),
        );
    }
}
