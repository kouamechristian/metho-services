<?php

namespace App\Tests\Fonctionnel\Api;

use App\DataFixtures\JeuDeDonnees;
use App\Entity\Client;
use App\Entity\Formule;
use App\Entity\Reservation;
use App\Entity\Vehicule;
use App\Enum\StatutReservation;
use App\Tests\Fonctionnel\CasApi;
use Symfony\Component\HttpFoundation\Response;

/**
 * Endpoints du pôle Location.
 *
 * Le point sensible est la **double réservation**. Les tests unitaires de
 * App\Service\VerificateurDisponibilite en couvrent la règle sur des doubles ;
 * ceux-ci vérifient qu'elle tient réellement de bout en bout — requête HTTP,
 * requête SQL de chevauchement, écriture — car c'est là que la règle se
 * contournerait si un contrôleur oubliait de la consulter.
 *
 * Les périodes sont exprimées par rapport au pivot du jeu de données, dont on
 * sait qu'il place la réservation ferme du jour +10 au jour +12 inclus.
 */
final class ReservationApiTest extends CasApi
{
    // -----------------------------------------------------------------
    //  Recherche de disponibilité
    // -----------------------------------------------------------------

    public function testUnCreneauLibreRemonteLesVehiculesEngageables(): void
    {
        $reponse = $this->requeteEnTantQue(
            JeuDeDonnees::EMAIL_CLIENT,
            'GET',
            $this->disponibilites(60, 62),
        );

        $this->assertStatut(Response::HTTP_OK, $reponse);

        $immatriculations = $this->immatriculations($this->donnees($reponse));

        $this->assertContains('AA-111-BB', $immatriculations);
        $this->assertContains('CC-222-DD', $immatriculations, 'Hors de sa période réservée, le véhicule est libre.');
    }

    /**
     * Sur le créneau de la réservation ferme, le véhicule concerné disparaît
     * de la liste — et lui seul.
     */
    public function testUnVehiculeDejaEngageDisparaitDesDisponibilites(): void
    {
        $reponse = $this->requeteEnTantQue(
            JeuDeDonnees::EMAIL_CLIENT,
            'GET',
            $this->disponibilites(10, 12),
        );

        $this->assertStatut(Response::HTTP_OK, $reponse);

        $immatriculations = $this->immatriculations($this->donnees($reponse));

        $this->assertNotContains('CC-222-DD', $immatriculations, 'Le véhicule est pris sur cette période.');
        $this->assertContains('AA-111-BB', $immatriculations, 'Les autres véhicules restent proposés.');
    }

    /**
     * L'immobilisation ne dépend d'aucune réservation : aucune période ne
     * rend engageable un véhicule en maintenance.
     */
    public function testUnVehiculeEnMaintenanceNEstJamaisPropose(): void
    {
        $reponse = $this->requeteEnTantQue(
            JeuDeDonnees::EMAIL_CLIENT,
            'GET',
            $this->disponibilites(200, 201),
        );

        $this->assertStatut(Response::HTTP_OK, $reponse);
        $this->assertNotContains('EE-333-FF', $this->immatriculations($this->donnees($reponse)));
    }

    public function testUnePeriodeMalFormeeEstRefusee(): void
    {
        $reponse = $this->requeteEnTantQue(
            JeuDeDonnees::EMAIL_CLIENT,
            'GET',
            '/api/location/disponibilites?du=pas-une-date&au=non-plus',
        );

        $this->assertStatut(Response::HTTP_BAD_REQUEST, $reponse);
    }

    /**
     * Une fin antérieure au début n'est pas une période : la refuser évite
     * qu'une requête absurde ne rende « tout le parc disponible ».
     */
    public function testUnePeriodeInverseeEstRefusee(): void
    {
        $reponse = $this->requeteEnTantQue(
            JeuDeDonnees::EMAIL_CLIENT,
            'GET',
            $this->disponibilites(20, 15),
        );

        $this->assertStatut(Response::HTTP_BAD_REQUEST, $reponse);
    }

    // -----------------------------------------------------------------
    //  Dépôt d'une demande
    // -----------------------------------------------------------------

