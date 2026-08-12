<?php

namespace App\Tests\Service;

use App\Entity\Client;
use App\Entity\CommandeMarche;
use App\Entity\DepenseMarche;
use App\Entity\DocumentCommercial;
use App\Entity\LigneDocument;
use App\Entity\MontantFige;
use App\Entity\Periode;
use App\Entity\Prestation;
use App\Entity\Reglable;
use App\Entity\Reservation;
use App\Entity\Vehicule;
use App\Enum\CategorieVehicule;
use App\Enum\Pole;
use App\Enum\TypeDocument;
use App\Enum\TypePrestation;
use App\Repository\CompteurDocumentRepository;
use App\Repository\DocumentCommercialRepository;
use App\Service\FabriqueDocuments;
use App\Service\MarcheFinanceService;
use App\Service\NumeroteurDocuments;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Le point critique couvert ici est la TVA : **elle ne porte que sur ce que
 * l'agence gagne.** Taxer le budget confié d'une commande Marché ou la caution
 * d'une location reviendrait à percevoir une taxe sur des sommes qui
 * appartiennent au client.
 *
 * Le second point est la lisibilité de la facture Marché, qui doit faire
 * apparaître les quatre montants — budget confié, dépenses justifiées, monnaie
 * rendue, frais de service — sans jamais les additionner à tort.
 */
class FabriqueDocumentsTest extends TestCase
{
    private const TAUX = 18;

    // ---------------------------------------------------------------------
    // Pôle Prestations
    // ---------------------------------------------------------------------

    public function testUnePrestationEstIntegralementTaxable(): void
    {
        $document = $this->fabrique()->facturePour($this->prestation(150000));

        $this->assertSame(Pole::PRESTATION, $document->getPole());
        $this->assertSame(150000, $document->getTotalHt());
        $this->assertSame(27000, $document->getTotalTva(), '18 % de 150 000.');
        $this->assertSame(0, $document->getTotalNonTaxable());
        $this->assertSame(177000, $document->getTotalTtc());
        $this->assertCount(1, $document->getLignes());
    }

    public function testLeDetailDeLaPrestationReprendSesOptions(): void
    {
        $prestation = $this->prestation(150000)
            ->setDureeSecondes(90)
            ->setLieu('Cocody')
            ->setDatePrevue(new \DateTimeImmutable('2026-09-15 09:00'))
        ;

        $ligne = $this->fabrique()->devisPour($prestation)->getLignes()[0];

        $this->assertStringContainsString('1 min 30', (string) $ligne->detail);
        $this->assertStringContainsString('Cocody', (string) $ligne->detail);
        $this->assertStringContainsString('15/09/2026', (string) $ligne->detail);
    }

    // ---------------------------------------------------------------------
    // Pôle Location
    // ---------------------------------------------------------------------

    public function testLaCautionNEstJamaisTaxeeMaisResteDue(): void
    {
        $document = $this->fabrique()->facturePour($this->reservation(90000, caution: 50000));

        $this->assertSame(90000, $document->getTotalHt(), 'Seule la location est taxable.');
        $this->assertSame(16200, $document->getTotalTva(), '18 % de 90 000, pas de 140 000.');
        $this->assertSame(50000, $document->getTotalNonTaxable(), 'La caution est due, hors taxe.');
        $this->assertSame(156200, $document->getTotalTtc());
    }

    public function testUneCautionDejaRegleeNestPlusQueInformative(): void
    {
        $reservation = $this->reservation(90000, caution: 50000);
        $reservation->setStatut(\App\Enum\StatutReservation::TERMINEE)->restituerCaution();

        $document = $this->fabrique()->facturePour($reservation);

        $this->assertSame(0, $document->getTotalNonTaxable(), 'Une caution rendue n\'est plus à encaisser.');
        $this->assertSame(106200, $document->getTotalTtc(), '90 000 + 16 200 de TVA.');

        $ligneCaution = $document->getLignes()[1];
        $this->assertTrue($ligneCaution->informative);
        $this->assertSame(0, $ligneCaution->total());
    }

    public function testUneLocationSansCautionNaQuUneLigne(): void
    {
        $document = $this->fabrique()->devisPour($this->reservation(90000));

        $this->assertCount(1, $document->getLignes());
        $this->assertSame(Pole::LOCATION, $document->getPole());
    }

    // ---------------------------------------------------------------------
    // Pôle Marché — les quatre montants
    // ---------------------------------------------------------------------

