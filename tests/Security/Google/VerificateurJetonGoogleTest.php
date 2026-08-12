<?php

namespace App\Tests\Security\Google;

use App\Exception\ConnexionGoogleException;
use App\Security\Google\ClesDeSignatureGoogle;
use App\Security\Google\ConfigurationGoogle;
use App\Security\Google\VerificateurJetonGoogle;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * Les cinq contrôles du vérificateur, chacun mis en défaut.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  CE QUE CES TESTS GARDENT
 *
 *  Un jeton d'identité est un JWT que n'importe qui peut fabriquer : c'est sa
 *  signature, et elle seule, qui fait la différence. Un vérificateur qui
 *  laisserait passer un seul des cas ci-dessous ouvrirait l'application à
 *  quiconque sait forger un JWT — c'est-à-dire à tout le monde.
 *
 *  Chaque test correspond donc à une porte, et chacune est poussée :
 *
 *   • signature d'un autre que Google        → refusé
 *   • algorithme substitué (HS256)           → refusé
 *   • clé inconnue                           → refusé
 *   • émetteur qui n'est pas Google          → refusé
 *   • destinataire qui n'est pas nous        → refusé  ← la faute classique
 *   • jeton expiré / pas encore valide       → refusé
 *   • adresse non vérifiée chez Google       → refusé
 *
 *  Le cas passant est vérifié aussi, sans quoi tout refuser suffirait à
 *  rendre la suite verte.
 * ═════════════════════════════════════════════════════════════════════════
 */
final class VerificateurJetonGoogleTest extends TestCase
{
    /**
     * L'instant de référence : les jetons forgés sont émis à 12 h et valent
     * une heure.
     */
    private const MAINTENANT = '2026-08-10 12:30:00';

    /**
     * @param list<string> $audiencesSupplementaires
     */
    private function verificateur(
        ?string $maintenant = null,
        ?ClesDeSignatureGoogle $cles = null,
        ?string $client = null,
        array $audiencesSupplementaires = [],
    ): VerificateurJetonGoogle {
        return new VerificateurJetonGoogle(
            $cles ?? ForgeurDeJetons::clesDeSignature(),
            new ConfigurationGoogle(
                identifiantClient: $client ?? ForgeurDeJetons::CLIENT,
                secretClient: 'secret-de-test',
                audiencesSupplementaires: $audiencesSupplementaires,
            ),
            new MockClock(new \DateTimeImmutable($maintenant ?? self::MAINTENANT)),
            new NullLogger(),
        );
    }

    // -----------------------------------------------------------------
    //  Le cas passant
    // -----------------------------------------------------------------

    public function testUnJetonConformeEstAccepte(): void
    {
        $identite = $this->verificateur()->verifier(ForgeurDeJetons::jeton());

        self::assertSame('117000000000000000042', $identite->sub);
        self::assertSame('awa.kouassi@gmail.com', $identite->email);
        self::assertSame('Awa', $identite->prenom);
        self::assertSame('Kouassi', $identite->nom);
    }

    /**
     * Google se présente sous deux formes, les deux documentées. Refuser la
     * seconde casserait au premier changement de son côté.
     */
    public function testLesDeuxFormesDeLEmetteurGoogleSontAdmises(): void
    {
        $identite = $this->verificateur()->verifier(
            ForgeurDeJetons::jeton(emetteur: 'accounts.google.com'),
        );

        self::assertSame('awa.kouassi@gmail.com', $identite->email);
    }

    /**
     * L'adresse sert de clé de rattachement : elle doit être comparable, donc
     * normalisée.
     */
    public function testLAdresseEstRamenéeEnMinuscules(): void
    {
        $identite = $this->verificateur()->verifier(
            ForgeurDeJetons::jeton(['email' => '  Awa.Kouassi@Gmail.COM ']),
        );

        self::assertSame('awa.kouassi@gmail.com', $identite->email);
    }

    // -----------------------------------------------------------------
    //  La signature
    // -----------------------------------------------------------------

    public function testUnJetonSigneParUnAutreEstRefuse(): void
    {
        // Une seconde paire de clés : la signature est valide, mais ce n'est
        // pas celle de « Google ».
        $intrus = file_get_contents(__DIR__.'/cle-intruse.priv.pem');

        $this->expectException(ConnexionGoogleException::class);

        $this->verificateur()->verifier(ForgeurDeJetons::jeton(cle: (string) $intrus));
    }

