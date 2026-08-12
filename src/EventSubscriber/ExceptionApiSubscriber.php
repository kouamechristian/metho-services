<?php

namespace App\EventSubscriber;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Traduit les exceptions en réponses JSON, pour les routes de l'API seulement.
 *
 * Sans cela, une exception sous `/api` produirait la page d'erreur HTML de
 * Symfony : illisible pour une application mobile, et bavarde en développement
 * — la trace complète partirait au client.
 *
 * Deux principes gouvernent la traduction :
 *
 *  • **une seule forme d'erreur**, la même que celle des contrôleurs, pour que
 *    le consommateur n'ait qu'un cas à traiter ;
 *  • **rien qui renseigne** hors développement. Un message d'exception peut
 *    contenir un nom de table ou un chemin de fichier ; seules les exceptions
 *    HTTP, dont le message est écrit pour être lu, sont reprises telles quelles.
 */
#[AsEventListener(event: 'kernel.exception', priority: 64)]
final class ExceptionApiSubscriber
{
    public function __construct(
        private readonly bool $debug,
        private readonly Security $securite,
    ) {
    }

    public function __invoke(ExceptionEvent $evenement): void
    {
        $requete = $evenement->getRequest();

        // Le back office garde ses pages d'erreur HTML.
        if (!str_starts_with($requete->getPathInfo(), '/api')
            || str_starts_with($requete->getPathInfo(), '/api/doc')) {
            return;
        }

        $exception = $evenement->getThrowable();
        [$code, $message] = $this->traduire($exception);

        $charge = ['erreur' => $message];

        if ($this->debug) {
            // En développement seulement : de quoi comprendre sans ouvrir le
            // profileur.
            $charge['exception'] = $exception::class;
            $charge['trace'] = array_slice(explode("\n", $exception->getTraceAsString()), 0, 5);
        }

        $evenement->setResponse(new JsonResponse($charge, $code));
    }

    /**
     * @return array{int, string}
     */
    private function traduire(\Throwable $exception): array
    {
        if ($exception instanceof AuthenticationException) {
            return [Response::HTTP_UNAUTHORIZED, 'Authentification requise.'];
        }

        if ($exception instanceof AccessDeniedException) {
            // 401 et 403 ne disent pas la même chose, et un client d'API en a
            // besoin : le premier signifie « présente un jeton, ou renouvelle
            // le tien », le second « ton compte n'a pas ce droit, inutile
            // d'insister ». Symfony lève la même exception dans les deux cas ;
            // c'est la présence d'un compte authentifié qui tranche.
            return null === $this->securite->getUser()
                ? [Response::HTTP_UNAUTHORIZED, 'Authentification requise.']
                : [Response::HTTP_FORBIDDEN, 'Vous n\'avez pas l\'habilitation requise pour cette opération.'];
        }

        if ($exception instanceof HttpExceptionInterface) {
            // Le message d'une exception HTTP est écrit pour être lu : il est
            // repris tel quel, sauf s'il est vide.
            return [
                $exception->getStatusCode(),
                '' !== $exception->getMessage()
                    ? $exception->getMessage()
                    : Response::$statusTexts[$exception->getStatusCode()] ?? 'Erreur.',
            ];
        }

        // Tout le reste est une panne : le message n'est pas montré, il part
        // au journal.
        return [
            Response::HTTP_INTERNAL_SERVER_ERROR,
            $this->debug ? $exception->getMessage() : 'Une erreur interne est survenue.',
        ];
    }
}
