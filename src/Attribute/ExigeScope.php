<?php

namespace App\Attribute;

use App\Security\ScopeApi;

/**
 * Restreint un contrôleur — ou une action — à un scope de jeton.
 *
 * Exemple :
 *
 *   #[ExigeScope(ScopeApi::AGENT)]
 *   class AgentApiController extends ApiController { … }
 *
 * L'attribut ne remplace pas les habilitations : il s'y ajoute. Un jeton du
 * bon scope n'ouvre que ce que le compte a déjà le droit de faire ; un jeton
 * du mauvais scope n'ouvre rien du tout, même à un administrateur.
 *
 * La vérification est faite par App\EventSubscriber\ScopeApiSubscriber, avant
 * l'exécution du contrôleur.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final class ExigeScope
{
    /** @var list<ScopeApi> */
    public readonly array $scopes;

    /**
     * Plusieurs scopes valent « l'un **ou** l'autre suffit ».
     */
    public function __construct(ScopeApi ...$scopes)
    {
        $this->scopes = array_values($scopes);
    }
}
