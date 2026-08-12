<?php

namespace App\Controller\Api;

use App\Api\AccesApi;
use App\Repository\AppareilMobileRepository;
use Nelmio\ApiDocBundle\Attribute\Security as DocSecurity;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Enregistrement des appareils pour les notifications poussées.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  TROIS RÈGLES, ET LA TROISIÈME EST LA PLUS IMPORTANTE
 *
 *  1. **Le jeton tourne.** Firebase le renouvelle sans prévenir ;
 *     l'application réenregistre le nouveau, et l'unicité en base empêche les
 *     doublons de s'accumuler.
 *
 *  2. **Un compte, plusieurs appareils.** Le téléphone personnel et celui de
 *     service reçoivent tous les deux.
 *
 *  3. **La déconnexion supprime le jeton.** Sans cela, le prochain
 *     utilisateur du même téléphone recevrait les notifications du précédent.
 *     Ce n'est pas une gêne, c'est une fuite : une notification s'affiche sur
 *     un écran verrouillé, à la vue de qui passe.
 * ═════════════════════════════════════════════════════════════════════════
 */
#[Route('/api/moi/appareils')]
#[OA\Tag(name: 'Notifications')]
#[DocSecurity(name: 'Bearer')]
class AppareilApiController extends ApiController
{
    public function __construct(
        private readonly AccesApi $acces,
        private readonly AppareilMobileRepository $appareils,
    ) {
    }

    /**
     * Enregistre — ou rafraîchit — le jeton de cet appareil.
     */
    #[Route('', name: 'api_appareil_enregistrer', methods: ['POST'])]
    #[OA\Post(summary: 'Enregistrer cet appareil pour les notifications')]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['jeton'],
            properties: [
                new OA\Property(property: 'jeton', type: 'string', description: 'Jeton FCM'),
                new OA\Property(property: 'plateforme', type: 'string', enum: ['android', 'ios'], default: 'android'),
                new OA\Property(property: 'modele', type: 'string', nullable: true, example: 'Tecno Spark 10'),
            ],
        ),
    )]
    #[OA\Response(response: 200, description: 'Appareil enregistré')]
    #[OA\Response(response: 422, description: 'Jeton absent ou invalide')]
    public function enregistrer(Request $requete): JsonResponse
    {
        $utilisateur = $this->acces->utilisateur();
        $donnees = $this->charge($requete);

        $jeton = trim((string) ($donnees['jeton'] ?? ''));

        if ('' === $jeton) {
            return $this->json(
                [
                    'erreur' => 'Les données transmises ont été refusées.',
                    'details' => [['champ' => 'jeton', 'message' => 'Le jeton est obligatoire.']],
                ],
                JsonResponse::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        // Un jeton FCM dépasse 150 caractères ; au-delà de 255 la colonne
        // tronquerait en silence, et l'appareil ne recevrait plus rien.
        if (strlen($jeton) > 255) {
            return $this->erreur(
                'Jeton trop long pour être enregistré.',
                JsonResponse::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $plateforme = in_array($donnees['plateforme'] ?? null, ['android', 'ios'], true)
            ? (string) $donnees['plateforme']
            : 'android';

        $appareil = $this->appareils->enregistrer(
            $utilisateur,
            $jeton,
            $plateforme,
            isset($donnees['modele']) ? mb_substr((string) $donnees['modele'], 0, 100) : null,
        );

        return $this->json([
            'appareil' => [
                'id' => $appareil->getId(),
                'plateforme' => $appareil->getPlateforme(),
                'modele' => $appareil->getModele(),
            ],
        ]);
    }

    /**
     * Appareils enregistrés pour ce compte.
     *
     * Le jeton n'est **pas** exposé : le connaître permettrait de le
     * désenregistrer depuis un autre appareil. Seul ce qui aide à reconnaître
     * un téléphone est rendu.
     */
    #[Route('', name: 'api_appareil_liste', methods: ['GET'])]
    #[OA\Get(summary: 'Appareils enregistrés pour ce compte')]
    #[OA\Response(response: 200, description: 'Appareils')]
    public function liste(): JsonResponse
    {
        $appareils = $this->appareils->findPourUtilisateur($this->acces->utilisateur());

        return $this->json([
            'appareils' => array_map(
                static fn ($appareil): array => [
                    'id' => $appareil->getId(),
                    'plateforme' => $appareil->getPlateforme(),
                    'modele' => $appareil->getModele(),
                    'derniereActivite' => $appareil->getDateDerniereActivite()
                        ->format(\DateTimeInterface::ATOM),
                ],
                $appareils,
            ),
        ]);
    }

    /**
     * Retire cet appareil. À appeler **à la déconnexion**.
     *
     * Le jeton voyage dans le corps plutôt que dans l'URL : un jeton en clair
     * dans un chemin se retrouve dans les journaux du serveur web, et ceux-ci
     * ne sont pas traités comme des secrets.
     */
    #[Route('/retrait', name: 'api_appareil_retirer', methods: ['POST'])]
    #[OA\Post(summary: 'Retirer cet appareil (à la déconnexion)')]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['jeton'],
            properties: [new OA\Property(property: 'jeton', type: 'string')],
        ),
    )]
    #[OA\Response(response: 204, description: 'Appareil retiré')]
    public function retirer(Request $requete): JsonResponse
    {
        $utilisateur = $this->acces->utilisateur();
        $jeton = trim((string) ($this->charge($requete)['jeton'] ?? ''));

        if ('' === $jeton) {
            return $this->json(null, JsonResponse::HTTP_NO_CONTENT);
        }

        $appareil = $this->appareils->findParJeton($jeton);

        // On ne retire que **ses** appareils : sans cette vérification, un
        // compte pourrait désenregistrer le téléphone d'un autre en devinant
        // son jeton. Le silence est volontaire — répondre 404 confirmerait
        // qu'un jeton existe.
        if (null !== $appareil && $appareil->getUser()?->getId() === $utilisateur->getId()) {
            $this->appareils->supprimer($appareil);
        }

        return $this->json(null, JsonResponse::HTTP_NO_CONTENT);
    }
}
