<?php

namespace App\Tests\Service;

use App\Entity\Client;
use App\Entity\ClientTelephone;
use App\Entity\CommandeMarche;
use App\Entity\Formule;
use App\Entity\Periode;
use App\Entity\Prestation;
use App\Entity\Reservation;
use App\Entity\Vehicule;
use App\Enum\CategorieVehicule;
use App\Enum\EtatVehicule;
use App\Enum\Pole;
use App\Enum\StatutCommandeMarche;
use App\Enum\StatutPrestation;
use App\Enum\StatutReservation;
use App\Enum\TypePrestation;
use App\Enum\TypeTarif;
use App\Exception\DemandeInvalideException;
use App\Exception\VehiculeIndisponibleException;
use App\Repository\AgentRepository;
use App\Repository\ClientRepository;
use App\Repository\CommandeMarcheRepository;
use App\Repository\PrestationRepository;
use App\Repository\ReservationRepository;
use App\Repository\VehiculeRepository;
use App\Service\DepotDemandes;
use App\Service\Tarificateur;
use App\Service\VerificateurDisponibilite;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Validator\Validation;

/**
 * Le passage obligé de toute création de dossier.
 *
 * Trois portes y mènent — back office, API mobile, formulaires du site — et
 * ce qui est vérifié ici l'est donc pour les trois à la fois. C'est
 * précisément l'intérêt du service : les tests qui suivent n'auraient
 * autrement de valeur que pour une seule porte.
 *
 * Tarificateur et VerificateurDisponibilite sont `final` et ne se simulent
 * pas : ce sont les vrais services, montés sur des dépôts simulés.
 */
class DepotDemandesTest extends TestCase
{
    // ---------------------------------------------------------------------
    // La fiche client
    // ---------------------------------------------------------------------

    public function testUnHabitueRetrouveSaFicheAuLieuDEnOuvrirUneSeconde(): void
    {
        $existante = (new Client())->setNom('Konan')->setLieuHabitation('Cocody');

        $depot = $this->depot(clientConnu: $existante);
        $client = $depot->trouverOuCreerLeClient('Konan K.', '+225 07 00 00 00 00', 'Yopougon');

        self::assertSame($existante, $client);
        self::assertSame('Cocody', $client->getLieuHabitation(), 'Une demande ne réécrit pas la fiche existante.');
    }

    public function testUnNouveauNumeroOuvreUneFiche(): void
    {
        $enregistres = [];
        $depot = $this->depot(clientConnu: null, clientsEnregistres: $enregistres);

        $client = $depot->trouverOuCreerLeClient('  Aya  ', '07 01 02 03 04', ' Abobo ', 'aya@exemple.test');

        self::assertSame('Aya', $client->getNom(), 'Les blancs de saisie sont retirés.');
        self::assertSame('Abobo', $client->getLieuHabitation());
        self::assertSame('aya@exemple.test', $client->getEmail());
        self::assertCount(1, $client->getTelephones());
        self::assertTrue($client->getTelephones()->first()->isPrincipal());
        self::assertCount(1, $enregistres, 'La fiche doit être enregistrée.');
    }

    public function testUnEmailVideNestPasEnregistreCommeChaineVide(): void
    {
        $depot = $this->depot(clientConnu: null);
        $client = $depot->trouverOuCreerLeClient('Aya', '0701020304', 'Abobo', '   ');

        self::assertNull($client->getEmail(), 'Un email absent vaut null, jamais une chaîne vide.');
    }

    /**
     * La reconnaissance d'un habitué repose entièrement sur cette
     * normalisation : « +225 07 00 » et « 0700 » doivent produire la même clé.
     */
    public function testLeNumeroEstRamenéASesSeulsChiffres(): void
    {
        $depot = $this->depot();

        self::assertSame('2250700000000', $depot->normaliserLeTelephone('+225 07 00 00 00 00'));
        self::assertSame('0701020304', $depot->normaliserLeTelephone('07.01.02.03.04'));
        self::assertSame('0701020304', $depot->normaliserLeTelephone('(07) 01-02-03-04'));
        self::assertSame('', $depot->normaliserLeTelephone('sans chiffre'));
    }