    public function testUnClientDemandeUnVehiculeLibreEtLaDemandeResteANeValider(): void
    {
        $reponse = $this->demander(JeuDeDonnees::VEHICULE_LIBRE_IMMAT, 70, 72);

        $this->assertStatut(Response::HTTP_CREATED, $reponse);

        $reservation = $this->donnees($reponse)['reservation'] ?? [];

        // Une demande déposée par l'API n'immobilise rien : confirmer reste un
        // geste de l'agence.
        $this->assertSame('demande', $reservation['statut'] ?? null);
        $this->assertSame('AA-111-BB', $reservation['vehicule']['immatriculation'] ?? null);
    }

    /**
     * Le refus de la double réservation, éprouvé par l'API.
     *
     * Le code 409 est significatif : il dit à l'application mobile que la
     * demande est bien formée mais que le créneau est pris — donc qu'il faut
     * proposer une autre date, et non corriger un champ.
     */
    public function testUnCreneauDejaPrisEstRefuseAvecUnConflit(): void
    {
        $reponse = $this->demander(JeuDeDonnees::VEHICULE_RESERVE_IMMAT, 10, 12);

        $this->assertStatut(Response::HTTP_CONFLICT, $reponse);

        // Le motif doit nommer le véhicule : « indisponible » tout court
        // n'aide ni le client ni le guichet.
        $this->assertStringContainsString('CC-222-DD', (string) $reponse->getContent());
    }

    /**
     * Chevauchement partiel : la demande déborde d'un jour sur la réservation
     * ferme. C'est le cas que rate une règle de comparaison mal écrite.
     */
    public function testUnChevauchementPartielEstEgalementRefuse(): void
    {
        $reponse = $this->demander(JeuDeDonnees::VEHICULE_RESERVE_IMMAT, 12, 14);

        $this->assertStatut(Response::HTTP_CONFLICT, $reponse);
    }

    /**
     * L'intervalle est semi-ouvert : une location qui commence le jour où la
     * précédente s'achève ne chevauche rien. Sans cette convention, l'agence
     * perdrait une journée de parc entre deux locations.
     */
    public function testDeuxLocationsPeuventSEnchainerSansConflit(): void
    {
        // La réservation ferme couvre les jours +10 à +12 inclus, donc se
        // termine à minuit du jour +13. Démarrer à cet instant est licite.
        $reponse = $this->demander(JeuDeDonnees::VEHICULE_RESERVE_IMMAT, 13, 15);

        $this->assertStatut(Response::HTTP_CREATED, $reponse);
    }

    public function testUnVehiculeEnMaintenanceNePeutPasEtreDemande(): void
    {
        $reponse = $this->demander(JeuDeDonnees::VEHICULE_MAINTENANCE_IMMAT, 70, 72);

        $this->assertStatut(Response::HTTP_CONFLICT, $reponse);
        $this->assertStringContainsString('maintenance', (string) $reponse->getContent());
    }

    public function testUnVehiculeInconnuEstRefuse(): void
    {
        $formule = $this->formuleLocation();

        $reponse = $this->requeteEnTantQue(JeuDeDonnees::EMAIL_CLIENT, 'POST', '/api/location/reservations', [
            'vehiculeId' => 999_999,
            'du' => $this->instant(70),
            'au' => $this->instant(72),
            'formuleId' => $formule->getId(),
        ]);

        $this->assertStatut(Response::HTTP_BAD_REQUEST, $reponse);
    }

    /**
     * Une formule d'un autre pôle ne doit pas servir à tarifer une location :
     * ce serait le moyen le plus simple de payer une voiture au prix des
     * frais de service d'une course.
     */
    public function testUneFormuleEtrangereAuPoleLocationEstRefusee(): void
    {
        $formuleMarche = $this->trouver(Formule::class, ['libelle' => 'Frais de service — course simple']);
        $vehicule = $this->trouver(Vehicule::class, ['immatriculation' => JeuDeDonnees::VEHICULE_LIBRE_IMMAT]);

        $reponse = $this->requeteEnTantQue(JeuDeDonnees::EMAIL_CLIENT, 'POST', '/api/location/reservations', [
            'vehiculeId' => $vehicule->getId(),
            'du' => $this->instant(70),
            'au' => $this->instant(72),
            'formuleId' => $formuleMarche->getId(),
        ]);

        $this->assertStatut(Response::HTTP_BAD_REQUEST, $reponse);
    }

