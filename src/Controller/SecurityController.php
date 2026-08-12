<?php

namespace App\Controller;

use App\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Connexion et déconnexion, pour les deux publics.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  POURQUOI CES ROUTES NE SONT PLUS SOUS `/admin`
 *
 *  Elles s'y trouvaient parce que seul le personnel se connectait. Depuis que
 *  les clients créent leur compte en ligne, l'adresse était devenue fausse
 *  deux fois :
 *
 *   • **Pour le visiteur.** Le bouton « Mon Compte » du site public menait à
 *     une adresse d'administration. Rien n'y invite un client, et c'est
 *     pourtant là que se trouve « Continuer avec Google ».
 *   • **Pour la configuration.** La règle `access_control` `^/admin` exigeant
 *     BACKOFFICE_ACCESS s'appliquait *avant* l'écouteur de déconnexion : il a
 *     fallu exempter `^/admin/connexion$` puis `^/admin/deconnexion$` pour que
 *     les clients puissent entrer et sortir. Deux exceptions dont la seule
 *     cause était le préfixe.
 *
 *  Les deux routes vivent donc à la racine, et les deux exceptions ont
 *  disparu avec elles. Le contrôleur a quitté `Controller\Admin` pour la même
 *  raison : il n'appartient pas au back office, il mène aux deux espaces.
 * ═════════════════════════════════════════════════════════════════════════
 *
 * Les anciennes adresses redirigent (voir config/routes.yaml) : un signet ou
 * un lien noté quelque part ne doit pas tomber sur un 404.
 */
class SecurityController extends AbstractController
{
    #[Route('/connexion', name: 'app_connexion', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        // Quelqu'un de déjà connecté n'a rien à faire sur le formulaire — et
        // pas davantage sur le tableau de bord s'il est client : on l'oriente
        // comme le fait RedirectionApresConnexion après une vraie connexion.
        if (null !== $this->getUser()) {
            return $this->redirectToRoute(
                $this->isGranted(Permission::BACKOFFICE_ACCESS)
                    ? 'app_admin_dashboard'
                    : 'app_espace_client',
            );
        }

        return $this->render('security/login.html.twig', [
            'last_email' => $authenticationUtils->getLastUsername(),
            'error' => $authenticationUtils->getLastAuthenticationError(),
        ]);
    }

    #[Route('/deconnexion', name: 'app_deconnexion', methods: ['GET'])]
    public function logout(): never
    {
        // Interceptée par la clé "logout" du pare-feu : ce code n'est jamais exécuté.
        throw new \LogicException('Cette méthode est interceptée par le pare-feu de sécurité.');
    }
}
