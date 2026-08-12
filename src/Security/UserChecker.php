<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Interdit la connexion aux comptes désactivés, avant et après vérification
 * du mot de passe.
 *
 * Ce contrôle n'intervient qu'à l'authentification ; l'invalidation des
 * sessions déjà ouvertes est assurée par App\Entity\User::isEqualTo().
 */
class UserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if ($user instanceof User && !$user->isActif()) {
            throw new CustomUserMessageAccountStatusException('Ce compte est désactivé. Contactez un administrateur.');
        }
    }

    public function checkPostAuth(UserInterface $user): void
    {
        if ($user instanceof User && !$user->isActif()) {
            throw new CustomUserMessageAccountStatusException('Ce compte est désactivé. Contactez un administrateur.');
        }
    }
}
