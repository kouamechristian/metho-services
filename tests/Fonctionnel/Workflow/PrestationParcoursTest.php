<?php

namespace App\Tests\Fonctionnel\Workflow;

use App\DataFixtures\JeuDeDonnees;
use App\Entity\Client;
use App\Entity\Livrable;
use App\Entity\Prestation;
use App\Enum\StatutPrestation;
use App\Tests\Fonctionnel\CasApi;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cycle de vie d'une prestation, parcouru par l'API.
 *
 * Deux règles se superposent sur ce workflow, et elles sont de natures
 * différentes :
 *
 *  • une **habilitation** par transition — dont la facturation, volontairement
 *    réservée à la comptabilité alors que l'encadrement pilote tout le reste ;
 *  • une **règle métier** sur la livraison — aucun dossier ne se déclare livré
 *    tant que tous les livrables ne sont pas remis.
 *
 * La seconde est celle qui se perdrait le plus facilement : elle ne tient à
 * aucun statut, seulement au contenu du dossier.
 */
final class PrestationParcoursTest extends CasApi
{
    // -----------------------------------------------------------------
    //  Parcours nominal
    // -----------------------------------------------------------------

    public function testLeParcoursNominalVaDuDevisALaFacture(): void
    {
        $id = $this->devis()->getId();

        $this->assertStatutEnBase(StatutPrestation::DEVIS, $id);

        $this->assertTransitionAcceptee(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'confirmer', 'confirmee');
        $this->assertTransitionAcceptee(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'planifier', 'planifiee');
        $this->assertTransitionAcceptee(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'demarrer_realisation', 'en_realisation');

        // La livraison exige des livrables remis : on les dépose d'abord.
        $this->remettreUnLivrable($id);

        $this->assertTransitionAcceptee(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'livrer', 'livree');

        // L'émission de la facture relève de la comptabilité, et d'elle seule.
        $this->assertTransitionAcceptee(JeuDeDonnees::EMAIL_COMPTABLE, $id, 'facturer', 'facturee');

        $this->assertStatutEnBase(StatutPrestation::FACTUREE, $id);
    }

    // -----------------------------------------------------------------
    //  La règle des livrables
    // -----------------------------------------------------------------

    /**
     * Une prestation en cours de réalisation, sans aucun livrable, ne se
     * déclare pas livrée — quelle que soit l'habilitation du demandeur.
     */
    public function testUnePrestationSansLivrableNeSeDeclarePasLivree(): void
    {
        $id = $this->enRealisation()->getId();

        $reponse = $this->transition(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'livrer');

        $this->assertStatut(Response::HTTP_CONFLICT, $reponse);
        $this->assertStringContainsString('livrable', (string) $reponse->getContent());
        $this->assertStatutEnBase(StatutPrestation::EN_REALISATION, $id);
    }

    /**
     * Un livrable enregistré mais non remis ne suffit pas davantage : c'est
     * la remise qui compte, pas l'intention.
     */
    public function testUnLivrableNonRemisNeSuffitPas(): void
    {
        $prestation = $this->enRealisation();
        $id = $prestation->getId();

        $prestation->addLivrable(new Livrable('Montage vidéo'));
        $this->em()->flush();
        $this->em()->clear();

        $reponse = $this->transition(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'livrer');

        $this->assertStatut(Response::HTTP_CONFLICT, $reponse);
        $this->assertStatutEnBase(StatutPrestation::EN_REALISATION, $id);
    }

    public function testUnePrestationDontTousLesLivrablesSontRemisPeutEtreLivree(): void
    {
        $id = $this->enRealisation()->getId();

        $this->remettreUnLivrable($id);

        $this->assertTransitionAcceptee(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'livrer', 'livree');
    }

    // -----------------------------------------------------------------
    //  Habilitations
    // -----------------------------------------------------------------

