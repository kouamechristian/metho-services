<?php

namespace App\Tests\Fonctionnel\Site;

use App\DataFixtures\JeuDeDonnees;
use App\Entity\Client;
use App\Entity\User;
use App\Exception\ConnexionGoogleException;
use App\Security\Google\IdentiteGoogle;
use App\Service\ConnexionGoogle;
use App\Service\InscriptionClient;
use App\Tests\Fonctionnel\CasApi;
use Symfony\Component\HttpFoundation\Response;

/**
 * Connexion et inscription par compte Google, de bout en bout.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  CE QUI EST ÉPROUVÉ ICI, ET CE QUI NE L'EST PAS
 *
 *  Google n'est jamais appelé : aucun test de cette suite ne sort sur le
 *  réseau. La vérification du jeton est éprouvée à part, sur des jetons
 *  forgés (tests/Security/Google/), et le dialogue OAuth également.
 *
 *  Restent les deux moitiés que ces tests-là ne couvrent pas :
 *
 *   • **le parcours HTTP** — les secrets à usage unique, le refus d'un retour
 *     sans `state`, l'expiration de l'inscription en attente ;
 *   • **la résolution** — ce qu'on fait d'une identité Google une fois
 *     vérifiée : reconnaître, rattacher, refuser, ou créer.
 *
 *  La résolution est appelée directement sur le service plutôt qu'à travers
 *  une requête : il faudrait sinon simuler Google pour atteindre chaque cas,
 *  et l'on éprouverait la simulation autant que la règle.
 * ═════════════════════════════════════════════════════════════════════════
 */
final class ConnexionGoogleTest extends CasApi
{
    private const SUB = '117000000000000000042';

    private function identite(
        ?string $sub = null,
        string $email = 'nouvelle.cliente@gmail.com',
        string $prenom = 'Awa',
        string $nom = 'Kouassi',
    ): IdentiteGoogle {
        return new IdentiteGoogle(sub: $sub ?? self::SUB, email: $email, prenom: $prenom, nom: $nom);
    }

    private function resolution(): ConnexionGoogle
    {
        /** @var ConnexionGoogle $service */
        $service = static::getContainer()->get(ConnexionGoogle::class);

        return $service;
    }

    // -----------------------------------------------------------------
    //  Les boutons
    // -----------------------------------------------------------------

    /**
     * @return iterable<string, array{string}>
     */
    public static function pagesQuiProposentGoogle(): iterable
    {
        yield 'connexion' => ['/connexion'];
        yield 'inscription' => ['/inscription'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pagesQuiProposentGoogle')]
    public function testLeBoutonGoogleEstProposeQuandLaFonctionnaliteEstConfiguree(string $chemin): void
    {
        $page = $this->client->request('GET', $chemin);

        self::assertGreaterThan(
            0,
            $page->filter('a[href="/connexion/google"]')->count(),
            sprintf('La page %s doit proposer la connexion par Google.', $chemin),
        );
    }

    // -----------------------------------------------------------------
    //  L'aller
    // -----------------------------------------------------------------

    public function testLeDepartEnvoieChezGoogleAvecSesDeuxSecrets(): void
    {
        $this->client->request('GET', '/connexion/google');

        $reponse = $this->client->getResponse();

        self::assertTrue($reponse->isRedirection(), 'Le départ doit rediriger vers Google.');

        $url = (string) $reponse->headers->get('Location');
        self::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $url);

        parse_str((string) parse_url($url, \PHP_URL_QUERY), $parametres);

        self::assertSame('client-de-test.apps.googleusercontent.com', $parametres['client_id']);
        self::assertSame('S256', $parametres['code_challenge_method']);
        self::assertNotEmpty($parametres['state']);

        // Le « state » est mémorisé : c'est lui qu'on exigera au retour.
        self::assertSame(
            $parametres['state'],
            $this->client->getRequest()->getSession()->get('google.etat'),
        );
    }

    public function testUnVisiteurDejaConnecteNEstPasEnvoyeChezGoogle(): void
    {
        $this->client->loginUser($this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_CLIENT]));

        $this->client->request('GET', '/connexion/google');

