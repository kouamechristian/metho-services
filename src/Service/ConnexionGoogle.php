<?php

namespace App\Service;

use App\Entity\User;
use App\Exception\ConnexionGoogleException;
use App\Repository\UserRepository;
use App\Security\Google\IdentiteGoogle;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fait correspondre une identité Google vérifiée à un compte de l'application.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  TROIS SITUATIONS, ET UNE SEULE RÈGLE POUR LES DÉPARTAGER
 *
 *  1. **Le compte Google est déjà relié** — on reconnaît le `sub`, on rend le
 *     compte. C'est le cas courant : une connexion en un clic.
 *
 *  2. **L'adresse est connue, le compte Google non** — quelqu'un qui s'était
 *     inscrit par mot de passe se présente pour la première fois par Google.
 *     Les deux comptes sont **rattachés** : ce sont les mêmes dossiers, la
 *     même personne, et lui ouvrir un second compte lui cacherait son
 *     historique.
 *
 *     Le rattachement n'est licite que parce que Google a confirmé l'adresse
 *     (`email_verified`, vérifié par VerificateurJetonGoogle). Sans cette
 *     garantie, il suffirait de déclarer chez Google l'adresse d'autrui pour
 *     reprendre son compte ici — c'est la faille classique de ce mécanisme, et
 *     c'est ce contrôle-là qui la ferme.
 *
 *  3. **Rien de connu** — il n'y a pas de compte, et il n'en est pas créé
 *     ici : Google n'atteste ni du téléphone ni du lieu de livraison, que la
 *     fiche client exige. Le service rend `null`, à charge de l'appelant de
 *     faire compléter puis d'appeler InscriptionClient::inscrireParGoogle().
 * ═════════════════════════════════════════════════════════════════════════
 *
 * Ce service **n'ouvre aucune session** : il désigne un compte, rien de plus.
 * La connexion effective appartient au contrôleur, qui est le seul à disposer
 * de la requête.
 */
final class ConnexionGoogle
{
    public function __construct(
        private readonly UserRepository $comptes,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Compte correspondant à cette identité Google, ou null s'il n'en existe
     * aucun et qu'il faut donc en créer un.
     *
     * @throws ConnexionGoogleException si le compte visé ne peut pas se connecter
     */
    public function compteExistantPour(IdentiteGoogle $identite): ?User
    {
        $compte = $this->comptes->findOneBy(['googleId' => $identite->sub]);

        if (null !== $compte) {
            $this->exigerUnCompteActif($compte);

            return $compte;
        }

        // Le rattachement fait son propre contrôle, et il le fait *avant*
        // d'écrire : voir la note qui l'accompagne.
        return $this->rattacher($identite);
    }

    /**
     * Relie le compte Google à un compte applicatif préexistant, reconnu par
     * son adresse.
     *
     * @throws ConnexionGoogleException si l'adresse appartient déjà à un autre
     *                                  compte Google
     */
    private function rattacher(IdentiteGoogle $identite): ?User
    {
        $compte = $this->comptes->findOneBy(['email' => $identite->email]);

        if (null === $compte) {
            return null;
        }

        if ($compte->estRelieAGoogle()) {
            // Même adresse, autre compte Google. Le cas est rare — une adresse
            // professionnelle libérée puis réattribuée — mais écraser le lien
            // donnerait le compte, et tous ses dossiers, au nouveau titulaire
            // de l'adresse. On refuse, et un humain tranchera.
            $this->logger->warning(
                'Connexion Google refusée : {email} est déjà reliée à un autre compte Google.',
                ['email' => $identite->email],
            );

            throw new ConnexionGoogleException(
                sprintf('L\'adresse %s est déjà reliée à un autre compte Google.', $identite->email),
                'Cette adresse est déjà reliée à un autre compte Google. Contactez-nous pour la débloquer.',
                // Ce n'est pas un refus d'authentification : les identifiants
                // sont bons, c'est l'état des données qui bloque. Rendre 401
                // ferait proposer une reconnexion, qui échouerait pareil.
                statutHttp: Response::HTTP_CONFLICT,
            );
        }

        // Le contrôle vient avant l'écriture, et l'ordre compte : rattacher
        // puis refuser laisserait un compte fermé relié à un compte Google,
        // prêt à s'ouvrir le jour où il serait réactivé — sans que personne
        // n'ait décidé de ce lien.
        $this->exigerUnCompteActif($compte);

        $compte->setGoogleId($identite->sub);
        $this->comptes->save($compte);

        $this->logger->info('Compte {email} rattaché à son compte Google.', ['email' => $identite->email]);

        return $compte;
    }

    /**
     * Un compte désactivé ne se connecte pas, par Google pas davantage que
     * par mot de passe.
     *
     * App\Security\UserChecker le refuserait de toute façon — Security::login()
     * l'invoque. Le contrôle est fait ici pour deux raisons qu'il ne couvre
     * pas : il arrête le **rattachement** d'un compte Google à un compte
     * fermé, qui aurait lieu avant toute tentative de connexion ; et il rend
     * un refus de ce parcours, avec son message, plutôt qu'une exception de
     * pare-feu à rattraper à part.
     *
     * @throws ConnexionGoogleException
     */
    private function exigerUnCompteActif(User $compte): void
    {
        if ($compte->isActif()) {
            return;
        }

        $this->logger->warning('Connexion Google refusée : compte {email} désactivé.', [
            'email' => $compte->getEmail(),
        ]);

        throw new ConnexionGoogleException(
            sprintf('Compte désactivé : %s.', $compte->getEmail()),
            'Ce compte est désactivé. Contactez un administrateur.',
        );
    }
}