    /**
     * Séparation des tâches : le superviseur pilote le dossier de bout en
     * bout, mais n'émet pas la facture.
     */
    public function testUnSuperviseurNeFacturePasUnePrestation(): void
    {
        $id = $this->enRealisation()->getId();
        $this->remettreUnLivrable($id);
        $this->transition(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'livrer');

        $reponse = $this->transition(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'facturer');

        $this->assertStatut(Response::HTTP_CONFLICT, $reponse);
        $this->assertStringContainsString('Habilitation', (string) $reponse->getContent());
        $this->assertStatutEnBase(StatutPrestation::LIVREE, $id);
    }

    public function testUnClientNeConfirmePasSonPropreDevis(): void
    {
        $id = $this->devis()->getId();

        $reponse = $this->transition(JeuDeDonnees::EMAIL_CLIENT, $id, 'confirmer');

        $this->assertStatut(Response::HTTP_CONFLICT, $reponse);
        $this->assertStatutEnBase(StatutPrestation::DEVIS, $id);
    }

    // -----------------------------------------------------------------
    //  Bornes du cycle
    // -----------------------------------------------------------------

    public function testUnSautDEtapeEstRefuse(): void
    {
        $id = $this->devis()->getId();

        $reponse = $this->transition(JeuDeDonnees::EMAIL_COMPTABLE, $id, 'facturer');

        $this->assertStatut(Response::HTTP_CONFLICT, $reponse);
        $this->assertStatutEnBase(StatutPrestation::DEVIS, $id);
    }

    /**
     * L'annulation reste ouverte tant que la facture n'est pas émise : une
     * prestation facturée engage comptablement, elle ne s'efface plus.
     */
    public function testUnePrestationFactureeNeSAnnulePlus(): void
    {
        $id = $this->enRealisation()->getId();
        $this->remettreUnLivrable($id);
        $this->transition(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'livrer');
        $this->transition(JeuDeDonnees::EMAIL_COMPTABLE, $id, 'facturer');

        $reponse = $this->transition(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'annuler');

        $this->assertStatut(Response::HTTP_CONFLICT, $reponse);
        $this->assertStatutEnBase(StatutPrestation::FACTUREE, $id);
    }

    public function testLAnnulationResteOuverteAvantLaFacturation(): void
    {
        $id = $this->enRealisation()->getId();

        $this->assertTransitionAcceptee(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'annuler', 'annulee');
    }

    // -----------------------------------------------------------------
    //  Aides
    // -----------------------------------------------------------------

    /**
     * Ajoute un livrable et le déclare remis, sans passer par le téléversement
     * de fichier — ce n'est pas l'objet de ces tests.
     */
    private function remettreUnLivrable(int $id): void
    {
        $this->em()->clear();

        $prestation = $this->em()->find(Prestation::class, $id);
        self::assertNotNull($prestation);

        $livrable = new Livrable('Reportage remis');
        $livrable->setDateLivraison(new \DateTimeImmutable());
        $prestation->addLivrable($livrable);

        $this->em()->flush();
        $this->em()->clear();
    }

    private function devis(): Prestation
    {
        return $this->trouver(Prestation::class, [
            'client' => $this->clientPrincipal(),
            'statut' => StatutPrestation::DEVIS,
        ]);
    }

    private function enRealisation(): Prestation
    {
        return $this->trouver(Prestation::class, [
            'client' => $this->clientPrincipal(),
            'statut' => StatutPrestation::EN_REALISATION,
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
            $this->donnees($reponse)['prestation']['statut'] ?? null,
        );
    }

    private function assertStatutEnBase(StatutPrestation $attendu, int $id, string $message = ''): void
    {
        $this->em()->clear();

        $prestation = $this->em()->find(Prestation::class, $id);

        self::assertNotNull($prestation);
        self::assertSame($attendu, $prestation->getStatut(), $message);
    }

    private function transition(string $email, int $id, string $transition): Response
    {
        return $this->requeteEnTantQue($email, 'POST', sprintf('/api/prestations/%d/transitions/%s', $id, $transition));
    }
}
