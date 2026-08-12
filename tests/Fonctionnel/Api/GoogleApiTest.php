<?php

namespace App\Tests\Fonctionnel\Api;

use App\DataFixtures\JeuDeDonnees;
use App\Entity\Client;
use App\Entity\User;
use App\Tests\Fonctionnel\CasApi;
use App\Tests\Security\Google\ForgeurDeJetons;
use Symfony\Component\HttpFoundation\Response;

/**
 * `POST /api/auth/google` — connexion et inscription de l'application mobile.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  CES TESTS TRAVERSENT LE VÉRIFICATEUR POUR DE BON
 *
 *  Aucun contournement : les jetons sont forgés avec la clé du dépôt, et le
 *  serveur les vérifie avec la même — signature, algorithme, émetteur,
 *  destinataire, fenêtre de validité, adresse vérifiée. Seule la *source* des
 *  clés publiques est substituée (bloc `when@test` de services.yaml), parce
 *  qu'aucun test ne sort sur le réseau.
 *
 *  Ce qui se joue ici est donc bien l'endpoint : les deux issues de
 *  l'inscription en un seul appel, la relecture de l'identité depuis le jeton
 *  plutôt que depuis le corps, et les statuts rendus.
 * ═════════════════════════════════════════════════════════════════════════
 */
final class GoogleApiTest extends CasApi
{
    private const SUB = '117000000000000000042';

    private const COMPLEMENT = [
        'telephone' => '+225 07 88 77 66 55',
        'lieuHabitation' => 'Cocody Angré, Abidjan',
    ];

    /**
     * Jeton frais : la fenêtre de validité est vérifiée pour de bon, un jeton
     * daté d'une heure fixe expirerait selon l'heure d'exécution de la suite.
     *
     * @param array<string, mixed> $revendications
     */
    private function jetonGoogle(array $revendications = [], ?string $destinataire = null): string
    {
        return ForgeurDeJetons::jeton(
            array_merge(['sub' => self::SUB, 'email' => 'nouvelle.cliente@gmail.com'], $revendications),
            emisLe: new \DateTimeImmutable('-1 minute'),
            destinataire: $destinataire,
        );
    }

    /**
     * @param array<string, mixed> $corps
     */
    private function appeler(array $corps): Response
    {
        return $this->requete('POST', '/api/auth/google', $corps);
    }

    // -----------------------------------------------------------------
    //  Inscription en deux appels
    // -----------------------------------------------------------------

    /**
     * Premier appel d'un compte Google inconnu : ce n'est pas un échec, c'est
     * la première moitié d'une inscription. L'application doit pouvoir le
     * distinguer d'un vrai refus, d'où le drapeau.
     */
    public function testUnCompteGoogleInconnuDemandeDeCompleterLeProfil(): void
    {
        $reponse = $this->appeler(['jeton' => $this->jetonGoogle()]);

        $this->assertStatut(Response::HTTP_UNPROCESSABLE_ENTITY, $reponse);

        $charge = $this->donnees($reponse);

        self::assertTrue($charge['completerLeProfil'] ?? false);
        self::assertSame('nouvelle.cliente@gmail.com', $charge['identite']['email']);
        self::assertSame('Awa', $charge['identite']['prenom']);

        // Les deux champs manquants sont nommés : l'application surligne.
        $champs = array_column($charge['details'] ?? [], 'champ');
        self::assertContains('telephone', $champs);
        self::assertContains('lieuHabitation', $champs);
    }

    public function testAucunCompteNEstCreeAuPremierAppel(): void
    {
        $avant = $this->em()->getRepository(User::class)->count([]);

        $this->appeler(['jeton' => $this->jetonGoogle()]);
        $this->em()->clear();

        self::assertSame($avant, $this->em()->getRepository(User::class)->count([]));
    }

