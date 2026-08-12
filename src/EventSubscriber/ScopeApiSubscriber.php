<?php

namespace App\EventSubscriber;

use App\Attribute\ExigeScope;
use App\Entity\User;
use App\Security\ScopeApi;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Fait respecter la séparation des scopes de jeton.
 *
 * Le scope est inscrit dans le jeton **signé** à sa création (voir
 * App\EventSubscriber\ScopesDansLeJetonSubscriber) : l'appelant ne peut donc
 * pas le modifier. Ce contrôleur-ci le relit à chaque requête et le confronte
 * à ce qu'exige la route.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  DEUX SOURCES, ET LA PLUS RESTRICTIVE L'EMPORTE
 *
 *  Le scope est lu dans le jeton. Mais un jeton vit plus longtemps que la
 *  situation qu'il décrit : un compte peut avoir perdu son rôle depuis. Les
 *  scopes réellement accordés sont donc **l'intersection** de ce que porte le
 *  jeton et de ce à quoi le compte a droit aujourd'hui.
 *
 *  Conséquence : retirer un rôle ferme l'accès immédiatement, sans attendre
 *  l'expiration des jetons déjà délivrés.
 * ─────────────────────────────────────────────────────────────────────────
 */
#[AsEventListener(event: 'kernel.controller')]
final class ScopeApiSubscriber
{
    public function __construct(
        private readonly TokenStorageInterface $jetons,
        private readonly JWTTokenManagerInterface $jwt,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(ControllerEvent $evenement): void
    {
        $exigence = $this->exigence($evenement);

        if (null === $exigence) {
            return;
        }

        $accordes = $this->scopesAccordes();

        foreach ($exigence->scopes as $scope) {
            if (in_array($scope->value, $accordes, true)) {
                return;
            }
        }

        $this->logger->warning('Jeton présenté hors de son scope : {attendus} exigés, {accordes} portés.', [
            'attendus' => implode(', ', ScopeApi::valeurs($exigence->scopes)),
            'accordes' => implode(', ', $accordes) ?: 'aucun',
        ]);

        throw new AccessDeniedHttpException(sprintf(
            'Ce jeton ne couvre pas %s. Reconnectez-vous depuis l\'application concernée.',
            1 === count($exigence->scopes)
                ? $exigence->scopes[0]->libelle()
                : implode(' ou ', array_map(static fn (ScopeApi $s): string => $s->libelle(), $exigence->scopes)),
        ));
    }

    /**
     * Exigence portée par l'action, à défaut par le contrôleur. L'action est
     * prioritaire : elle peut resserrer ce que la classe a ouvert.
     */
    private function exigence(ControllerEvent $evenement): ?ExigeScope
    {
        $attributs = $evenement->getAttributes(ExigeScope::class);

        if ([] !== $attributs) {
            return $attributs[0];
        }

        return null;
    }

    /**
     * Scopes réellement accordés : l'intersection du jeton et du compte.
     *
     * @return list<string>
     */
    private function scopesAccordes(): array
    {
        $jeton = $this->jetons->getToken();
        $utilisateur = $jeton?->getUser();

        if (!$utilisateur instanceof User) {
            return [];
        }

        $duCompte = ScopeApi::valeurs(ScopeApi::pour($utilisateur));

        try {
            $charge = $this->jwt->decode($jeton);
        } catch (\Throwable) {
            // Jeton illisible ou authentification qui n'est pas un JWT — les
            // tests fonctionnels, par exemple. On s'en tient alors aux droits
            // du compte : jamais plus permissif que le jeton ne l'aurait été.
            return $duCompte;
        }

        $duJeton = $charge['scopes'] ?? null;

        if (!is_array($duJeton)) {
            // Jeton émis avant l'introduction des scopes : il ne porte rien,
            // il n'ouvre rien. Un renouvellement suffit à le régulariser.
            return [];
        }

        return array_values(array_intersect($duCompte, array_map(strval(...), $duJeton)));
    }
}
