<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\Security\ScopeApi;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTCreatedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Enrichit le jeton à sa création.
 *
 * Deux informations y sont ajoutées, et deux seulement :
 *
 *  • `scopes` — le périmètre du jeton. Signé, donc infalsifiable, et vérifié
 *    à chaque requête (voir ScopeApiSubscriber).
 *  • `nomComplet` — de quoi afficher un en-tête sans un appel de plus.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  DEUX RÈGLES POUR CE QU'ON MET DANS UN JETON
 *
 *  **Rien de sensible.** Un JWT est signé, pas chiffré : son contenu se lit à
 *  l'œil nu avec un décodeur base64. Y placer un numéro de téléphone ou une
 *  adresse reviendrait à les publier.
 *
 *  **Rien qui demande la base.** Les deux valeurs ci-dessus se déduisent du
 *  compte déjà chargé. Une première version y ajoutait les identifiants des
 *  fiches client et agent : elle coûtait deux requêtes par jeton — donc à
 *  chaque connexion *et* à chaque renouvellement, toutes les quinze minutes
 *  par utilisateur actif — pour une information que `/api/moi` rend déjà, une
 *  fois, après la connexion. Le jeton est resté ce qu'il doit être : une
 *  projection du compte, pas une requête déguisée.
 * ─────────────────────────────────────────────────────────────────────────
 */
#[AsEventListener(event: 'lexik_jwt_authentication.on_jwt_created')]
final class ScopesDansLeJetonSubscriber
{
    public function __invoke(JWTCreatedEvent $evenement): void
    {
        $utilisateur = $evenement->getUser();

        if (!$utilisateur instanceof User) {
            return;
        }

        $charge = $evenement->getData();
        $charge['scopes'] = ScopeApi::valeurs(ScopeApi::pour($utilisateur));
        $charge['nomComplet'] = $utilisateur->getNomComplet();

        $evenement->setData($charge);
    }
}