        $this->assertResponseRedirects('/espace-client');
    }

    // -----------------------------------------------------------------
    //  Le retour
    // -----------------------------------------------------------------

    /**
     * Sans le contrôle du `state`, n'importe qui pourrait envoyer un visiteur
     * sur cette URL avec *son* code d'autorisation et le connecter à son insu
     * sous un autre compte.
     */
    public function testUnRetourSansEtatEstRefuse(): void
    {
        $this->client->request('GET', '/connexion/google/retour?code=un-code&state=invente');

        $this->assertResponseRedirects('/connexion');
    }

    public function testUnRetourDontLEtatNeCorrespondPasEstRefuse(): void
    {
        // On passe d'abord par le départ, qui dépose le vrai « state ».
        $this->client->request('GET', '/connexion/google');
        $this->client->request('GET', '/connexion/google/retour?code=un-code&state=celui-d-un-autre');

        $this->assertResponseRedirects('/connexion');
    }

    /**
     * Les deux secrets ne servent qu'une fois : un « state » resté en session
     * autoriserait un second passage.
     */
    public function testLesSecretsSontConsommesDesLePremierRetour(): void
    {
        $this->client->request('GET', '/connexion/google');
        $etat = (string) $this->client->getRequest()->getSession()->get('google.etat');

        $this->client->request('GET', '/connexion/google/retour?state='.$etat);

        self::assertNull(
            $this->client->getRequest()->getSession()->get('google.etat'),
            'Le « state » doit être retiré de la session dès le premier retour.',
        );
    }

    public function testUnVisiteurQuiRefuseLAutorisationRevientSurLaConnexion(): void
    {
        $this->client->request('GET', '/connexion/google');
        $this->client->request('GET', '/connexion/google/retour?error=access_denied');

        $this->assertResponseRedirects('/connexion');
    }

    // -----------------------------------------------------------------
    //  La complétion
    // -----------------------------------------------------------------

    public function testLaCompletionSansInscriptionEnAttenteRenvoieALInscription(): void
    {
        $this->client->request('GET', '/inscription/google');

        $this->assertResponseRedirects('/inscription');
    }

    // -----------------------------------------------------------------
    //  La résolution : reconnaître
    // -----------------------------------------------------------------

    public function testUnCompteDejaRelieEstReconnu(): void
    {
        $compte = $this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_CLIENT]);
        $compte->setGoogleId(self::SUB);
        $this->em()->flush();

        $trouve = $this->resolution()->compteExistantPour(
            $this->identite(email: 'adresse-qui-a-change@gmail.com'),
        );

        self::assertNotNull($trouve);
        self::assertSame(
            JeuDeDonnees::EMAIL_CLIENT,
            $trouve->getEmail(),
            'C\'est le « sub » qui identifie, pas l\'adresse : elle a pu changer chez Google.',
        );
    }

    /**
     * Quelqu'un qui s'était inscrit par mot de passe se présente pour la
     * première fois par Google. Lui ouvrir un second compte lui cacherait ses
     * dossiers : les deux sont rattachés.
     */
    public function testUnCompteConnuParSonAdresseEstRattache(): void
    {
        $trouve = $this->resolution()->compteExistantPour(
            $this->identite(email: JeuDeDonnees::EMAIL_CLIENT),
        );

        self::assertNotNull($trouve);
        self::assertSame(self::SUB, $trouve->getGoogleId());

        $this->em()->clear();

        self::assertSame(
            self::SUB,
            $this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_CLIENT])->getGoogleId(),
            'Le rattachement doit être enregistré, pas seulement porté par l\'instance.',
        );
    }

    /**
     * Le rattachement n'est licite que parce que Google a confirmé l'adresse.
     * Si elle est déjà reliée à un **autre** compte Google, écraser le lien
     * donnerait le compte et tous ses dossiers au nouveau titulaire de
     * l'adresse.
     */
    public function testUneAdresseDejaRelieeAUnAutreCompteGoogleEstRefusee(): void
    {
        $compte = $this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_CLIENT]);
        $compte->setGoogleId('un-autre-compte-google');
        $this->em()->flush();

        $this->expectException(ConnexionGoogleException::class);

        $this->resolution()->compteExistantPour($this->identite(email: JeuDeDonnees::EMAIL_CLIENT));
    }

    /**
     * Google ne doit pas rouvrir une porte que l'agence a fermée.
     */
    public function testUnCompteDesactiveNeSeConnectePasParGoogle(): void
    {
        $this->expectException(ConnexionGoogleException::class);

        $this->resolution()->compteExistantPour(
            $this->identite(email: JeuDeDonnees::EMAIL_COMPTE_DESACTIVE),
        );
    }

    /**
     * Et il ne doit pas non plus s'y rattacher : le refus doit tomber avant
     * l'écriture, pas au moment de la connexion.
     */
    public function testUnCompteDesactiveNEstPasRattacheAvantDEtreRefuse(): void
    {
        try {
            $this->resolution()->compteExistantPour(
                $this->identite(email: JeuDeDonnees::EMAIL_COMPTE_DESACTIVE),
            );
        } catch (ConnexionGoogleException) {
            // Attendu.
        }

        $this->em()->clear();

        self::assertNull(
            $this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_COMPTE_DESACTIVE])->getGoogleId(),
            'Un compte fermé ne doit pas se retrouver relié à un compte Google.',
        );
    }

    public function testUneIdentiteInconnueNOuvreAucunCompte(): void
    {
        self::assertNull(
            $this->resolution()->compteExistantPour($this->identite()),
            'Une identité inconnue doit conduire à l\'inscription, pas à une création implicite.',
        );
    }

    // -----------------------------------------------------------------
    //  La création
    // -----------------------------------------------------------------

    private function inscription(): InscriptionClient
    {
        /** @var InscriptionClient $service */
        $service = static::getContainer()->get(InscriptionClient::class);

        return $service;
    }

    public function testUneInscriptionParGoogleCreeLeCompteEtSaFicheSansMotDePasse(): void
    {
        $client = $this->inscription()->inscrireParGoogle($this->identite(), [
            'telephone' => '+225 07 88 77 66 55',
            'lieuHabitation' => 'Cocody Angré, Abidjan',
        ]);

        $this->em()->clear();

        $compte = $this->trouver(User::class, ['email' => 'nouvelle.cliente@gmail.com']);
        $fiche = $this->trouver(Client::class, ['user' => $compte]);

        self::assertSame(self::SUB, $compte->getGoogleId());
        self::assertFalse(
            $compte->aUnMotDePasse(),
            'Un compte créé par Google n\'a pas de mot de passe : il n\'y en a aucun à choisir.',
        );
        self::assertSame([User::ROLE_CLIENT, User::ROLE_USER], $compte->getRoles());
        self::assertSame('Awa Kouassi', $fiche->getNom());
        self::assertCount(1, $fiche->getTelephones());
        self::assertNotNull($client->getId());
    }

    /**
     * Un compte sans mot de passe ne doit pas devenir un compte auquel on
     * entre sans mot de passe.
     */
    public function testUnCompteGoogleNeSeConnectePasAvecUnMotDePasseVide(): void
    {
        $this->inscription()->inscrireParGoogle($this->identite(), [
            'telephone' => '+225 07 88 77 66 55',
            'lieuHabitation' => 'Cocody Angré, Abidjan',
        ]);

        $this->client->request('GET', '/connexion');
        $formulaire = $this->client->getCrawler()->filter('form')->form();
        $formulaire['email'] = 'nouvelle.cliente@gmail.com';
        $formulaire['password'] = '';
        $this->client->submit($formulaire);

        $this->client->followRedirect();

        self::assertNull(
            static::getContainer()->get('security.token_storage')->getToken(),
            'Aucune session ne doit s\'ouvrir sur un compte sans mot de passe.',
        );
    }

    /**
     * L'identité vient de Google, pas du formulaire : ce que le navigateur
     * enverrait sous « email », « nom » ou « prenom » doit être ignoré.
     */
    public function testLeFormulaireNePeutPasRedefinirLIdentiteGoogle(): void
    {
        $this->inscription()->inscrireParGoogle($this->identite(), [
            'telephone' => '+225 07 88 77 66 55',
            'lieuHabitation' => 'Cocody Angré, Abidjan',
            'email' => 'adresse-de-quelqu-un-d-autre@exemple.ci',
            'prenom' => 'Usurpateur',
            'nom' => 'Usurpateur',
        ]);

        $this->em()->clear();

        self::assertNull(
            $this->em()->getRepository(User::class)->findOneBy(['email' => 'adresse-de-quelqu-un-d-autre@exemple.ci']),
            'L\'adresse transmise par le formulaire ne doit jamais l\'emporter sur celle que Google a signée.',
        );

        $compte = $this->trouver(User::class, ['email' => 'nouvelle.cliente@gmail.com']);
        self::assertSame('Awa', $compte->getPrenom());
    }

    public function testUnMemeCompteGoogleNOuvrePasDeuxComptes(): void
    {
        $complement = [
            'telephone' => '+225 07 88 77 66 55',
            'lieuHabitation' => 'Cocody Angré, Abidjan',
        ];

        $this->inscription()->inscrireParGoogle($this->identite(), $complement);

        $this->expectException(\App\Exception\InscriptionRefuseeException::class);

        $this->inscription()->inscrireParGoogle(
            $this->identite(email: 'une-autre-adresse@gmail.com'),
            $complement,
        );
    }

    // -----------------------------------------------------------------
    //  La déconnexion reste possible
    // -----------------------------------------------------------------

    public function testUnCompteCreeParGoogleSeDeconnecte(): void
    {
        $client = $this->inscription()->inscrireParGoogle($this->identite(), [
            'telephone' => '+225 07 88 77 66 55',
            'lieuHabitation' => 'Cocody Angré, Abidjan',
        ]);

        $this->client->loginUser($client->getUser());
        $this->client->request('GET', '/espace-client');
        $this->assertStatut(Response::HTTP_OK, $this->client->getResponse());

        $this->client->request('GET', '/deconnexion');

        $this->assertResponseRedirects('/connexion');
    }
}
