<?php

namespace App\Controller\Api;

use App\Exception\DemandeInvalideException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Gestes communs aux contrôleurs de l'API.
 *
 * Trois seulement, mais qui doivent se comporter pareil partout : lire une
 * charge utile JSON, refuser une entité invalide, et rendre une erreur. Une
 * API dont les messages d'erreur changent de forme d'un endpoint à l'autre est
 * pénible à consommer — et l'application mobile finit par ne plus les lire.
 *
 * Forme retenue, invariable :
 *
 *     { "erreur": "message lisible", "details": [ { "champ": "...", "message": "..." } ] }
 */
abstract class ApiController extends AbstractController
{
    /**
     * Charge utile JSON de la requête. Un corps absent ou mal formé donne un
     * tableau vide : la validation qui suit dira ce qui manque, avec des
     * messages autrement plus utiles qu'une erreur de syntaxe.
     *
     * @return array<string, mixed>
     */
    protected function charge(Request $requete): array
    {
        $donnees = json_decode((string) $requete->getContent(), true);

        return is_array($donnees) ? $donnees : [];
    }

    /**
     * Valide une entité et rend la réponse de refus, ou null si tout va bien.
     *
     * Les violations sont rendues **champ par champ** : une application mobile
     * peut alors surligner le bon champ de son formulaire, ce qu'un message
     * global ne permet pas.
     */
    protected function refuserSiInvalide(object $entite, ValidatorInterface $validateur): ?JsonResponse
    {
        $violations = $validateur->validate($entite);

        return 0 === count($violations) ? null : $this->refus($violations);
    }

    /**
     * Refus opposé par App\Service\DepotDemandes, qui valide au moment
     * d'écrire. La forme rendue est celle de refuserSiInvalide() — le
     * consommateur ne voit pas la différence, et n'a pas à la voir.
     */
    protected function refuserLaDemande(DemandeInvalideException $refusee): JsonResponse
    {
        return $this->refus($refusee->violations(), $refusee->getMessage());
    }

    private function refus(
        ConstraintViolationListInterface $violations,
        string $message = 'Les données transmises ont été refusées.',
    ): JsonResponse {
        $details = [];

        foreach ($violations as $violation) {
            $details[] = [
                'champ' => $violation->getPropertyPath(),
                'message' => $violation->getMessage(),
            ];
        }

        return $this->json(
            ['erreur' => $message, 'details' => $details],
            JsonResponse::HTTP_UNPROCESSABLE_ENTITY,
        );
    }

    protected function erreur(string $message, int $code): JsonResponse
    {
        return $this->json(['erreur' => $message], $code);
    }

    /**
     * Lecture d'une date ISO 8601. Rend null plutôt que de lever : c'est à
     * l'appelant de décider si l'absence est une erreur.
     */
    protected function instant(mixed $valeur): ?\DateTimeImmutable
    {
        if (!is_string($valeur) || '' === $valeur) {
            return null;
        }

        try {
            return new \DateTimeImmutable($valeur);
        } catch (\Exception) {
            return null;
        }
    }
}
