<?php

namespace App\Tests\Fonctionnel\Workflow;

use App\DataFixtures\JeuDeDonnees;
use App\Entity\CommandeMarche;
use App\Enum\StatutCommandeMarche;
use App\Tests\Fonctionnel\CasApi;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cycle de vie d'une commande Marché, parcouru par l'API.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  CE QUE CES TESTS AJOUTENT AUX TESTS UNITAIRES DE WORKFLOW
 *
 *  tests/Workflow/CommandeMarcheWorkflowTest vérifie la machine à états sur
 *  un objet en mémoire : les places, les transitions, les sauts interdits.
 *  C'est nécessaire, et insuffisant sur trois points, tous couverts ici :
 *
 *   • les **guards** ne sont pas branchés dans un test unitaire : personne
 *     n'y vérifie qu'une transition exige bien son habilitation ;
 *   • le **statut n'est pas relu en base** : rien ne prouve que la transition
 *     appliquée a été enregistrée ;
 *   • la **traduction en réponse HTTP** — un refus doit donner 409, pas 500.
 * ─────────────────────────────────────────────────────────────────────────
 */
final class CommandeMarcheParcoursTest extends CasApi
{
    // -----------------------------------------------------------------
    //  Parcours nominal
    // -----------------------------------------------------------------

    /**
     * Le trajet complet, de la commande neuve à la livraison.
     *
     * Chaque étape est franchie par le compte qui en a réellement
     * l'habilitation : l'encaissement par la comptabilité, l'affectation par
     * l'encadrement, l'exécution par le superviseur. C'est la séparation des
     * tâches, éprouvée en marchant.
     */
    public function testLeParcoursNominalVaDeLaCommandeNeuveALaLivraison(): void
    {
        $id = $this->commande('Riz 25 kg, huile 5 L, tomates')->getId();

        $this->assertStatutEnBase(StatutCommandeMarche::NOUVELLE, $id);

        // L'encaissement du budget est un geste de caisse.
        $this->assertTransitionAcceptee(JeuDeDonnees::EMAIL_COMPTABLE, $id, 'enregistrer_paiement', 'payee');

        // La répartition du travail relève de l'encadrement.
        $this->assertTransitionAcceptee(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'affecter_collecteur', 'affectee');

        foreach ([
            'demarrer_course' => 'en_course',
            'terminer_achats' => 'achats_termines',
            'partir_en_livraison' => 'en_livraison',
            'livrer' => 'livree',
        ] as $transition => $attendu) {
            $this->assertTransitionAcceptee(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, $transition, $attendu);
        }

        // Le statut doit avoir été écrit, pas seulement calculé en mémoire.
        $this->assertStatutEnBase(StatutCommandeMarche::LIVREE, $id);
    }

    // -----------------------------------------------------------------
    //  Transitions refusées
    // -----------------------------------------------------------------

    /**
     * Sauter une étape est refusé par la machine à états elle-même, et doit
     * se traduire par un conflit — la requête est bien formée, c'est l'état
     * du dossier qui s'y oppose.
     */
    public function testUnSautDEtapeEstRefuseParUnConflit(): void
    {
        $id = $this->commande('Riz 25 kg, huile 5 L, tomates')->getId();

        $reponse = $this->transition(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'livrer');

        $this->assertStatut(Response::HTTP_CONFLICT, $reponse);
        $this->assertStatutEnBase(StatutCommandeMarche::NOUVELLE, $id, 'Un refus ne doit rien écrire.');
    }

    public function testUneCommandeLivreeNAdmetPlusAucuneTransition(): void
    {
        $id = $this->commande('Matériel de chantier')->getId();

        foreach (['annuler', 'livrer', 'enregistrer_paiement'] as $transition) {
            $reponse = $this->transition(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, $transition);

            $this->assertStatut(
                Response::HTTP_CONFLICT,
                $reponse,
                sprintf('« %s » ne doit plus être possible après la livraison.', $transition),
            );
        }

        $this->assertStatutEnBase(StatutCommandeMarche::LIVREE, $id);
    }

    public function testUneCommandeAnnuleeEstDefinitivementClose(): void
    {
        $id = $this->commande('Commande abandonnée')->getId();

        $reponse = $this->transition(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'enregistrer_paiement');

        $this->assertStatut(Response::HTTP_CONFLICT, $reponse);
        $this->assertStatutEnBase(StatutCommandeMarche::ANNULEE, $id);
    }

    /**
     * L'annulation reste ouverte tant que la livraison n'a pas eu lieu.
     */
    public function testLAnnulationResteOuverteAvantLaLivraison(): void
    {
        $id = $this->commande('Provisions du mois')->getId();

        $this->assertTransitionAcceptee(JeuDeDonnees::EMAIL_SUPERVISEUR, $id, 'annuler', 'annulee');
    }