    /**
     * Le sous-formulaire de réservation est lu champ par champ dans la
     * requête, sans passer par le composant Formulaire : ici, la validation
     * de l'entité est la seule qui joue.
     */
    public function testUneFicheIncompleteNestPasOuverte(): void
    {
        $enregistres = [];
        $depot = $this->depot(clientConnu: null, clientsEnregistres: $enregistres);

        try {
            $depot->trouverOuCreerLeClient('', '0701020304', 'Abobo');
            self::fail('Une fiche sans nom devait être refusée.');
        } catch (DemandeInvalideException $refusee) {
            self::assertSame([], $enregistres, 'Rien ne doit être écrit quand la fiche est refusée.');
        }
    }

    public function testUneFicheExistanteNestPasSoumiseAuxContraintesDuJour(): void
    {
        // Fiche héritée, sans lieu d'habitation : la retrouver ne doit pas
        // échouer sous prétexte qu'elle ne satisferait plus la validation.
        $heritee = (new Client())->setNom('Konan');

        $depot = $this->depot(clientConnu: $heritee);

        self::assertSame($heritee, $depot->trouverOuCreerLeClient('Konan', '0700000000', 'Cocody'));
    }

    // ---------------------------------------------------------------------
    // Pôle Marché
    // ---------------------------------------------------------------------

    public function testUneCommandeNaitAuPremierStatutEtAvecUnTarifFige(): void
    {
        $enregistrees = [];
        $depot = $this->depot(commandesEnregistrees: $enregistrees);

        $commande = $depot->deposerUneCommande(
            $this->client(),
            ' Riz 25 kg, huile 5 L ',
            25000,
            ' Cocody Angré ',
            '0700000000',
            $this->formule(Pole::MARCHE, 2000),
        );

        self::assertSame(StatutCommandeMarche::NOUVELLE, $commande->getStatut());
        self::assertSame('Riz 25 kg, huile 5 L', $commande->getListeCourses());
        self::assertSame('Cocody Angré', $commande->getLieuLivraison());
        self::assertSame(25000, $commande->getBudgetConfie());
        self::assertSame(2000, $commande->getFraisService()->getMontant(), 'Le tarif est figé au dépôt.');
        self::assertCount(1, $enregistrees);
    }

    /**
     * Le montant vient du catalogue, jamais du demandeur : la signature
     * n'offre même pas d'endroit où le transmettre.
     */
    public function testLeDemandeurNeChoisitPasCeQuIlPaie(): void
    {
        $parametres = (new \ReflectionMethod(DepotDemandes::class, 'deposerUneCommande'))->getParameters();
        $noms = array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $parametres);

