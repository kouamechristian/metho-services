<?php

namespace App\Tests\Fonctionnel\Api;

use App\DataFixtures\JeuDeDonnees;
use App\Entity\CommandeMarche;
use App\Entity\Formule;
use App\Tests\Fonctionnel\CasApi;
use Symfony\Component\HttpFoundation\Response;

/**
 * Endpoints du pôle Marché.
 *
 * Deux propriétés sont éprouvées ici, et ce sont les deux qui coûtent cher si
 * elles cèdent :
 *
 *  • le **cloisonnement** — un client ne voit que ses commandes, et un
 *    identifiant deviné n'ouvre pas le dossier du voisin ;
 *  • la **séparation des deux natures d'argent** — le budget confié n'est pas
 *    un revenu, et la réponse ne doit nulle part les additionner.
 */
final class MarcheApiTest extends CasApi
{
    // -----------------------------------------------------------------
    //  Périmètre de lecture
    // -----------------------------------------------------------------

    public function testUnClientNeVoitQueSesPropresCommandes(): void
    {
        $reponse = $this->requeteEnTantQue(JeuDeDonnees::EMAIL_CLIENT, 'GET', '/api/marche/commandes');

        $this->assertStatut(Response::HTTP_OK, $reponse);

        $commandes = $this->donnees($reponse)['commandes'] ?? [];
        $this->assertNotEmpty($commandes);

        foreach ($commandes as $commande) {
            $this->assertSame(
                'Kouassi Awa',
                $commande['client']['nom'] ?? null,
                'Une commande d\'un autre client s\'est glissée dans la liste.',
            );
        }
    }

    public function testUnClientSansDossierObtientUneListeVideEtNonUneErreur(): void
    {
        $reponse = $this->requeteEnTantQue(
            JeuDeDonnees::EMAIL_CLIENT_SANS_DOSSIER,
            'GET',
            '/api/marche/commandes',
        );

        $this->assertStatut(Response::HTTP_OK, $reponse);
        $this->assertSame([], $this->donnees($reponse)['commandes'] ?? null);
    }

    /**
     * Le cœur du cloisonnement : l'identifiant est valide, la commande existe,
     * mais elle appartient à quelqu'un d'autre.
     */
    public function testUnClientNePeutPasOuvrirLaCommandeDUnAutre(): void
    {
        $commande = $this->trouver(CommandeMarche::class, ['listeCourses' => 'Fournitures de bureau']);

        $reponse = $this->requeteEnTantQue(
            JeuDeDonnees::EMAIL_CLIENT,
            'GET',
            '/api/marche/commandes/'.$commande->getId(),
        );

        $this->assertStatut(Response::HTTP_FORBIDDEN, $reponse);

        // Le message doit être celui d'un dossier inexistant : distinguer les
        // deux permettrait de sonder l'existence des dossiers d'autrui.
        $this->assertStringContainsString('introuvable', (string) $reponse->getContent());
    }

    public function testUneCommandeInexistanteNeRevelePasLaDifferenceAvecUnDossierInterdit(): void
    {
        $reponse = $this->requeteEnTantQue(JeuDeDonnees::EMAIL_CLIENT, 'GET', '/api/marche/commandes/999999');

        $this->assertContains(
            $reponse->getStatusCode(),
            [Response::HTTP_NOT_FOUND, Response::HTTP_FORBIDDEN],
            'Un dossier inexistant ne doit pas produire d\'erreur serveur.',
        );
    }

    public function testLaListeEstRefuseeSansJeton(): void
    {
        $this->assertStatut(Response::HTTP_UNAUTHORIZED, $this->requete('GET', '/api/marche/commandes'));
    }

    // -----------------------------------------------------------------
    //  Bilan financier
    // -----------------------------------------------------------------

    /**
     * Le détail expose les deux natures d'argent séparément. Aucune clé ne
     * doit les additionner : un « total » à 52 000 laisserait croire que
     * l'agence a encaissé le budget du client.
     */
    public function testLeDetailSepareLeBudgetConfieDesFraisDeService(): void
    {
        $commande = $this->trouver(CommandeMarche::class, ['listeCourses' => 'Provisions du mois']);

        $reponse = $this->requeteEnTantQue(
            JeuDeDonnees::EMAIL_CLIENT,
            'GET',
            '/api/marche/commandes/'.$commande->getId(),
        );

        $this->assertStatut(Response::HTTP_OK, $reponse);

        $finances = $this->donnees($reponse)['commande']['finances'] ?? [];

        $this->assertSame(JeuDeDonnees::BUDGET_EN_COURSE, $finances['budgetConfie'] ?? null);
        $this->assertSame(JeuDeDonnees::DEPENSES_EN_COURSE, $finances['totalDepenses'] ?? null);
        $this->assertSame(JeuDeDonnees::FRAIS_SERVICE, $finances['fraisService'] ?? null);

        // 50 000 confiés − 30 000 dépensés = 20 000 à rendre, sans dépassement.
        $this->assertSame(20_000, $finances['monnaieARendre'] ?? null);
        $this->assertSame(0, $finances['depassement'] ?? null);

        // Ce que l'opération coûte au client : ses achats plus les frais.
        // Le budget non dépensé n'en fait pas partie.
        $this->assertSame(
            JeuDeDonnees::DEPENSES_EN_COURSE + JeuDeDonnees::FRAIS_SERVICE,
            $finances['coutTotalPourClient'] ?? null,
        );
    }