    // -----------------------------------------------------------------
    //  Habilitations portées par les guards
    // -----------------------------------------------------------------

    /**
     * Le collecteur voit la commande qu'il exécute — c'est bien pour cela
     * qu'il a MARCHE_VIEW — mais l'affectation ne lui appartient pas. Le
     * guard doit le bloquer, alors même que l'endpoint l'a laissé passer.
     */
    public function testUnCollecteurNePeutPasSAffecterUneCommande(): void
    {
        $id = $this->commande('Riz 25 kg, huile 5 L, tomates')->getId();

        $this->transition(JeuDeDonnees::EMAIL_COMPTABLE, $id, 'enregistrer_paiement');

        $reponse = $this->transition(JeuDeDonnees::EMAIL_COLLECTEUR, $id, 'affecter_collecteur');

        $this->assertStatut(Response::HTTP_CONFLICT, $reponse);
        $this->assertStringContainsString('Habilitation', (string) $reponse->getContent());
        $this->assertStatutEnBase(StatutCommandeMarche::PAYEE, $id);
    }

    /**
     * Un client suit sa commande mais ne la pilote pas : faire avancer un
     * dossier est un geste de l'agence.
     */
    public function testUnClientNePeutPasFaireAvancerSaPropreCommande(): void
    {
        $id = $this->commande('Riz 25 kg, huile 5 L, tomates')->getId();

        $reponse = $this->transition(JeuDeDonnees::EMAIL_CLIENT, $id, 'enregistrer_paiement');

        $this->assertStatut(Response::HTTP_FORBIDDEN, $reponse);
        $this->assertStatutEnBase(StatutCommandeMarche::NOUVELLE, $id);
    }

    public function testUneTransitionEstRefuseeSansJeton(): void
    {
        $id = $this->commande('Riz 25 kg, huile 5 L, tomates')->getId();

        $reponse = $this->requete('POST', $this->chemin($id, 'enregistrer_paiement'));

        $this->assertStatut(Response::HTTP_UNAUTHORIZED, $reponse);
    }

    // -----------------------------------------------------------------
    //  Actions ouvertes
    // -----------------------------------------------------------------

    /**
     * L'endpoint de statut ne doit annoncer que les transitions réellement
     * praticables *par le compte qui demande* : c'est ce qui permet à une
     * application de n'afficher que les boutons qui fonctionneront.
     */
    public function testLesTransitionsAnnonceesTiennentCompteDeLHabilitation(): void
    {
        $id = $this->commande('Riz 25 kg, huile 5 L, tomates')->getId();

        $vuParLeComptable = $this->donnees(
            $this->requeteEnTantQue(JeuDeDonnees::EMAIL_COMPTABLE, 'GET', '/api/marche/commandes/'.$id.'/statut')
        );

        $this->assertSame('nouvelle', $vuParLeComptable['statut'] ?? null);
        $this->assertFalse($vuParLeComptable['estFinal'] ?? null);
        $this->assertContains(
            'enregistrer_paiement',
            $vuParLeComptable['transitions'] ?? [],
            'La comptabilité encaisse : la transition doit lui être proposée.',
        );

        $vuParLeCollecteur = $this->donnees(
            $this->requeteEnTantQue(JeuDeDonnees::EMAIL_COLLECTEUR, 'GET', '/api/marche/commandes/'.$id.'/statut')
        );

        $this->assertNotContains(
            'enregistrer_paiement',
            $vuParLeCollecteur['transitions'] ?? [],
            'Le collecteur n\'encaisse pas : la transition ne doit pas lui être proposée.',
        );
    }

    // -----------------------------------------------------------------
    //  Aides
    // -----------------------------------------------------------------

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
            $this->donnees($reponse)['commande']['statut'] ?? null,
            sprintf('« %s » doit conduire au statut « %s ».', $transition, $statutAttendu),
        );
    }

    private function assertStatutEnBase(StatutCommandeMarche $attendu, int $id, string $message = ''): void
    {
        // La transition précédente s'est jouée dans une autre requête : il
        // faut relire, sinon on interrogerait une entité déjà en mémoire.
        $this->em()->clear();

        $commande = $this->em()->find(CommandeMarche::class, $id);

        self::assertNotNull($commande);
        self::assertSame($attendu, $commande->getStatut(), $message);
    }

    private function transition(string $email, int $id, string $transition): Response
    {
        return $this->requeteEnTantQue($email, 'POST', $this->chemin($id, $transition));
    }

    private function chemin(int $id, string $transition): string
    {
        return sprintf('/api/marche/commandes/%d/transitions/%s', $id, $transition);
    }

    private function commande(string $listeCourses): CommandeMarche
    {
        return $this->trouver(CommandeMarche::class, ['listeCourses' => $listeCourses]);
    }
}