    /**
     * La substitution d'algorithme : le jeton annonce HS256 et se signe avec
     * la clé **publique**, que tout le monde peut lire. Un vérificateur qui
     * suivrait l'algorithme annoncé par le jeton l'accepterait.
     */
    public function testUnJetonDontLAlgorithmeEstSubstitueEstRefuse(): void
    {
        $this->expectException(ConnexionGoogleException::class);

        $this->verificateur()->verifier(ForgeurDeJetons::jetonHmac());
    }

    public function testUnJetonSigneParUneCleInconnueEstRefuse(): void
    {
        $this->expectException(ConnexionGoogleException::class);

        $this->verificateur()->verifier(ForgeurDeJetons::jeton(identifiantCle: 'cle-que-google-ne-publie-pas'));
    }

    public function testUnJetonSansIdentifiantDeCleEstRefuse(): void
    {
        $this->expectException(ConnexionGoogleException::class);

        $this->verificateur()->verifier(ForgeurDeJetons::jeton(identifiantCle: ''));
    }

    // -----------------------------------------------------------------
    //  L'émetteur et le destinataire
    // -----------------------------------------------------------------

    public function testUnJetonEmisParUnAutreQueGoogleEstRefuse(): void
    {
        $this->expectException(ConnexionGoogleException::class);

        $this->verificateur()->verifier(ForgeurDeJetons::jeton(emetteur: 'https://accounts.google.com.exemple.test'));
    }

    /**
     * La confusion de destinataire, la faute classique de ce mécanisme : un
     * jeton parfaitement valide, signé par Google, mais obtenu par une **autre
     * application**. Sans le contrôle de `aud`, n'importe quel développeur
     * disposant d'un projet Google pourrait ouvrir une session ici avec les
     * jetons de ses propres utilisateurs.
     */
    public function testUnJetonDestineAUneAutreApplicationEstRefuse(): void
    {
        $this->expectException(ConnexionGoogleException::class);

        $this->verificateur()->verifier(
            ForgeurDeJetons::jeton(destinataire: 'une-autre-application.apps.googleusercontent.com'),
        );
    }

    /**
     * Le SDK Google d'iOS émet des jetons destinés à l'identifiant client
     * **iOS**, quand Android émet pour l'identifiant web. Il faut donc
     * plusieurs destinataires admis — sans quoi l'un des deux serait refusé.
     */
    public function testUnDestinataireSupplementaireDeclareEstAdmis(): void
    {
        $identite = $this
            ->verificateur(audiencesSupplementaires: ['ios-de-test.apps.googleusercontent.com'])
            ->verifier(ForgeurDeJetons::jeton(destinataire: 'ios-de-test.apps.googleusercontent.com'))
        ;

        self::assertSame('awa.kouassi@gmail.com', $identite->email);
    }

    /**
     * Le pendant : la liste reste **fermée**. Elle énumère nos identifiants,
     * elle ne relâche pas le contrôle.
     */
    public function testUnDestinataireNonDeclareResteRefuseMemeAvecUneListe(): void
    {
        $this->expectException(ConnexionGoogleException::class);

        $this
            ->verificateur(audiencesSupplementaires: ['ios-de-test.apps.googleusercontent.com'])
            ->verifier(ForgeurDeJetons::jeton(destinataire: 'application-tierce.apps.googleusercontent.com'))
        ;
    }

    // -----------------------------------------------------------------
    //  La fenêtre de validité
    // -----------------------------------------------------------------

    public function testUnJetonExpireEstRefuse(): void
    {
        $this->expectException(ConnexionGoogleException::class);

        // Le jeton vaut jusqu'à 13 h ; on se place le lendemain.
        $this->verificateur(maintenant: '2026-08-11 12:00:00')->verifier(ForgeurDeJetons::jeton());
    }

    public function testUnJetonEmisDansLeFuturEstRefuse(): void
    {
        $this->expectException(ConnexionGoogleException::class);

        $this->verificateur(maintenant: '2026-08-10 08:00:00')->verifier(ForgeurDeJetons::jeton());
    }

    /**
     * Une horloge en avance de quelques secondes sur Google ne doit pas
     * rejeter des jetons parfaitement valides : la marge existe pour ça.
     */
    public function testUneMinuteDeDecalageDHorlogeEstToleree(): void
    {
        // Le jeton est émis à 12 h ; le serveur croit qu'il est 11 h 59 min 30.
        $identite = $this->verificateur(maintenant: '2026-08-10 11:59:30')->verifier(ForgeurDeJetons::jeton());

        self::assertSame('awa.kouassi@gmail.com', $identite->email);
    }

