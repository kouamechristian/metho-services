<?php

namespace App\Tests\Fonctionnel\Workflow;

use App\DataFixtures\JeuDeDonnees;
use App\Entity\Client;
use App\Entity\Reservation;
use App\Enum\StatutReservation;
use App\Tests\Fonctionnel\CasApi;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cycle de vie d'une réservation, parcouru par l'API.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  LE POINT QUI JUSTIFIE CES TESTS
 *
 *  La confirmation est le moment où le véhicule est réellement engagé, et
 *  c'est le seul endroit où la double réservation peut encore être évitée :
 *  plusieurs clients ont le droit de *demander* le même créneau, un seul peut
 *  l'obtenir.
 *
 *  Cette règle repose sur un assemblage que ni un test unitaire de workflow ni
 *  un test unitaire de service ne peut valider seul — le guard doit être
 *  branché sur la machine à états, interroger le vérificateur de
 *  disponibilité, et celui-ci doit voir en base les réservations concurrentes.
 *  Il suffit qu'un maillon manque pour que deux clients repartent avec la même
 *  voiture, et chaque maillon passe ses propres tests.
 * ─────────────────────────────────────────────────────────────────────────
 */
final class ReservationParcoursTest extends CasApi
{
    // -----------------------------------------------------------------
    //  Refus de la double réservation
    // -----------------------------------------------------------------

    /**
     * Le jeu de données place une demande et une réservation ferme sur le
     * même véhicule aux mêmes dates. Confirmer la demande reviendrait à louer
     * deux fois la même voiture : le guard doit s'y opposer.
     */
    public function testConfirmerUneDemandeSurUnCreneauDejaEngageEstRefuse(): void
    {
        $id = $this->demandeConcurrente()->getId();

        $reponse = $this->transition(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'confirmer');

        $this->assertStatut(Response::HTTP_CONFLICT, $reponse);

        // Le motif doit nommer le véhicule en cause : c'est ce que lit
        // l'agent au guichet.
        $this->assertStringContainsString(
            JeuDeDonnees::VEHICULE_RESERVE_IMMAT,
            (string) $reponse->getContent(),
        );

        $this->assertStatutEnBase(StatutReservation::DEMANDE, $id, 'Un refus ne doit rien écrire.');
    }

    /**
     * Corollaire : le bouton ne doit pas non plus être proposé. Une action
     * annoncée puis refusée est une promesse non tenue.
     */
    public function testLaConfirmationNEstMemePasProposeeSurUnCreneauPris(): void
    {
        $id = $this->demandeConcurrente()->getId();

        $reponse = $this->requeteEnTantQue(
            JeuDeDonnees::EMAIL_SUPERVISEUR,
            'GET',
            '/api/location/reservations/'.$id,
        );

        $this->assertStatut(Response::HTTP_OK, $reponse);
        $this->assertNotContains('confirmer', $this->donnees($reponse)['transitions'] ?? []);
    }

    /**
     * La même demande, déplacée sur un créneau libre, se confirme sans
     * difficulté : c'est bien le chevauchement qui bloquait, et non la
     * demande elle-même.
     */
    public function testLaMemeDemandeSeConfirmeUneFoisLeCreneauLibere(): void
    {
        $demande = $this->demandeConcurrente();
        $id = $demande->getId();

        // On écarte la demande de la période occupée.
        $demande->setDateDebut(JeuDeDonnees::jour(80));
        $demande->setDateFin(JeuDeDonnees::jour(82));
        $this->em()->flush();
        $this->em()->clear();

        $this->assertTransitionAcceptee(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'confirmer', 'confirmee');
        $this->assertStatutEnBase(StatutReservation::CONFIRMEE, $id);
    }

    // -----------------------------------------------------------------
    //  Parcours nominal
    // -----------------------------------------------------------------

    public function testLeParcoursNominalVaDeLaConfirmationAuRetourDuVehicule(): void
    {
        $id = $this->reservationFerme()->getId();

        $this->assertTransitionAcceptee(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'demarrer', 'en_cours');
        $this->assertTransitionAcceptee(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'terminer', 'terminee');

        $this->assertStatutEnBase(StatutReservation::TERMINEE, $id);
    }