    public function testLaFactureMarcheDistingueLesQuatreMontants(): void
    {
        $commande = $this->commande(budget: 25000, frais: 2000, depenses: [10000, 9000]);
        $document = $this->fabrique()->facturePour($commande);

        $designations = array_map(
            static fn (LigneDocument $l): string => $l->designation,
            $document->getLignes(),
        );

        $this->assertStringContainsString('Budget confié', $designations[0]);
        $this->assertStringContainsString('Dépenses justifiées', $designations[1]);
        $this->assertStringContainsString('Monnaie rendue', $designations[2]);
        $this->assertStringContainsString('Frais de service', $designations[3]);

        // Les trois premières lignes sont informatives : elles rendent compte,
        // elles ne facturent pas.
        $lignes = $document->getLignes();
        $this->assertTrue($lignes[0]->informative);
        $this->assertTrue($lignes[1]->informative);
        $this->assertTrue($lignes[2]->informative);
        $this->assertFalse($lignes[3]->informative);

        // Les montants portés sont bien ceux du bilan.
        $this->assertSame(25000, $lignes[0]->prixUnitaire);
        $this->assertSame(19000, $lignes[1]->prixUnitaire);
        $this->assertSame(6000, $lignes[2]->prixUnitaire, 'Monnaie rendue = 25 000 − 19 000.');
        $this->assertSame(2000, $lignes[3]->prixUnitaire);
    }

    /**
     * Le cœur de l'affaire : sur une commande Marché, seuls les frais de
     * service sont facturés et taxés. Le budget confié est l'argent du client.
     */
    public function testSeulsLesFraisDeServiceSontFacturesEtTaxes(): void
    {
        $document = $this->fabrique()->facturePour(
            $this->commande(budget: 25000, frais: 2000, depenses: [19000])
        );

        $this->assertSame(2000, $document->getTotalHt());
        $this->assertSame(360, $document->getTotalTva(), '18 % de 2 000, jamais de 27 000.');
        $this->assertSame(0, $document->getTotalNonTaxable());
        $this->assertSame(2360, $document->getTotalTtc());
    }

    public function testLeDevisMarcheReclameLeBudgetEtLesFrais(): void
    {
        $document = $this->fabrique()->devisPour($this->commande(budget: 25000, frais: 2000));

        // Le budget est à avancer : il entre au total, hors taxe.
        $this->assertSame(2000, $document->getTotalHt());
        $this->assertSame(360, $document->getTotalTva());
        $this->assertSame(25000, $document->getTotalNonTaxable());
        $this->assertSame(27360, $document->getTotalTtc());
    }

    public function testUnDepassementDeBudgetDevientUneSommeReellementDue(): void
    {
        $document = $this->fabrique()->facturePour(
            $this->commande(budget: 25000, frais: 2000, depenses: [30000])
        );

        $designations = array_map(
            static fn (LigneDocument $l): string => $l->designation,
            $document->getLignes(),
        );

        $this->assertContains('Complément avancé par l\'agence', $designations);
        // 5 000 de dépassement, hors taxe, plus 2 000 de frais taxés.
        $this->assertSame(5000, $document->getTotalNonTaxable());
        $this->assertSame(2000, $document->getTotalHt());
        $this->assertSame(7360, $document->getTotalTtc());
    }

    public function testLaFactureMarcheRappelleLaRedditionDesComptes(): void
    {
        $document = $this->fabrique()->facturePour(
            $this->commande(budget: 25000, frais: 2000, depenses: [19000])
        );

        $mentions = (string) $document->getMentions();
        $this->assertStringContainsString('25 000', $mentions);
        $this->assertStringContainsString('19 000', $mentions);
        $this->assertStringContainsString('6 000', $mentions);
        $this->assertStringContainsString('propriété du client', $mentions);
    }

    // ---------------------------------------------------------------------
    // TVA
    // ---------------------------------------------------------------------

    public function testUneEntrepriseNonAssujettieNAfficheAucuneTva(): void
    {
        $document = $this->fabrique(assujetti: false)->facturePour($this->prestation(150000));

        $this->assertFalse($document->estSoumisALaTva());
        $this->assertSame(0, $document->getTauxTva());
        $this->assertSame(0, $document->getTotalTva());
        $this->assertSame(150000, $document->getTotalTtc());
    }

    /**
     * Un document sans la moindre ligne taxable n'affiche pas de taux :
     * annoncer « TVA 18 % — 0 FCFA » serait trompeur.
     */
    public function testUnDocumentSansLigneTaxableNAfficheAucunTaux(): void
    {
        $reservation = $this->reservation(0, caution: 50000);
        $document = $this->fabrique()->devisPour($reservation);

        $this->assertSame(0, $document->getTauxTva());
        $this->assertSame(50000, $document->getTotalTtc());
    }

