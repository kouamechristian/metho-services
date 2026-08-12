<?php

namespace App\Security;

use App\Entity\CommandeMarche;
use App\Entity\Prestation;
use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Applique la matrice d'habilitations définie dans App\Security\Permission.
 *
 * Le voter s'appuie sur la hiérarchie des rôles (config/packages/security.yaml)
 * plutôt que sur le service Security, afin d'éviter toute réentrance dans le
 * gestionnaire de décision et de rester testable unitairement.
 *
 * Un seul voter couvre l'ensemble des permissions, y compris les règles
 * affinées par sujet. C'est délibéré : la stratégie de décision par défaut
 * étant « affirmative », un second voter accordant l'accès annulerait
 * silencieusement un refus prononcé ici.
 */
final class PermissionVoter extends Voter
{
    public function __construct(
        private readonly RoleHierarchyInterface $roleHierarchy,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return Permission::exists($attribute);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();

        // Visiteur anonyme, ou compte d'un autre type : aucune habilitation.
        if (!$user instanceof User) {
            return false;
        }

        // Ceinture et bretelles : un compte désactivé ne peut normalement plus
        // ouvrir de session (voir User::isEqualTo), mais on refuse aussi ici.
        if (!$user->isActif()) {
            return false;
        }

        $roles = $this->roleHierarchy->getReachableRoleNames($token->getRoleNames());

        $accorde = in_array(User::ROLE_ADMIN, $roles, true)
            || [] !== array_intersect(Permission::rolesFor($attribute), $roles);

        return $this->affiner($attribute, $subject, $user, $accorde);
    }

    /**
     * Règles fines qui dépendent de l'objet visé, appliquées par-dessus la
     * matrice. Elles peuvent aussi bien élargir que restreindre le résultat.
     */
    private function affiner(string $attribute, mixed $subject, User $user, bool $accorde): bool
    {
        return match ($attribute) {
            // Chacun peut modifier sa propre fiche, sans habilitation
            // particulière sur les comptes.
            Permission::USER_EDIT => $accorde || $this->estLuiMeme($subject, $user),

            // Personne ne se désactive soi-même : cela permettrait au dernier
            // administrateur de se verrouiller hors de l'application.
            Permission::USER_TOGGLE_ACTIVE => $accorde && !$this->estLuiMeme($subject, $user),

            // Un collecteur pilote les commandes qui lui sont affectées, et
            // celles-là seulement. Sans commande en sujet, il n'obtient rien :
            // l'habilitation ne s'évalue que face à un dossier précis.
            Permission::MARCHE_COMMANDE_EXECUTER => $accorde || $this->estLeCollecteurAffecte($subject, $user),

            // Même principe côté Prestations : l'agent réalise la sienne.
            Permission::PRESTATION_REALISER => $accorde || $this->estLAgentAffecte($subject, $user),

            default => $accorde,
        };
    }

    private function estLAgentAffecte(mixed $subject, User $user): bool
    {
        if (!$subject instanceof Prestation) {
            return false;
        }

        return $this->memeUtilisateur($subject->getAgentAffecte()?->getUser(), $user);
    }

    private function estLeCollecteurAffecte(mixed $subject, User $user): bool
    {
        if (!$subject instanceof CommandeMarche) {
            return false;
        }

        return $this->memeUtilisateur($subject->getAgentCollecteur()?->getUser(), $user);
    }

    private function memeUtilisateur(?User $titulaire, User $user): bool
    {
        return null !== $titulaire
            && null !== $titulaire->getId()
            && $titulaire->getId() === $user->getId();
    }

    private function estLuiMeme(mixed $subject, User $user): bool
    {
        return $subject instanceof User
            && null !== $subject->getId()
            && $subject->getId() === $user->getId();
    }
}