    // -----------------------------------------------------------------
    //  L'adresse vérifiée
    // -----------------------------------------------------------------

    /**
     * Sans ce contrôle, il suffirait de déclarer chez Google l'adresse de
     * quelqu'un d'autre pour reprendre son compte ici — c'est l'adresse qui
     * sert au rattachement (voir App\Service\ConnexionGoogle).
     *
     * @return iterable<string, array{mixed}>
     */
    public static function adressesNonVerifiees(): iterable
    {
        yield 'faux' => [false];
        yield 'chaîne « false »' => ['false'];
        yield 'absente' => [null];
        yield 'zéro' => [0];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('adressesNonVerifiees')]
    public function testUneAdresseNonVerifieeEstRefusee(mixed $valeur): void
    {
        $this->expectException(ConnexionGoogleException::class);

        $this->verificateur()->verifier(ForgeurDeJetons::jeton(['email_verified' => $valeur]));
    }

    /**
     * Le refus doit dire quoi faire : c'est le seul cas où le visiteur peut
     * agir, et le message générique ne l'y aiderait pas.
     */
    public function testLeRefusDUneAdresseNonVerifieeIndiqueQuoiFaire(): void
    {
        try {
            $this->verificateur()->verifier(ForgeurDeJetons::jeton(['email_verified' => false]));
            self::fail('Une adresse non vérifiée doit être refusée.');
        } catch (ConnexionGoogleException $refus) {
            self::assertStringContainsString('vérifiée', $refus->motifPublic());
        }
    }

    // -----------------------------------------------------------------
    //  Les jetons qui ne sont pas des jetons
    // -----------------------------------------------------------------

    /**
     * @return iterable<string, array{string}>
     */
    public static function jetonsIllisibles(): iterable
    {
        yield 'vide' => [''];
        yield 'espaces' => ['   '];
        yield 'texte quelconque' => ['ceci-n-est-pas-un-jeton'];
        yield 'deux segments' => ['eyJhbGciOiJSUzI1NiJ9.eyJzdWIiOiIxIn0'];
        yield 'base64 invalide' => ['@@@.@@@.@@@'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('jetonsIllisibles')]
    public function testUnJetonIllisibleEstRefuse(string $jeton): void
    {
        $this->expectException(ConnexionGoogleException::class);

        $this->verificateur()->verifier($jeton);
    }

    /**
     * Une installation sans identifiants Google ne doit accepter aucun jeton,
     * fût-il valide : sans `client_id`, le contrôle du destinataire n'aurait
     * plus rien à comparer.
     */
    public function testSansConfigurationAucunJetonNEstAccepte(): void
    {
        $verificateur = new VerificateurJetonGoogle(
            ForgeurDeJetons::clesDeSignature(),
            new ConfigurationGoogle(),
            new MockClock(new \DateTimeImmutable(self::MAINTENANT)),
            new NullLogger(),
        );

        $this->expectException(ConnexionGoogleException::class);

        $verificateur->verifier(ForgeurDeJetons::jeton());
    }

    // -----------------------------------------------------------------
    //  L'état civil incomplet
    // -----------------------------------------------------------------

    /**
     * Google ne garantit ni `given_name` ni `family_name` ; les colonnes
     * correspondantes, elles, sont obligatoires. Mieux vaut retomber sur le
     * nom d'affichage que refuser une inscription pour un état civil
     * incomplet.
     */
    public function testUnCompteSansPrenomNiNomRetombeSurLeNomDAffichage(): void
    {
        $identite = $this->verificateur()->verifier(ForgeurDeJetons::jeton([
            'given_name' => null,
            'family_name' => null,
            'name' => 'Awa Kouassi',
        ]));

        self::assertSame('Awa', $identite->prenom);
        self::assertSame('Kouassi', $identite->nom);
    }

    public function testUnCompteSansAucunNomRetombeSurLAdresse(): void
    {
        $identite = $this->verificateur()->verifier(ForgeurDeJetons::jeton([
            'given_name' => null,
            'family_name' => null,
            'name' => null,
            'email' => 'awa.kouassi@gmail.com',
        ]));

        self::assertSame('awa.kouassi', $identite->prenom);
        self::assertNotSame('', $identite->nom, 'Le nom ne peut pas être vide : la validation le refuserait.');
    }
}