    /**
     * Dépenses supérieures au budget : la monnaie à rendre tombe à zéro — et
     * non en négatif — et l'avance du collecteur apparaît en dépassement.
     */
    public function testUnBudgetDepasseNeProduitPasDeMonnaieNegative(): void
    {
        $commande = $this->trouver(CommandeMarche::class, ['listeCourses' => 'Matériel de chantier']);

        $reponse = $this->requeteEnTantQue(
            JeuDeDonnees::EMAIL_CLIENT,
            'GET',
            '/api/marche/commandes/'.$commande->getId(),
        );

        $this->assertStatut(Response::HTTP_OK, $reponse);

        $finances = $this->donnees($reponse)['commande']['finances'] ?? [];

        $this->assertSame(0, $finances['monnaieARendre'] ?? null);
        $this->assertSame(
            JeuDeDonnees::DEPENSES_EN_DEPASSEMENT - JeuDeDonnees::BUDGET_EN_DEPASSEMENT,
            $finances['depassement'] ?? null,
        );
    }

    // -----------------------------------------------------------------
    //  Dépôt d'une commande
    // -----------------------------------------------------------------

    public function testUnClientDeposeUneCommandeEtLeTarifEstFigeParLagence(): void
    {
        $formule = $this->trouver(Formule::class, ['libelle' => 'Frais de service — course simple']);

        $reponse = $this->requeteEnTantQue(JeuDeDonnees::EMAIL_CLIENT, 'POST', '/api/marche/commandes', [
            'listeCourses' => 'Farine, sucre, lait',
            'budgetConfie' => 12_000,
            'lieuLivraison' => 'Cocody Angré',
            'telephone' => '+225 07 00 00 00 01',
            'formuleId' => $formule->getId(),
            // Tentative de fixer soi-même sa rémunération : ne doit pas être lue.
            'fraisService' => 1,
        ]);

        $this->assertStatut(Response::HTTP_CREATED, $reponse);

        $commande = $this->donnees($reponse)['commande'] ?? [];

        $this->assertSame(12_000, $commande['budgetConfie'] ?? null);
        $this->assertSame(
            JeuDeDonnees::FRAIS_SERVICE,
            $commande['fraisService'] ?? null,
            'Le tarif doit être figé depuis la formule, jamais repris de la requête.',
        );
        $this->assertSame('nouvelle', $commande['statut'] ?? null);
    }

    public function testUneFormuleInconnueEstRefusee(): void
    {
        $reponse = $this->requeteEnTantQue(JeuDeDonnees::EMAIL_CLIENT, 'POST', '/api/marche/commandes', [
            'listeCourses' => 'Riz',
            'budgetConfie' => 5_000,
            'lieuLivraison' => 'Abidjan',
            'telephone' => '+225 07 00 00 00 01',
            'formuleId' => 999_999,
        ]);

        $this->assertStatut(Response::HTTP_BAD_REQUEST, $reponse);
    }

    public function testUneFormuleDesactiveeNePeutPlusEtreCommandee(): void
    {
        $retiree = $this->trouver(Formule::class, ['libelle' => 'Ancienne formule événementiel']);

        $reponse = $this->requeteEnTantQue(JeuDeDonnees::EMAIL_CLIENT, 'POST', '/api/marche/commandes', [
            'listeCourses' => 'Riz',
            'budgetConfie' => 5_000,
            'lieuLivraison' => 'Abidjan',
            'telephone' => '+225 07 00 00 00 01',
            'formuleId' => $retiree->getId(),
        ]);

        $this->assertStatut(Response::HTTP_BAD_REQUEST, $reponse);
    }

    /**
     * Les champs manquants doivent être signalés un par un : une application
     * mobile ne peut surligner le bon champ qu'à cette condition.
     */
    public function testUneCommandeIncompleteEstRefuseeChampParChamp(): void
    {
        $formule = $this->trouver(Formule::class, ['libelle' => 'Frais de service — course simple']);

        $reponse = $this->requeteEnTantQue(JeuDeDonnees::EMAIL_CLIENT, 'POST', '/api/marche/commandes', [
            'listeCourses' => '',
            'budgetConfie' => 0,
            'lieuLivraison' => '',
            'telephone' => '',
            'formuleId' => $formule->getId(),
        ]);

        $this->assertStatut(Response::HTTP_UNPROCESSABLE_ENTITY, $reponse);

        $charge = $this->donnees($reponse);

        $this->assertArrayHasKey('erreur', $charge);
        $this->assertNotEmpty($charge['details'] ?? [], 'Le refus doit être détaillé champ par champ.');
        $this->assertArrayHasKey('champ', $charge['details'][0]);
    }

    public function testUnCorpsVideNeProvoquePasDErreurServeur(): void
    {
        $reponse = $this->requeteEnTantQue(JeuDeDonnees::EMAIL_CLIENT, 'POST', '/api/marche/commandes', []);

        $this->assertContains(
            $reponse->getStatusCode(),
            [Response::HTTP_BAD_REQUEST, Response::HTTP_UNPROCESSABLE_ENTITY],
            'Une requête vide doit être refusée proprement, pas provoquer un 500.',
        );
    }
}