    public function testUneLocationTermineeNeSAnnulePlus(): void
    {
        $id = $this->reservationFerme()->getId();

        $this->transition(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'demarrer');
        $this->transition(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'terminer');

        $reponse = $this->transition(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'annuler');

        $this->assertStatut(Response::HTTP_CONFLICT, $reponse);
        $this->assertStatutEnBase(StatutReservation::TERMINEE, $id);
    }

    public function testLAnnulationResteOuverteTantQueLeVehiculeNEstPasRentre(): void
    {
        $id = $this->reservationFerme()->getId();

        $this->assertTransitionAcceptee(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'annuler', 'annulee');
    }

    // -----------------------------------------------------------------
    //  Règles portées par le guard
    // -----------------------------------------------------------------

    /**
     * Un véhicule loué avec chauffeur ne part pas sans conducteur désigné.
     */
    public function testUneLocationAvecChauffeurNeDemarrePasSansConducteur(): void
    {
        $reservation = $this->reservationFerme();
        $id = $reservation->getId();

        $reservation->setChauffeur(null);
        $this->em()->flush();
        $this->em()->clear();

        $reponse = $this->transition(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'demarrer');

        $this->assertStatut(Response::HTTP_CONFLICT, $reponse);
        $this->assertStringContainsString('chauffeur', (string) $reponse->getContent());
        $this->assertStatutEnBase(StatutReservation::CONFIRMEE, $id);
    }

    /**
     * Valider une réservation relève de l'encadrement. Un client la consulte
     * — il a bien RESERVATION_VIEW — mais ne se l'accorde pas à lui-même.
     */
    public function testUnClientNeConfirmePasSaPropreReservation(): void
    {
        $id = $this->demandeConcurrente()->getId();

        $reponse = $this->transition(JeuDeDonnees::EMAIL_CLIENT, $id, 'confirmer');

        $this->assertStatut(Response::HTTP_CONFLICT, $reponse);
        $this->assertStatutEnBase(StatutReservation::DEMANDE, $id);
    }

    public function testUneTransitionEstRefuseeSansJeton(): void
    {
        $id = $this->reservationFerme()->getId();

        $reponse = $this->requete('POST', $this->chemin($id, 'annuler'));

        $this->assertStatut(Response::HTTP_UNAUTHORIZED, $reponse);
    }

    // -----------------------------------------------------------------
    //  Aides
    // -----------------------------------------------------------------

    /**
     * La demande qui vise le même véhicule et le même créneau que la
     * réservation ferme.
     */
    private function demandeConcurrente(): Reservation
    {
        return $this->trouver(Reservation::class, [
            'client' => $this->clientPrincipal(),
            'statut' => StatutReservation::DEMANDE,
        ]);
    }

    private function reservationFerme(): Reservation
    {
        return $this->trouver(Reservation::class, [
            'client' => $this->clientPrincipal(),
            'statut' => StatutReservation::CONFIRMEE,
        ]);
    }

    private function clientPrincipal(): Client
    {
        return $this->trouver(Client::class, ['nom' => 'Kouassi Awa']);
    }

    private function assertTransitionAcceptee(
        string $email,
        int $id,
        string $transition,
        string $statutAttendu,
    ): void {
        $reponse = $this->transition($email, $id, $transition);

        $this->assertStatut(
            Response::HTTP_OK,
            $reponse,
            sprintf('La transition « %s » aurait dû être acceptée.', $transition),
        );

        $this->assertSame(
            $statutAttendu,
            $this->donnees($reponse)['reservation']['statut'] ?? null,
        );
    }

    private function assertStatutEnBase(StatutReservation $attendu, int $id, string $message = ''): void
    {
        $this->em()->clear();

        $reservation = $this->em()->find(Reservation::class, $id);

        self::assertNotNull($reservation);
        self::assertSame($attendu, $reservation->getStatut(), $message);
    }

    private function transition(string $email, int $id, string $transition): Response
    {
        return $this->requeteEnTantQue($email, 'POST', $this->chemin($id, $transition));
    }

    private function chemin(int $id, string $transition): string
    {
        return sprintf('/api/location/reservations/%d/transitions/%s', $id, $transition);
    }
}