    public function testLaTvaEstArrondieAuFranc(): void
    {
        // 18 % de 12 345 = 2 222,1 → 2 222.
        $document = $this->fabrique()->facturePour($this->prestation(12345));

        $this->assertSame(2222, $document->getTotalTva());
        $this->assertSame(14567, $document->getTotalTtc());
    }

    // ---------------------------------------------------------------------
    // Le document est une photographie
    // ---------------------------------------------------------------------

    public function testLIdentiteDuClientEstRecopieeALEmission(): void
    {
        $client = (new Client())->setNom('Kouassi SARL')->setLieuHabitation('Abidjan')
            ->setEmail('contact@kouassi.ci');
        $document = $this->fabrique()->facturePour($this->prestation(50000, $client));

        $this->assertSame('Kouassi SARL', $document->getClientNom());

        // Le client change de nom : le document déjà émis n'en sait rien.
        $client->setNom('Kouassi & Fils SA');
        $this->assertSame('Kouassi SARL', $document->getClientNom());
    }

    public function testLesTotauxSeDeduisentToujoursDesLignes(): void
    {
        foreach ([
            $this->prestation(150000),
            $this->reservation(90000, caution: 50000),
            $this->commande(budget: 25000, frais: 2000, depenses: [19000]),
        ] as $dossier) {
            $document = $this->fabrique()->facturePour($dossier);

            $this->assertSame(
                $document->getTotalHt() + $document->getTotalTva() + $document->getTotalNonTaxable(),
                $document->getTotalTtc(),
                'Le net à payer doit toujours se déduire des lignes.',
            );
        }
    }

    public function testUnDossierInconnuNEstPasFacturable(): void
    {
        $inconnu = new class implements Reglable {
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
        };

        $this->expectException(\InvalidArgumentException::class);
        $this->fabrique()->facturePour($inconnu);
    }

    public function testLeNomDeFichierEstTireDuNumero(): void
    {
        $document = $this->fabrique()->facturePour($this->prestation(50000));

        $this->assertSame($document->getNumero().'.pdf', $document->nomDeFichier());
    }

    // ---------------------------------------------------------------------
    // Fabriques
    // ---------------------------------------------------------------------

    /**
     * Le numéroteur est le vrai service, monté sur un gestionnaire d'entités
     * simulé : le compteur naît à chaque appel, ce qui suffit ici. Sa logique
     * de série est éprouvée à part (NumeroteurDocumentsTest).
     */
    private function fabrique(bool $assujetti = true): FabriqueDocuments
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(
            static fn (callable $traitement) => $traitement($em)
        );

        $compteurs = $this->createMock(CompteurDocumentRepository::class);
        $compteurs->method('trouverVerrouille')->willReturn(null);

        return new FabriqueDocuments(
            new NumeroteurDocuments($em, $compteurs),
            new MarcheFinanceService(),
            $this->createMock(DocumentCommercialRepository::class),
            self::TAUX,
            $assujetti,
        );
    }

    private function client(): Client
    {
        return (new Client())->setNom('Kouassi SARL')->setLieuHabitation('Abidjan');
    }

    private function prestation(int $montant, ?Client $client = null): Prestation
    {
        return new Prestation(
            $client ?? $this->client(),
            TypePrestation::AUDIOVISUEL,
            new MontantFige($montant, 'Reportage audiovisuel'),
        );
    }

    private function reservation(int $montant, int $caution = 0): Reservation
    {
        $reservation = new Reservation(
            (new Vehicule())->setImmatriculation('AB 1234 CI')->setMarque('Toyota')->setModele('Hilux')
                ->setCategorie(CategorieVehicule::PICKUP)->setNombrePlaces(5),
            $this->client(),
            new Periode(new \DateTimeImmutable('2026-09-01 08:00'), new \DateTimeImmutable('2026-09-04 08:00')),
            new MontantFige($montant, 'Location pick-up — 3 jours'),
        );

        return $caution > 0 ? $reservation->setMontantCaution($caution) : $reservation;
    }

    /**
     * @param list<int> $depenses
     */
    private function commande(int $budget, int $frais, array $depenses = []): CommandeMarche
    {
        $commande = (new CommandeMarche($this->client(), new MontantFige($frais, 'Frais de service Marché')))
            ->setListeCourses('Riz, huile, tomates')
            ->setBudgetConfie($budget)
        ;

        foreach ($depenses as $index => $montant) {
            $commande->addDepense(
                (new DepenseMarche())->setLibelle('Achat '.($index + 1))->setMontant($montant)
            );
        }

        return $commande;
    }
}