    public function testLeSecondAppelCreeLeCompteEtDelivreLesJetons(): void
    {
        $reponse = $this->appeler(['jeton' => $this->jetonGoogle(), ...self::COMPLEMENT]);

        $this->assertStatut(Response::HTTP_CREATED, $reponse);

        $charge = $this->donnees($reponse);

        self::assertNotEmpty($charge['token']);
        self::assertNotEmpty($charge['refresh_token']);
        self::assertSame('nouvelle.cliente@gmail.com', $charge['utilisateur']['email']);
        self::assertSame('Cocody Angré, Abidjan', $charge['client']['lieuHabitation']);

        $this->em()->clear();

        $compte = $this->trouver(User::class, ['email' => 'nouvelle.cliente@gmail.com']);

        self::assertSame(self::SUB, $compte->getGoogleId());
        self::assertFalse($compte->aUnMotDePasse(), 'Un compte créé par Google n\'a pas de mot de passe.');
        self::assertSame([User::ROLE_CLIENT, User::ROLE_USER], $compte->getRoles());
        self::assertNotNull($this->trouver(Client::class, ['user' => $compte]));
    }

    /**
     * Le jeton délivré doit valoir pour la suite de l'API : sans cela,
     * l'inscription aboutirait sur une session inutilisable.
     */
    public function testLeJetonDelivreOuvreReellementLApi(): void
    {
        $charge = $this->donnees($this->appeler(['jeton' => $this->jetonGoogle(), ...self::COMPLEMENT]));

        $profil = $this->donnees($this->requete('GET', '/api/moi', jeton: $charge['token']));

        self::assertSame('nouvelle.cliente@gmail.com', $profil['utilisateur']['email']);
        self::assertSame(['client'], $profil['scopes'] ?? null);
    }

    /**
     * L'identité vient du jeton signé, jamais du corps. Un client qui
     * enverrait l'adresse d'autrui doit se la voir ignorer.
     */
    public function testLeCorpsDeLaRequeteNePeutPasRedefinirLIdentite(): void
    {
        $this->appeler([
            'jeton' => $this->jetonGoogle(),
            ...self::COMPLEMENT,
            'email' => 'adresse-de-quelqu-un-d-autre@exemple.ci',
            'prenom' => 'Usurpateur',
            'nom' => 'Usurpateur',
        ]);

        $this->em()->clear();

        self::assertNull(
            $this->em()->getRepository(User::class)->findOneBy(['email' => 'adresse-de-quelqu-un-d-autre@exemple.ci']),
        );
        self::assertSame(
            'Awa',
            $this->trouver(User::class, ['email' => 'nouvelle.cliente@gmail.com'])->getPrenom(),
        );
    }

    public function testLaRaisonSocialeEstReprisesurLaFiche(): void
    {
        $this->appeler([
            'jeton' => $this->jetonGoogle(),
            ...self::COMPLEMENT,
            'nomClient' => 'Établissements Kouassi & Fils',
        ]);

        $this->em()->clear();

        $compte = $this->trouver(User::class, ['email' => 'nouvelle.cliente@gmail.com']);

        self::assertSame(
            'Établissements Kouassi & Fils',
            $this->trouver(Client::class, ['user' => $compte])->getNom(),
        );
    }

    // -----------------------------------------------------------------
    //  Connexion
    // -----------------------------------------------------------------

