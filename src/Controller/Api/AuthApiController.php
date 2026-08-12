<?php

namespace App\Controller\Api;

use App\Api\AccesApi;
use App\Api\Vue;
use App\Exception\InscriptionRefuseeException;
use App\Repository\AgentRepository;
use App\Repository\ClientRepository;
use App\Security\ScopeApi;
use App\Service\InscriptionClient;
use Gesdinet\JWTRefreshTokenBundle\Generator\RefreshTokenGeneratorInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Security as DocSecurity;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Authentification de l'API.
 *
 * La connexion et le renouvellement ne sont **pas** traités ici : ils sont
 * pris en charge par les pare-feu `api_login` et `api_refresh`, avant que
 * n'importe quel contrôleur ne soit atteint. Les deux routes existent malgré
 * tout, pour deux raisons : le routeur doit connaître leur chemin, et la
 * documentation doit les décrire — un client d'API qui ne les trouve pas ne
 * peut rien faire du reste.
 */
#[Route('/api')]
#[OA\Tag(name: 'Authentification')]
class AuthApiController extends AbstractController
{
    /**
     * Ce corps n'est jamais exécuté : le pare-feu `api_login` intercepte la
     * requête et répond à sa place.
     */
    #[Route('/auth/connexion', name: 'api_auth_connexion', methods: ['POST'])]
    #[OA\Post(
        summary: 'Obtenir un jeton d\'accès',
        description: "Ouvre une session pour un client ou un collaborateur. Le jeton d'accès "
            ."est de courte durée ; le jeton de renouvellement permet d'en obtenir un nouveau "
            .'sans redemander le mot de passe.',
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['email', 'motDePasse'],
            properties: [
                new OA\Property(property: 'email', type: 'string', format: 'email', example: 'client@exemple.ci'),
                new OA\Property(property: 'motDePasse', type: 'string', format: 'password'),
            ],
        ),
    )]
    #[OA\Response(
        response: 200,
        description: 'Jeton délivré',
        content: new OA\JsonContent(properties: [
            new OA\Property(property: 'token', type: 'string', description: "Jeton d'accès (Bearer)"),
            new OA\Property(property: 'refresh_token', type: 'string', description: 'Jeton de renouvellement'),
        ]),
    )]
    #[OA\Response(response: 401, description: 'Identifiants invalides ou compte désactivé')]
    public function connexion(): JsonResponse
    {
        throw new \LogicException('Cette route est traitée par le pare-feu api_login.');
    }

    /**
     * Inscription d'un client.
     *
     * Elle n'accorde que ROLE_CLIENT : un rôle transmis dans la requête n'est
     * pas lu. Les comptes du personnel se créent depuis le back office, et de
     * là seulement.
     *
     * Les jetons sont délivrés dans la foulée — inscription et connexion en un
     * appel. Faire ressaisir ses identifiants à quelqu'un qui vient de les
     * choisir n'apporterait rien.
     */
    #[Route('/auth/inscription', name: 'api_auth_inscription', methods: ['POST'])]
    #[OA\Post(
        summary: 'Inscrire un client',
        description: "Crée un compte et sa fiche client, puis délivre les jetons. Réservé aux clients : "
            ."les comptes du personnel se créent depuis le back office.",
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['email', 'motDePasse', 'nom', 'prenom', 'lieuHabitation', 'telephone'],
            properties: [
                new OA\Property(property: 'email', type: 'string', format: 'email'),
                new OA\Property(property: 'motDePasse', type: 'string', format: 'password', minLength: 10),
                new OA\Property(property: 'nom', type: 'string', example: 'Kouassi'),
                new OA\Property(property: 'prenom', type: 'string', example: 'Awa'),
                new OA\Property(property: 'telephone', type: 'string', example: '+225 07 00 00 00 00'),
                new OA\Property(property: 'lieuHabitation', type: 'string', example: 'Cocody Angré, Abidjan'),
                new OA\Property(
                    property: 'nomClient',
                    type: 'string',
                    nullable: true,
                    description: 'Raison sociale, si le client est une entreprise. Le nom complet par défaut.',
                ),
            ],
        ),
    )]
    #[OA\Response(
        response: 201,
        description: 'Compte créé, jetons délivrés',
        content: new OA\JsonContent(properties: [
            new OA\Property(property: 'token', type: 'string'),
            new OA\Property(property: 'refresh_token', type: 'string'),
            new OA\Property(property: 'client', type: 'object'),
            new OA\Property(property: 'utilisateur', type: 'object'),
        ]),
    )]
    #[OA\Response(response: 409, description: 'Adresse e-mail déjà utilisée')]
    #[OA\Response(response: 422, description: 'Données refusées (mot de passe trop court, champ manquant)')]
    public function inscription(
        Request $requete,
        InscriptionClient $inscription,
        JWTTokenManagerInterface $jwt,
        RefreshTokenGeneratorInterface $generateurRefresh,
        RefreshTokenManagerInterface $refreshTokens,
    ): JsonResponse {
        $donnees = json_decode((string) $requete->getContent(), true);

        try {
            $client = $inscription->inscrire(is_array($donnees) ? $donnees : []);
        } catch (InscriptionRefuseeException $refus) {
            $details = $refus->getDetails();
            $adresseDejaPrise = [] !== array_filter(
                $details,
                static fn (array $detail): bool => 'email' === $detail['champ'],
            );

            return $this->json(
                ['erreur' => $refus->getMessage(), 'details' => $details],
                $adresseDejaPrise ? Response::HTTP_CONFLICT : Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $compte = $client->getUser();

        // Même couple de jetons que la connexion : l'application n'a pas à
        // distinguer les deux chemins.
        $refresh = $generateurRefresh->createForUserWithTtl(
            $compte,
            (int) $this->getParameter('app.jwt.refresh_ttl'),
        );
        $refreshTokens->save($refresh);

        return $this->json([
            'token' => $jwt->create($compte),
            'refresh_token' => $refresh->getRefreshToken(),
            'utilisateur' => Vue::utilisateur($compte),
            'client' => Vue::client($client),
        ], Response::HTTP_CREATED);
    }

    /**
     * Profil du compte connecté, avec le contexte qui va avec : la fiche
     * client s'il en a une, la fiche agent s'il en a une. C'est le premier
     * appel d'une application mobile après connexion — il lui dit quels écrans
     * ouvrir.
     */
    #[Route('/moi', name: 'api_moi', methods: ['GET'])]
    #[OA\Get(summary: 'Profil du compte connecté')]
    #[DocSecurity(name: 'Bearer')]
    #[OA\Response(
        response: 200,
        description: 'Profil',
        content: new OA\JsonContent(properties: [
            new OA\Property(property: 'utilisateur', type: 'object'),
            new OA\Property(property: 'client', type: 'object', nullable: true),
            new OA\Property(property: 'agent', type: 'object', nullable: true),
            new OA\Property(property: 'permissions', type: 'array', items: new OA\Items(type: 'string')),
        ]),
    )]
    #[OA\Response(response: 401, description: 'Jeton absent ou invalide')]
    public function moi(AccesApi $acces, ClientRepository $clients, AgentRepository $agents): JsonResponse
    {
        $utilisateur = $acces->utilisateur();
        $client = $clients->findOneByUser($utilisateur);
        $agent = $agents->findOneByUser($utilisateur);

        return $this->json([
            'utilisateur' => Vue::utilisateur($utilisateur),
            'client' => null !== $client ? Vue::client($client) : null,
            'agent' => Vue::agent($agent),
            // L'application n'a pas à deviner ce qu'elle peut afficher : on
            // lui dit. Les habilitations réelles restent vérifiées côté
            // serveur à chaque appel.
            'permissions' => array_values(array_filter(
                \App\Security\Permission::all(),
                fn (string $permission): bool => $this->isGranted($permission),
            )),
            // Le périmètre du jeton présenté : l'application sait ainsi quels
            // écrans ouvrir, sans les essayer pour se voir refuser.
            'scopes' => ScopeApi::valeurs(ScopeApi::pour($utilisateur)),
        ]);
    }
}
