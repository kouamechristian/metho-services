<?php

namespace App\Security\Google;

use App\Exception\ConnexionGoogleException;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\LooseValidAt;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\RequiredConstraintsViolated;
use Lcobucci\JWT\Validation\Validator;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Vérifie un jeton d'identité Google et en tire une identité exploitable.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  C'EST ICI QUE TOUT SE JOUE
 *
 *  Un jeton d'identité est un JWT que **n'importe qui peut fabriquer**. Ce
 *  qui distingue celui de Google, c'est sa signature et rien d'autre. Cinq
 *  contrôles sont donc obligatoires, et aucun n'est facultatif :
 *
 *   1. **La signature** — RS256, avec la clé publique que Google publie sous
 *      l'identifiant (`kid`) annoncé par le jeton. L'algorithme est imposé :
 *      accepter celui que déclare le jeton laisserait passer `none`, ou une
 *      signature HMAC calculée avec la clé publique, qui est publique.
 *   2. **L'émetteur** (`iss`) — Google, et personne d'autre.
 *   3. **Le destinataire** (`aud`) — l'un de *nos* identifiants clients, et
 *      d'aucun autre. Sans ce contrôle, un jeton parfaitement valide obtenu
 *      par une autre application ouvrirait une session ici : c'est la
 *      confusion de destinataire, la faute classique de ce mécanisme.
 *   4. **La fenêtre de validité** (`iat`, `exp`), avec une minute de marge
 *      pour les horloges qui divergent.
 *   5. **L'adresse vérifiée** (`email_verified`) — sans quoi il suffirait de
 *      déclarer chez Google l'adresse de quelqu'un d'autre pour reprendre son
 *      compte ici, puisque c'est l'adresse qui sert au rattachement.
 *
 *  Les cinq sont éprouvés un par un par
 *  tests/Securite/VerificateurJetonGoogleTest.php, chacun avec un jeton forgé
 *  pour le mettre en défaut.
 * ═════════════════════════════════════════════════════════════════════════
 *
 * Le service ne connaît ni HTTP, ni session, ni base : il prend une chaîne et
 * rend une App\Security\Google\IdentiteGoogle, ou refuse. C'est ce qui permet
 * de le partager entre le site (flux d'autorisation) et, le jour venu,
 * l'application mobile (jeton obtenu par le SDK Google).
 */
final class VerificateurJetonGoogle
{
    /**
     * Les deux formes sous lesquelles Google se présente. Les deux sont
     * légitimes et documentées ; refuser la seconde casserait au premier
     * changement de son côté.
     */
    private const EMETTEURS = ['https://accounts.google.com', 'accounts.google.com'];

    /**
     * Marge accordée aux horloges. Un serveur en avance de quelques secondes
     * sur Google rejetterait sinon des jetons parfaitement valides.
     */
    private const MARGE_HORLOGE = 'PT60S';

    public function __construct(
        private readonly ClesDeSignatureGoogle $cles,
        private readonly ConfigurationGoogle $configuration,
        private readonly ClockInterface $horloge,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @throws ConnexionGoogleException si l'un des contrôles échoue
     */
    public function verifier(string $jeton): IdentiteGoogle
    {
        $analyse = $this->analyser($jeton);
        $this->exigerUneSignatureEtUnDestinataire($analyse);

        $revendications = $analyse->claims();

        $sub = trim((string) $revendications->get('sub', ''));
        $email = mb_strtolower(trim((string) $revendications->get('email', '')));

        if ('' === $sub || '' === $email) {
            throw new ConnexionGoogleException('Le jeton Google ne porte ni identifiant ni adresse e-mail.');
        }

        if (!self::adresseVerifiee($revendications->get('email_verified'))) {
            throw new ConnexionGoogleException(
                sprintf('Adresse Google non vérifiée : %s.', $email),
                'Votre adresse Google n\'est pas vérifiée. Validez-la chez Google, puis réessayez.',
            );
        }

        [$prenom, $nom] = self::nommer($revendications->get('given_name'), $revendications->get('family_name'), $revendications->get('name'), $email);

        return new IdentiteGoogle(sub: $sub, email: $email, prenom: $prenom, nom: $nom);
    }

    private function analyser(string $jeton): UnencryptedToken
    {
        if ('' === trim($jeton)) {
            throw new ConnexionGoogleException('Aucun jeton d\'identité transmis.');
        }

        try {
            $analyse = (new Parser(new JoseEncoder()))->parse($jeton);
        } catch (\Throwable $illisible) {
            throw new ConnexionGoogleException(
                'Jeton Google illisible : '.$illisible->getMessage(),
                precedente: $illisible,
            );
        }

        if (!$analyse instanceof UnencryptedToken) {
            throw new ConnexionGoogleException('Le jeton Google n\'est pas un JWT signé lisible.');
        }

        return $analyse;
    }

    private function exigerUneSignatureEtUnDestinataire(UnencryptedToken $jeton): void
    {
        if (!$this->configuration->estConfiguree()) {
            throw new ConnexionGoogleException(
                'La connexion par Google n\'est pas configurée : identifiant ou secret client manquant.',
            );
        }

        $identifiantCle = (string) $jeton->headers()->get('kid', '');
        $pem = '' !== $identifiantCle ? $this->cles->clePublique($identifiantCle) : null;

        if (null === $pem) {
            throw new ConnexionGoogleException(sprintf(
                'Aucune clé publique Google ne correspond à l\'identifiant « %s ».',
                $identifiantCle,
            ));
        }

        try {
            (new Validator())->assert(
                $jeton,
                // L'algorithme est imposé par le signataire fourni, jamais lu
                // dans le jeton : c'est ce qui ferme la substitution d'algorithme.
                new SignedWith(new Sha256(), InMemory::plainText($pem)),
                new IssuedBy(...self::EMETTEURS),
                new LooseValidAt($this->horloge, new \DateInterval(self::MARGE_HORLOGE)),
            );
        } catch (RequiredConstraintsViolated $refus) {
            // Le détail part au journal, pas à l'écran : indiquer *lequel* des
            // contrôles a échoué renseignerait qui essaie d'en forger un.
            $this->logger->warning('Jeton Google rejeté : {motifs}', [
                'motifs' => implode(' | ', array_map(
                    static fn (object $violation): string => (string) $violation,
                    $refus->violations(),
                )),
            ]);

            throw new ConnexionGoogleException('Jeton Google refusé par les contrôles de validité.', precedente: $refus);
        }

        $this->exigerUnDestinataireAdmis($jeton);
    }

    /**
     * Le jeton nous est-il destiné ?
     *
     * ─────────────────────────────────────────────────────────────────────
     *  LE CONTRÔLE QU'ON OUBLIE, ET CE QU'IL COÛTE DE L'OUBLIER
     *
     *  Un jeton signé par Google, non expiré, portant une adresse vérifiée,
     *  peut avoir été délivré à **une autre application**. N'importe qui
     *  disposant d'un projet Google pourrait alors récupérer les jetons de ses
     *  propres utilisateurs et ouvrir une session ici en leur nom.
     *
     *  Le contrôle est écrit à la main plutôt que confié à PermittedFor : ce
     *  dernier n'admet qu'une valeur, et les contraintes de la bibliothèque se
     *  combinent en « et », jamais en « ou ». Il en faut plusieurs — l'iOS et
     *  le web n'émettent pas pour le même destinataire.
     * ─────────────────────────────────────────────────────────────────────
     */
    private function exigerUnDestinataireAdmis(UnencryptedToken $jeton): void
    {
        foreach ($this->configuration->audiencesAdmises() as $audience) {
            if ($jeton->isPermittedFor($audience)) {
                return;
            }
        }

        $this->logger->warning('Jeton Google rejeté : destinataire {aud} inattendu.', [
            'aud' => implode(', ', (array) $jeton->claims()->get('aud', [])),
        ]);

        throw new ConnexionGoogleException('Le jeton Google est destiné à une autre application.');
    }

    /**
     * Google envoie un booléen ; certains intermédiaires le sérialisent en
     * chaîne. Tout le reste — absent, faux, « 0 » — vaut « non vérifiée ».
     */
    private static function adresseVerifiee(mixed $valeur): bool
    {
        return true === $valeur || 'true' === $valeur || '1' === $valeur || 1 === $valeur;
    }

    /**
     * Prénom et nom, avec deux replis.
     *
     * Google ne garantit ni `given_name` ni `family_name` : un compte peut
     * n'avoir qu'un nom d'affichage, et certains n'ont rien du tout. Les
     * champs correspondants du compte applicatif sont obligatoires — mieux
     * vaut retomber sur la partie locale de l'adresse que refuser une
     * inscription pour un état civil incomplet.
     *
     * @return array{string, string}
     */
    private static function nommer(mixed $prenom, mixed $nom, mixed $complet, string $email): array
    {
        $prenom = trim((string) ($prenom ?? ''));
        $nom = trim((string) ($nom ?? ''));

        if ('' !== $prenom && '' !== $nom) {
            return [self::borner($prenom), self::borner($nom)];
        }

        $affichage = trim((string) ($complet ?? ''));

        if ('' === $affichage) {
            $affichage = trim((string) strstr($email, '@', before_needle: true));
        }

        if ('' === $prenom && '' === $nom) {
            $morceaux = preg_split('/\s+/', $affichage, 2) ?: [];
            $prenom = $morceaux[0] ?? $affichage;
            $nom = $morceaux[1] ?? $prenom;
        }

        // Un seul des deux manquait : l'autre tient lieu des deux, plutôt
        // qu'un champ vide que la validation refuserait.
        $prenom = '' !== $prenom ? $prenom : $nom;
        $nom = '' !== $nom ? $nom : $prenom;

        return [self::borner($prenom), self::borner($nom)];
    }

    /**
     * Les colonnes `nom` et `prenom` acceptent 100 caractères ; Google n'a
     * pas la même limite. On tronque plutôt que de laisser la base refuser.
     */
    private static function borner(string $valeur): string
    {
        return mb_substr($valeur, 0, 100);
    }
}
