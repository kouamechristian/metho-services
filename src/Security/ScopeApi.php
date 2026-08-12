<?php

namespace App\Security;

use App\Entity\User;

/**
 * Périmètre d'usage d'un jeton d'API.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  POURQUOI SÉPARER, ALORS QUE LES RÔLES EXISTENT DÉJÀ
 *
 *  Les rôles disent **ce qu'un compte peut faire** ; le scope dit **pour
 *  quelle application le jeton a été délivré**. Ce n'est pas la même question,
 *  et les confondre a un coût concret : un jeton pris dans l'application
 *  mobile des agents ouvrirait l'espace client, et réciproquement.
 *
 *  La séparation limite les dégâts d'un jeton dérobé. Un jeton d'agent perdu
 *  sur un téléphone de terrain ne donne accès qu'aux missions ; il n'ouvre ni
 *  l'historique commercial, ni les factures, ni les soldes des clients — et
 *  cela reste vrai même si le compte cumulait les deux rôles.
 *
 *  Le scope est **inscrit dans le jeton signé** : il ne peut donc pas être
 *  modifié par l'appelant. Il est vérifié à chaque requête par
 *  App\EventSubscriber\ScopeApiSubscriber.
 * ─────────────────────────────────────────────────────────────────────────
 */
enum ScopeApi: string
{
    /** Espace client : dossiers, soldes, documents, demandes. */
    case CLIENT = 'client';

    /** Espace agent : missions, saisie de terrain, avancement. */
    case AGENT = 'agent';

    public function libelle(): string
    {
        return match ($this) {
            self::CLIENT => 'Espace client',
            self::AGENT => 'Espace agent',
        };
    }

    /**
     * Scopes qu'un compte peut légitimement obtenir.
     *
     * Un compte peut en cumuler plusieurs — un collaborateur qui est aussi
     * client de l'agence, cas rare mais réel. Le jeton les porte alors tous
     * les deux : c'est le compte qui est polyvalent, pas le jeton qui est
     * laxiste.
     *
     * @return list<self>
     */
    public static function pour(User $user): array
    {
        $scopes = [];

        if ($user->hasRole(User::ROLE_CLIENT)) {
            $scopes[] = self::CLIENT;
        }

        // Tout collaborateur de l'agence — collecteur, chauffeur, comptable,
        // superviseur, administrateur — relève de l'espace agent.
        foreach ([
            User::ROLE_AGENT_COLLECTEUR,
            User::ROLE_CHAUFFEUR,
            User::ROLE_COMPTABLE,
            User::ROLE_SUPERVISEUR,
            User::ROLE_ADMIN,
        ] as $role) {
            if ($user->hasRole($role)) {
                $scopes[] = self::AGENT;

                break;
            }
        }

        return $scopes;
    }

    /**
     * @param list<self> $scopes
     *
     * @return list<string>
     */
    public static function valeurs(array $scopes): array
    {
        return array_map(static fn (self $scope): string => $scope->value, $scopes);
    }
}