    public function testUnCompteDejaRelieSeConnecteEnUnAppel(): void
    {
        $compte = $this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_CLIENT]);
        $compte->setGoogleId(self::SUB);
        $this->em()->flush();

        $reponse = $this->appeler(['jeton' => $this->jetonGoogle()]);

        $this->assertStatut(Response::HTTP_OK, $reponse);
        self::assertSame(JeuDeDonnees::EMAIL_CLIENT, $this->donnees($reponse)['utilisateur']['email']);
    }

    /**
     * Quelqu'un inscrit par mot de passe se présente pour la première fois par
     * Google : les deux comptes sont rattachés, pas dédoublés.
     */
    public function testUnCompteConnuParSonAdresseEstRattacheEtConnecte(): void
    {
        $reponse = $this->appeler(['jeton' => $this->jetonGoogle(['email' => JeuDeDonnees::EMAIL_CLIENT])]);

        $this->assertStatut(Response::HTTP_OK, $reponse);

        $this->em()->clear();

        self::assertSame(
            self::SUB,
            $this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_CLIENT])->getGoogleId(),
        );
    }

    // -----------------------------------------------------------------
    //  Les refus
    // -----------------------------------------------------------------

    /**
     * @return iterable<string, array{string}>
     */
    public static function jetonsRefuses(): iterable
    {
        yield 'absent' => [''];
        yield 'quelconque' => ['pas-un-jeton'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('jetonsRefuses')]
    public function testUnJetonIllisibleEstRefuse(string $jeton): void
    {
        $this->assertStatut(Response::HTTP_UNAUTHORIZED, $this->appeler(['jeton' => $jeton]));
    }

    /**
     * La confusion de destinataire, éprouvée à travers l'endpoint et pas
     * seulement en test unitaire : c'est par là qu'une autre application
     * entrerait.
     */
    public function testUnJetonDestineAUneAutreApplicationEstRefuse(): void
    {
        $reponse = $this->appeler([
            'jeton' => $this->jetonGoogle(destinataire: 'une-autre-application.apps.googleusercontent.com'),
            ...self::COMPLEMENT,
        ]);

        $this->assertStatut(Response::HTTP_UNAUTHORIZED, $reponse);

        $this->em()->clear();

        self::assertNull(
            $this->em()->getRepository(User::class)->findOneBy(['email' => 'nouvelle.cliente@gmail.com']),
            'Un jeton destiné ailleurs ne doit rien créer.',
        );
    }

    public function testUneAdresseNonVerifieeEstRefusee(): void
    {
        $reponse = $this->appeler([
            'jeton' => $this->jetonGoogle(['email_verified' => false]),
            ...self::COMPLEMENT,
        ]);

        $this->assertStatut(Response::HTTP_UNAUTHORIZED, $reponse);
    }

    public function testUnCompteDesactiveNObtientPasDeJeton(): void
    {
        $reponse = $this->appeler(['jeton' => $this->jetonGoogle(['email' => JeuDeDonnees::EMAIL_COMPTE_DESACTIVE])]);

        $this->assertStatut(Response::HTTP_UNAUTHORIZED, $reponse);
    }

    /**
     * Les identifiants sont bons, c'est l'état des données qui bloque : 409 et
     * non 401. Un 401 ferait proposer une reconnexion, qui échouerait pareil.
     */
    public function testUneAdresseDejaRelieeAilleursRendUnConflit(): void
    {
        $compte = $this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_CLIENT]);
        $compte->setGoogleId('un-autre-compte-google');
        $this->em()->flush();

        $reponse = $this->appeler(['jeton' => $this->jetonGoogle(['email' => JeuDeDonnees::EMAIL_CLIENT])]);

        $this->assertStatut(Response::HTTP_CONFLICT, $reponse);
    }

    /**
     * Un même compte Google ne doit pas ouvrir deux comptes applicatifs, même
     * si l'adresse a changé entre-temps.
     */
    public function testUnMemeCompteGoogleNOuvrePasDeuxComptes(): void
    {
        $this->appeler(['jeton' => $this->jetonGoogle(), ...self::COMPLEMENT]);

        $reponse = $this->appeler([
            'jeton' => $this->jetonGoogle(['email' => 'adresse-changee@gmail.com']),
            ...self::COMPLEMENT,
        ]);

        // Le « sub » est déjà connu : c'est une connexion, pas une seconde
        // inscription — et surtout pas un doublon.
        $this->assertStatut(Response::HTTP_OK, $reponse);

        $this->em()->clear();

        self::assertCount(
            1,
            $this->em()->getRepository(User::class)->findBy(['googleId' => self::SUB]),
        );
    }

    // -----------------------------------------------------------------
    //  L'endpoint reste public
    // -----------------------------------------------------------------

    /**
     * Il délivre les jetons : il ne peut pas en exiger un. Le pare-feu doit le
     * laisser passer sans authentification, comme l'inscription.
     */
    public function testLEndpointNExigePasDeJetonDApi(): void
    {
        $reponse = $this->appeler(['jeton' => $this->jetonGoogle()]);

        self::assertNotSame(
            Response::HTTP_UNAUTHORIZED,
            $reponse->getStatusCode(),
            'Un 401 ici signifierait que le pare-feu réclame un jeton d\'API pour en obtenir un.',
        );
    }
}
