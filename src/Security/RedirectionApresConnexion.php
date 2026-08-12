<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Oriente chacun vers son espace après connexion.
 *
 * Un seul formulaire de connexion sert les deux publics — le personnel et les
 * clients — parce qu'un utilisateur ne sait pas, et n'a pas à savoir, dans
 * quelle « catégorie » il tombe. C'est à l'application de le reconnaître.
 *
 * Sans cela, un client authentifié serait envoyé sur `/admin` et s'y verrait
 * refuser l'accès : techniquement correct, incompréhensible pour lui.
 */
final class RedirectionApresConnexion implements AuthenticationSuccessHandlerInterface
{
    use TargetPathTrait;

    public function __construct(
        private readonly UrlGeneratorInterface $urls,
        private readonly Security $securite,
    ) {
    }

    public function onAuthenticationSuccess(Request $requete, TokenInterface $jeton): Response
    {
        // Une page demandée avant la connexion l'emporte : c'est là que la
        // personne voulait aller.
        $demandee = $this->getTargetPath($requete->getSession(), 'main');

        if (null !== $demandee) {
            $this->removeTargetPath($requete->getSession(), 'main');

            return new RedirectResponse($demandee);
        }

        $utilisateur = $jeton->getUser();

        if ($utilisateur instanceof User && $this->securite->isGranted(Permission::BACKOFFICE_ACCESS)) {
            return new RedirectResponse($this->urls->generate('app_admin_dashboard'));
        }

        // Client, ou compte sans habilitation de back office.
        return new RedirectResponse($this->urls->generate('app_espace_client'));
    }
}
