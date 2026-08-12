<?php

namespace App\Tests\Entity;

use App\Entity\Client;
use App\Entity\CommandeMarche;
use App\Entity\MontantFige;
use App\Entity\Paiement;
use App\Entity\Periode;
use App\Entity\Prestation;
use App\Entity\Reservation;
use App\Entity\Vehicule;
use App\Enum\CategorieVehicule;
use App\Enum\MoyenPaiement;
use App\Enum\StatutPaiement;
use App\Enum\TypePaiement;
use App\Enum\TypePrestation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\ConstraintValidatorInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Le point critique couvert ici est le rattachement : un règlement se
 * rapporte à un dossier et à un seul, faute de quoi il serait compté deux fois
 * — ou pas du tout — par le suivi des règlements.
 *
 * Le validateur est monté sans Doctrine : les contraintes de base (unicité de
 * la référence) ne sont donc pas évaluées, seules les règles portées par
 * l'entité le sont.
 */
class PaiementTest extends TestCase
{
    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        $this->validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->setConstraintValidatorFactory($this->sansDoctrine())
            ->getValidator()
        ;
    }

    /**
     * Fabrique de validateurs qui neutralise ceux réclamant Doctrine —
     * `UniqueEntity` en l'occurrence. L'unicité du couple (moyen, référence)
     * est de toute façon garantie par un index unique en base : c'est là
     * qu'elle se joue, pas ici.
     */
    private function sansDoctrine(): ConstraintValidatorFactory
    {
        return new class extends ConstraintValidatorFactory {
            public function getInstance(Constraint $constraint): ConstraintValidatorInterface
            {
                if (str_starts_with((string) $constraint->validatedBy(), 'doctrine.')) {
                    return new class extends ConstraintValidator {
                        public function validate(mixed $value, Constraint $constraint): void
                        {
                        }
                    };
                }

                return parent::getInstance($constraint);
            }
        };
    }

    // ---------------------------------------------------------------------
    // Rattachement polymorphe
    // ---------------------------------------------------------------------

    public function testUnPaiementSeRattacheAUnDossierEtLeRendUniformement(): void
    {
        foreach ([$this->commande(), $this->prestation(), $this->reservation()] as $dossier) {
            $paiement = new Paiement($dossier, 50000, MoyenPaiement::ESPECES, TypePaiement::ACOMPTE);

            $this->assertSame($dossier, $paiement->getReglable());
            $this->assertSame($dossier->getClient(), $paiement->getClient());
        }
    }

    public function testChaqueDossierRemplitSaPropreColonne(): void
    {
        $commande = $this->commande();
        $paiement = new Paiement($commande, 27000, MoyenPaiement::ESPECES, TypePaiement::BUDGET_MARCHE);

        $this->assertSame($commande, $paiement->getCommandeMarche());
        $this->assertNull($paiement->getPrestation());
        $this->assertNull($paiement->getReservation());
    }

    /**
     * Rattacher à un nouveau dossier détache l'ancien : la règle « un et un
     * seul » tient par construction, pas seulement à la validation.
     */
    public function testUnNouveauRattachementDetacheLePrecedent(): void
    {
        $paiement = new Paiement($this->commande(), 50000, MoyenPaiement::ESPECES, TypePaiement::ACOMPTE);
        $prestation = $this->prestation();

        $paiement->rattacherA($prestation);

        $this->assertSame($prestation, $paiement->getReglable());
        $this->assertNull($paiement->getCommandeMarche());
        $this->assertSame($prestation, $paiement->getPrestation());
    }

    public function testUnPaiementSansDossierEstRefuse(): void
    {
        $paiement = (new Paiement(null, 50000, MoyenPaiement::ESPECES, TypePaiement::ACOMPTE));

        $this->assertViolation($paiement, 'commandeMarche', 'rattaché à une commande');
    }

    public function testUnDossierDUnAutreTypeEstRefuse(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new Paiement())->rattacherA(new class implements \App\Entity\Reglable {
            public function getId(): ?int
            {
                return 1;
            }

            public function getClient(): ?Client
            {
                return null;
            }

            public function __toString(): string
            {
                return 'dossier inconnu';
            }
        });
    }

    // ---------------------------------------------------------------------
    // Le budget confié n'existe que dans le pôle Marché
    // ---------------------------------------------------------------------

    public function testLeBudgetMarcheNeSeRattacheQuAUneCommande(): void
    {
        $surCommande = new Paiement($this->commande(), 25000, MoyenPaiement::ESPECES, TypePaiement::BUDGET_MARCHE);
        $this->assertSame([], $this->messages($surCommande));

        foreach ([$this->prestation(), $this->reservation()] as $dossier) {
            $paiement = new Paiement($dossier, 25000, MoyenPaiement::ESPECES, TypePaiement::BUDGET_MARCHE);
            $this->assertViolation($paiement, 'type', 'pôle Marché');
        }
    }

    public function testLeBudgetConfieEstReconnuCommeArgentDuClient(): void
    {
        $budget = new Paiement($this->commande(), 25000, MoyenPaiement::ESPECES, TypePaiement::BUDGET_MARCHE);
        $acompte = new Paiement($this->commande(), 2000, MoyenPaiement::ESPECES, TypePaiement::ACOMPTE);

        $this->assertTrue($budget->estFondsClient());
        $this->assertFalse($acompte->estFondsClient());
    }

    // ---------------------------------------------------------------------
    // Référence de transaction
    // ---------------------------------------------------------------------

    public function testUnPaiementElectroniqueExigeUneReference(): void
    {
        foreach ([MoyenPaiement::WAVE, MoyenPaiement::ORANGE_MONEY, MoyenPaiement::MTN_MOMO] as $moyen) {
            $this->assertTrue($moyen->exigeUneReference(), $moyen->libelle());

            $sansReference = new Paiement($this->prestation(), 50000, $moyen, TypePaiement::ACOMPTE);
            $this->assertViolation($sansReference, 'referenceTransaction', 'référence de transaction');

            $avecReference = (new Paiement($this->prestation(), 50000, $moyen, TypePaiement::ACOMPTE))
                ->setReferenceTransaction('TX-12345');
            $this->assertSame([], $this->messages($avecReference));
        }
    }

    public function testUnEncaissementEnEspecesNExigeAucuneReference(): void
    {
        $this->assertFalse(MoyenPaiement::ESPECES->exigeUneReference());

        $especes = new Paiement($this->prestation(), 50000, MoyenPaiement::ESPECES, TypePaiement::SOLDE);
        $this->assertSame([], $this->messages($especes));
    }

    public function testUneReferenceVideEquivautAAucuneReference(): void
    {
        $paiement = (new Paiement($this->prestation(), 50000, MoyenPaiement::ESPECES, TypePaiement::SOLDE))
            ->setReferenceTransaction('   ');

        $this->assertNull($paiement->getReferenceTransaction(), 'Une chaîne vide ne fait pas une référence.');
    }

    public function testUneReferenceEstDebarrasseeDeSesEspaces(): void
    {
        $paiement = (new Paiement())->setReferenceTransaction('  TX-12345  ');

        $this->assertSame('TX-12345', $paiement->getReferenceTransaction());
    }

    // ---------------------------------------------------------------------
    // Statut
    // ---------------------------------------------------------------------

    /**
     * L'espèce est en caisse dès la saisie ; le paiement mobile attend la
     * confirmation de l'opérateur.
     */
    public function testLeStatutInitialDependDuMoyen(): void
    {
        $especes = new Paiement($this->prestation(), 50000, MoyenPaiement::ESPECES, TypePaiement::SOLDE);
        $wave = new Paiement($this->prestation(), 50000, MoyenPaiement::WAVE, TypePaiement::SOLDE);

        $this->assertSame(StatutPaiement::CONFIRME, $especes->getStatut());
        $this->assertTrue($especes->estEncaisse());
        $this->assertSame(StatutPaiement::EN_ATTENTE, $wave->getStatut());
        $this->assertFalse($wave->estEncaisse());
    }

    public function testSeulLeStatutConfirmeVautEncaissement(): void
    {
        $this->assertTrue(StatutPaiement::CONFIRME->vautEncaissement());
        $this->assertFalse(StatutPaiement::EN_ATTENTE->vautEncaissement());
        $this->assertFalse(StatutPaiement::ECHOUE->vautEncaissement());
    }

    public function testUnPaiementSeConfirmeOuEchoue(): void
    {
        $paiement = (new Paiement($this->prestation(), 50000, MoyenPaiement::WAVE, TypePaiement::SOLDE))
            ->setReferenceTransaction('TX-1');

        $this->assertFalse($paiement->getStatut()->estFinal());

        $this->assertTrue($paiement->confirmer()->estEncaisse());
        $this->assertTrue($paiement->getStatut()->estFinal());

        $this->assertFalse($paiement->marquerEchoue()->estEncaisse());
        $this->assertTrue($paiement->getStatut()->estFinal());
    }

    // ---------------------------------------------------------------------
    // Montant
    // ---------------------------------------------------------------------

    public function testUnReglementPorteSurUnMontantStrictementPositif(): void
    {
        foreach ([0, -1] as $montant) {
            $paiement = new Paiement($this->prestation(), $montant, MoyenPaiement::ESPECES, TypePaiement::ACOMPTE);
            $this->assertViolation($paiement, 'montant', 'supérieur à zéro');
        }
    }

    public function testUnPaiementValideNeSouleveAucuneViolation(): void
    {
        $paiement = (new Paiement(
            $this->reservation(),
            140000,
            MoyenPaiement::ORANGE_MONEY,
            TypePaiement::SOLDE,
            new \DateTimeImmutable('2026-09-04 09:30'),
        ))->setReferenceTransaction('OM-998877');

        $this->assertSame([], $this->messages($paiement));
        $this->assertStringContainsString('140 000 FCFA', (string) $paiement);
        $this->assertStringContainsString('Orange Money', (string) $paiement);
    }

    // ---------------------------------------------------------------------
    // Outils
    // ---------------------------------------------------------------------

    /**
     * @return list<string> « chemin : message »
     */
    private function messages(Paiement $paiement): array
    {
        $messages = [];

        foreach ($this->validator->validate($paiement) as $violation) {
            $messages[] = $violation->getPropertyPath().' : '.$violation->getMessage();
        }

        return $messages;
    }

    private function assertViolation(Paiement $paiement, string $chemin, string $extrait): void
    {
        $messages = $this->messages($paiement);
        $concernes = array_filter($messages, static fn (string $m): bool => str_starts_with($m, $chemin.' :'));

        $this->assertNotEmpty($concernes, sprintf(
            'Aucune violation sur « %s ». Relevé : %s',
            $chemin,
            [] === $messages ? 'aucune' : implode(' | ', $messages),
        ));
        $this->assertStringContainsString($extrait, implode(' ', $concernes));
    }

    private function client(): Client
    {
        return (new Client())->setNom('Kouassi SARL')->setLieuHabitation('Abidjan');
    }

    private function commande(): CommandeMarche
    {
        return (new CommandeMarche($this->client(), new MontantFige(2000, 'Frais de service')))
            ->setListeCourses('Riz, huile')
            ->setBudgetConfie(25000)
        ;
    }

    private function prestation(): Prestation
    {
        return new Prestation(
            $this->client(),
            TypePrestation::AUDIOVISUEL,
            new MontantFige(150000, 'Reportage audiovisuel'),
        );
    }

    private function reservation(): Reservation
    {
        return new Reservation(
            (new Vehicule())->setImmatriculation('AB 1234 CI')->setMarque('Toyota')->setModele('Hilux')
                ->setCategorie(CategorieVehicule::PICKUP)->setNombrePlaces(5),
            $this->client(),
            new Periode(new \DateTimeImmutable('2026-09-01 08:00'), new \DateTimeImmutable('2026-09-04 08:00')),
            new MontantFige(90000, 'Location pick-up — 3 jours'),
        );
    }
}