    public function testUneDemandeEstRefuseeSansJeton(): void
    {
        $vehicule = $this->trouver(Vehicule::class, ['immatriculation' => JeuDeDonnees::VEHICULE_LIBRE_IMMAT]);

        $reponse = $this->requete('POST', '/api/location/reservations', [
            'vehiculeId' => $vehicule->getId(),
            'du' => $this->instant(70),
            'au' => $this->instant(72),
            'formuleId' => $this->formuleLocation()->getId(),
        ]);

        $this->assertStatut(Response::HTTP_UNAUTHORIZED, $reponse);
    }

    // -----------------------------------------------------------------
    //  Périmètre
    // -----------------------------------------------------------------

    public function testUnClientNePeutPasOuvrirLaReservationDUnAutre(): void
    {
        $autrui = $this->trouver(Reservation::class, ['client' => $this->clientDeComptoir()]);

        $reponse = $this->requeteEnTantQue(
            JeuDeDonnees::EMAIL_CLIENT,
            'GET',
            '/api/location/reservations/'.$autrui->getId(),
        );

        $this->assertStatut(Response::HTTP_FORBIDDEN, $reponse);
    }

    public function testLeDetailIndiqueLesTransitionsOuvertes(): void
    {
        $reservation = $this->trouver(Reservation::class, [
            'client' => $this->clientPrincipal(),
            'statut' => StatutReservation::CONFIRMEE,
        ]);

        $reponse = $this->requeteEnTantQue(
            JeuDeDonnees::EMAIL_SUPERVISEUR,
            'GET',
            '/api/location/reservations/'.$reservation->getId(),
        );

        $this->assertStatut(Response::HTTP_OK, $reponse);

        $transitions = $this->donnees($reponse)['transitions'] ?? [];

        // Depuis « confirmée », on démarre la location ou on annule.
        $this->assertContains('demarrer', $transitions);
        $this->assertContains('annuler', $transitions);
        $this->assertNotContains('confirmer', $transitions, 'Une réservation confirmée ne se confirme plus.');
    }

    // -----------------------------------------------------------------
    //  Aides
    // -----------------------------------------------------------------

    private function demander(string $immatriculation, int $duJour, int $auJour): Response
    {
        $vehicule = $this->trouver(Vehicule::class, ['immatriculation' => $immatriculation]);

        return $this->requeteEnTantQue(JeuDeDonnees::EMAIL_CLIENT, 'POST', '/api/location/reservations', [
            'vehiculeId' => $vehicule->getId(),
            'du' => $this->instant($duJour),
            'au' => $this->instant($auJour),
            'formuleId' => $this->formuleLocation()->getId(),
        ]);
    }

    private function formuleLocation(): Formule
    {
        return $this->trouver(Formule::class, ['libelle' => 'Location berline — par jour']);
    }

    private function clientDeComptoir(): Client
    {
        return $this->trouver(Client::class, ['nom' => 'Entreprise Sikadi']);
    }

    private function clientPrincipal(): Client
    {
        return $this->trouver(Client::class, ['nom' => 'Kouassi Awa']);
    }

    private function disponibilites(int $duJour, int $auJour): string
    {
        return sprintf(
            '/api/location/disponibilites?du=%s&au=%s',
            urlencode($this->instant($duJour)),
            urlencode($this->instant($auJour)),
        );
    }

    private function instant(int $jour): string
    {
        return JeuDeDonnees::jour($jour)->format(\DateTimeInterface::ATOM);
    }

    /**
     * @param array<array-key, mixed> $charge
     *
     * @return list<string>
     */
    private function immatriculations(array $charge): array
    {
        return array_map(
            static fn (array $vehicule): string => (string) ($vehicule['immatriculation'] ?? ''),
            $charge['vehicules'] ?? [],
        );
    }
}