        self::assertNotContains('fraisService', $noms);
        self::assertNotContains('montant', $noms);
        self::assertContains('formule', $noms);
    }

    // ---------------------------------------------------------------------
    // Validation : rien d'invalide n'atteint la base
    // ---------------------------------------------------------------------

    public function testUneCommandeInvalideEstRefuseeAvantToutEnregistrement(): void
    {
        $enregistrees = [];
        $depot = $this->depot(commandesEnregistrees: $enregistrees);

        try {
            $depot->deposerUneCommande($this->client(), '', 25000, 'Cocody', '0700000000', $this->formule(Pole::MARCHE));
            self::fail('Une liste de courses vide devait être refusée.');
        } catch (DemandeInvalideException $refusee) {
            self::assertGreaterThan(0, count($refusee->violations()));
            self::assertSame([], $enregistrees, 'Rien ne doit être écrit quand la demande est refusée.');
        }
    }

    /**
     * Les violations voyagent telles quelles : c'est le chemin de propriété
     * qui permet à l'application mobile de surligner le bon champ.
     */
    public function testLeRefusDesigneLeChampFautif(): void
    {
        $depot = $this->depot();

        try {
            $depot->deposerUneCommande($this->client(), 'Riz', 25000, '', '0700000000', $this->formule(Pole::MARCHE));
            self::fail('Un lieu de livraison vide devait être refusé.');
        } catch (DemandeInvalideException $refusee) {
            $champs = [];

            foreach ($refusee->violations() as $violation) {
                $champs[] = $violation->getPropertyPath();
            }

            self::assertContains('lieuLivraison', $champs);
        }
    }

    // ---------------------------------------------------------------------
    // Pôle Prestations
    // ---------------------------------------------------------------------

    public function testUneDemandeDePrestationNaitEnDevis(): void
    {
        $enregistrees = [];
        $depot = $this->depot(prestationsEnregistrees: $enregistrees);

        $prestation = $depot->deposerUneDemandeDePrestation(
            $this->client(),
            TypePrestation::REPORTAGE_PHOTO,
            $this->formule(Pole::PRESTATION, 50000),
            lieu: ' Plateau ',
            datePrevue: new \DateTimeImmutable('2026-12-01 09:00'),
        );

        self::assertSame(StatutPrestation::DEVIS, $prestation->getStatut());
        self::assertSame('Plateau', $prestation->getLieu());
        self::assertSame(50000, $prestation->getMontant());
        self::assertCount(1, $enregistrees);
    }

    public function testUnLieuVideVautAbsenceDeLieu(): void
    {
        $depot = $this->depot();
        $prestation = $depot->deposerUneDemandeDePrestation(
            $this->client(),
            TypePrestation::INFOGRAPHIE,
            $this->formule(Pole::PRESTATION),
            lieu: '   ',
        );

        self::assertNull($prestation->getLieu());
    }

    public function testUneDureeNulleNeFigePasUnPalier(): void
    {
        $depot = $this->depot();
        $prestation = $depot->deposerUneDemandeDePrestation(
            $this->client(),
            TypePrestation::AUDIOVISUEL,
            $this->formule(Pole::PRESTATION, 75000),
            dureeSecondes: 0,
        );

        self::assertNull($prestation->getDureeSecondes());
        self::assertSame(75000, $prestation->getMontant(), 'Sans durée, c\'est le montant de base qui s\'applique.');
    }

    // ---------------------------------------------------------------------
    // Pôle Location
    // ---------------------------------------------------------------------

    public function testUneReservationNaitEnDemandeSansImmobiliserLeVehicule(): void
    {
        $enregistrees = [];
        $depot = $this->depot(reservationsEnregistrees: $enregistrees);

        $reservation = $depot->deposerUneReservation(
            $this->client(),
            $this->vehicule(),
            $this->periode(),
            $this->formule(Pole::LOCATION, 30000),
        );

        self::assertSame(
            StatutReservation::DEMANDE,
            $reservation->getStatut(),
            'Un visiteur ne s\'octroie pas un véhicule : l\'agence confirme.',
        );
        self::assertCount(1, $enregistrees);
    }

    public function testLaCautionDemandeeEstPortee(): void
    {
        $depot = $this->depot();
        $reservation = $depot->deposerUneReservation(
            $this->client(),
            $this->vehicule(),
            $this->periode(),
            $this->formule(Pole::LOCATION, 30000),
            montantCaution: 100000,
        );

        self::assertTrue($reservation->getCaution()->estDemandee());
        self::assertSame(100000, $reservation->getCaution()->getMontant());
    }

    public function testSansCautionRienNestConsigne(): void
    {
        $depot = $this->depot();
        $reservation = $depot->deposerUneReservation(
            $this->client(),
            $this->vehicule(),
            $this->periode(),
            $this->formule(Pole::LOCATION, 30000),
        );

        self::assertFalse($reservation->getCaution()->estDemandee());
    }

    /**
     * Le point critique du pôle Location : une demande que le créneau
     * condamne ne doit pas même être enregistrée, faute de quoi le back
     * office se remplirait de dossiers ingérables.
     */
    public function testUnCreneauPrisEstRefuseAvantEnregistrement(): void
    {
        $enregistrees = [];
        $vehicule = $this->vehicule();

        $depot = $this->depot(
            reservationsEnregistrees: $enregistrees,
            conflits: [new Reservation($vehicule, $this->client(), $this->periode())],
        );

        $this->expectException(VehiculeIndisponibleException::class);

        try {
            $depot->deposerUneReservation(
                $this->client(),
                $vehicule,
                $this->periode(),
                $this->formule(Pole::LOCATION, 30000),
            );
        } finally {
            self::assertSame([], $enregistrees, 'Une demande impossible ne doit rien laisser en base.');
        }
    }

    public function testLaRechercheDeVehiculesLibresNecritRien(): void
    {
        $libre = $this->vehicule();
        $depot = $this->depot(vehiculesDisponibles: [$libre]);

        self::assertSame([$libre], $depot->chercherLesVehiculesLibres($this->periode()));
    }

    // =====================================================================
    // Montage
    // =====================================================================

    /**
     * @param list<Client>       $clientsEnregistres
     * @param list<CommandeMarche> $commandesEnregistrees
     * @param list<Prestation>   $prestationsEnregistrees
     * @param list<Reservation>  $reservationsEnregistrees
     * @param list<Reservation>  $conflits
     * @param list<Vehicule>     $vehiculesDisponibles
     */
    private function depot(
        ?Client $clientConnu = null,
        array &$clientsEnregistres = [],
        array &$commandesEnregistrees = [],
        array &$prestationsEnregistrees = [],
        array &$reservationsEnregistrees = [],
        array $conflits = [],
        array $vehiculesDisponibles = [],
    ): DepotDemandes {
        $clients = $this->createMock(ClientRepository::class);
        $clients->method('findOneParTelephone')->willReturn($clientConnu);
        $clients->method('save')->willReturnCallback(
            static function (Client $client) use (&$clientsEnregistres): void { $clientsEnregistres[] = $client; },
        );

        $commandes = $this->createMock(CommandeMarcheRepository::class);
        $commandes->method('save')->willReturnCallback(
            static function (CommandeMarche $c) use (&$commandesEnregistrees): void { $commandesEnregistrees[] = $c; },
        );

        $prestations = $this->createMock(PrestationRepository::class);
        $prestations->method('save')->willReturnCallback(
            static function (Prestation $p) use (&$prestationsEnregistrees): void { $prestationsEnregistrees[] = $p; },
        );

        $reservations = $this->createMock(ReservationRepository::class);
        $reservations->method('findChevauchant')->willReturn($conflits);
        $reservations->method('save')->willReturnCallback(
            static function (Reservation $r) use (&$reservationsEnregistrees): void { $reservationsEnregistrees[] = $r; },
        );

        $vehicules = $this->createMock(VehiculeRepository::class);
        $vehicules->method('findPourAdministration')->willReturn($vehiculesDisponibles);

        return new DepotDemandes(
            $clients,
            $commandes,
            $prestations,
            $reservations,
            new Tarificateur(),
            new VerificateurDisponibilite($reservations, $vehicules, $this->createMock(AgentRepository::class)),
            Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
            new NullLogger(),
        );
    }

    private function client(): Client
    {
        $client = (new Client())->setNom('Konan')->setLieuHabitation('Cocody');
        $client->addTelephone((new ClientTelephone())->setNumero('0700000000')->setPrincipal(true));

        return $client;
    }

    private function formule(Pole $pole, int $montant = 1000): Formule
    {
        return (new Formule())
            ->setLibelle('Formule de test')
            ->setPole($pole)
            ->setTypeTarif(TypeTarif::FORFAIT)
            ->setMontant($montant)
            ->setActif(true)
        ;
    }

    private function vehicule(): Vehicule
    {
        return (new Vehicule())
            ->setImmatriculation('1234 AB 01')
            ->setMarque('Toyota')
            ->setModele('Hilux')
            ->setCategorie(CategorieVehicule::PICKUP)
            ->setNombrePlaces(5)
            ->setEtat(EtatVehicule::DISPONIBLE)
        ;
    }

    private function periode(): Periode
    {
        return new Periode(
            new \DateTimeImmutable('2026-09-01 08:00'),
            new \DateTimeImmutable('2026-09-04 08:00'),
        );
    }
}
