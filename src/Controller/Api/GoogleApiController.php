<?php

namespace App\Controller\Api;

use App\Api\Vue;
use App\Entity\User;
use App\Exception\ConnexionGoogleException;
use App\Exception\InscriptionRefuseeException;
use App\Repository\ClientRepository;
use App\Security\Google\ConfigurationGoogle;
use App\Security\Google\IdentiteGoogle;
use App\Security\Google\VerificateurJetonGoogle;
use App\Service\ConnexionGoogle;
use App\Service\InscriptionClient;
use Gesdinet\JWTRefreshTokenBundle\Generator\RefreshTokenGeneratorInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Connexion et inscription par compte Google, pour l'application mobile.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  UN SEUL APPEL, DEUX ISSUES — ET POURQUOI PAS DEUX APPELS
 *
 *  Le site web mène le parcours en trois temps parce qu'un navigateur va et
 *  revient de chez Google, et qu'il faut bien retenir quelque chose entre les
 *  deux (voir App\Controller\Site\ConnexionGoogleController). L'application
 *  mobile, elle, obtient le jeton d'identité **sur l'appareil**, par le SDK
 *  Google : il n'y a pas d'aller-retour à couvrir, donc rien à mettre en
 *  session.
 *
 *  L'endpoint est donc **sans état**. L'application envoie le jeton ; si le
 *  compte existe, elle reçoit ses jetons d'API. Sinon, elle reçoit un 422 qui
 *  dit « il me manque ceci », affiche deux champs, et rappelle le **même**
 *  endpoint avec le même jeton d'identité augmenté des réponses. Le jeton
 *  Google vaut une heure : c'est très large pour remplir deux champs.
 *
 *  Faire deux endpoints — « vérifier » puis « inscrire » — obligerait à
 *  mémoriser l'identité entre les deux, donc à retrouver l'état qu'on vient
 *  d'éviter, et à protéger ce dépôt contre le remplacement de l'adresse. Le
 *  jeton signé fait ce travail à chaque appel, gratuitement.
 * ═════════════════════════════════════════════════════════════════════════
 *
 *  CE QUE L'APPLICATION NE PEUT PAS FAIRE DIRE À CET ENDPOINT
 *
 *  L'identité — adresse, prénom, nom — est **toujours** relue du jeton Google,
 *  jamais du corps de la requête. Les seuls champs que la requête apporte sont
 *  ceux que Google ne connaît pas : téléphone, lieu d'habitation, raison
 *  sociale. Un client qui enverrait « email » se le verrait ignorer.
 */
#[Route('/api')]
#[OA\Tag(name: 'Authentification')]
class GoogleApiController extends AbstractController
{
    public function __construct(
        private readonly ConfigurationGoogle $configuration,
        private readonly VerificateurJetonGoogle $verificateur,
        private readonly ConnexionGoogle $connexion,
        private readonly InscriptionClient $inscription,
        private readonly ClientRepository $clients,
        private readonly RateLimiterFactory $connexionGoogleLimiter,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/auth/google', name: 'api_auth_google', methods: ['POST'])]
    #[OA\Post(
        summary: 'Se connecter ou s\'inscrire avec un compte Google',
        description: "Reçoit le jeton d'identité obtenu par le SDK Google sur l'appareil. "
            ."Si le compte existe — ou si son adresse est déjà connue — la réponse délivre les "
            ."jetons d'API. Sinon, elle rend un 422 portant `completerLeProfil` : rappeler le "
            ."même endpoint avec le même jeton et les champs manquants.",
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['jeton'],
            properties: [
                new OA\Property(
                    property: 'jeton',
                    type: 'string',
                    description: "Jeton d'identité Google (`idToken`), tel que rendu par le SDK.",
                ),
                new OA\Property(
                    property: 'telephone',
                    type: 'string',
                    nullable: true,
                    description: 'Requis à la seule inscription. Google ne le transmet pas.',
                    example: '+225 07 00 00 00 00',
                ),
                new OA\Property(
                    property: 'lieuHabitation',
                    type: 'string',
                    nullable: true,
                    description: 'Requis à la seule inscription. Google ne le transmet pas.',
                    example: 'Cocody Angré, Abidjan',
                ),
                new OA\Property(
                    property: 'nomClient',
                    type: 'string',
                    nullable: true,
                    description: 'Raison sociale, si le client est une entreprise.',
                ),
            ],
        ),
    )]
    #[OA\Response(
        response: 200,
        description: 'Compte reconnu, jetons délivrés',
        content: new OA\JsonContent(properties: [
            new OA\Property(property: 'token', type: 'string'),
            new OA\Property(property: 'refresh_token', type: 'string'),
            new OA\Property(property: 'utilisateur', type: 'object'),
            new OA\Property(property: 'client', type: 'object', nullable: true),
        ]),
    )]
    #[OA\Response(response: 201, description: 'Compte créé, jetons délivrés')]
    #[OA\Response(
        response: 422,
        description: "Profil à compléter, ou données refusées. `completerLeProfil` distingue les deux.",
        content: new OA\JsonContent(properties: [
            new OA\Property(property: 'erreur', type: 'string'),
            new OA\Property(property: 'completerLeProfil', type: 'boolean'),
            new OA\Property(
                property: 'identite',
                type: 'object',
                description: "Ce que Google atteste, à afficher sans le rendre modifiable.",
            ),
            new OA\Property(property: 'details', type: 'array', items: new OA\Items(type: 'object')),
        ]),
    )]
    #[OA\Response(response: 401, description: 'Jeton Google refusé, ou compte désactivé')]
    #[OA\Response(response: 409, description: 'Adresse déjà reliée à un autre compte Google')]
    #[OA\Response(response: 429, description: 'Trop de tentatives')]
    #[OA\Response(response: 503, description: "La connexion par Google n'est pas configurée")]
    public function google(
        Request $requete,
        JWTTokenManagerInterface $jwt,
        RefreshTokenGeneratorInterface $generateurRefresh,
        RefreshTokenManagerInterface $refreshTokens,
    ): JsonResponse {
        if (!$this->configuration->estConfiguree()) {
            return $this->json(
                ['erreur' => 'La connexion par Google n\'est pas disponible sur ce serveur.'],
                Response::HTTP_SERVICE_UNAVAILABLE,
            );
        }

        if (!$this->connexionGoogleLimiter->create($requete->getClientIp())->consume()->isAccepted()) {
            $this->logger->warning('Connexion Google (API) refusée — quota atteint pour {ip}.', [
                'ip' => $requete->getClientIp(),
            ]);

            return $this->json(
                ['erreur' => 'Trop de tentatives de connexion. Patientez quelques minutes.'],
                Response::HTTP_TOO_MANY_REQUESTS,
            );
        }

        $charge = json_decode((string) $requete->getContent(), true);
        $charge = is_array($charge) ? $charge : [];

        try {
            $identite = $this->verificateur->verifier((string) ($charge['jeton'] ?? ''));
            $compte = $this->connexion->compteExistantPour($identite);
        } catch (ConnexionGoogleException $refus) {
            $this->logger->warning('Connexion Google (API) refusée : {motif}', ['motif' => $refus->getMessage()]);

            return $this->json(
                ['erreur' => $refus->motifPublic()],
                $refus->statutHttp(),
            );
        }

        if (null !== $compte) {
            return $this->jetonsPour($compte, Response::HTTP_OK, $jwt, $generateurRefresh, $refreshTokens);
        }

        return $this->inscrire($identite, $charge, $jwt, $generateurRefresh, $refreshTokens);
    }

    /**
     * Inscription : Google atteste de l'identité, l'application apporte le
     * reste.
     *
     * @param array<string, mixed> $charge
     */
    private function inscrire(
        IdentiteGoogle $identite,
        array $charge,
        JWTTokenManagerInterface $jwt,
        RefreshTokenGeneratorInterface $generateurRefresh,
        RefreshTokenManagerInterface $refreshTokens,
    ): JsonResponse {
        $manquants = $this->champsManquants($charge);

        if ([] !== $manquants) {
            // Ce n'est pas un échec : c'est la première moitié d'une
            // inscription. L'application affiche deux champs et rappelle le
            // même endpoint avec le même jeton.
            return $this->json([
                'erreur' => 'Ce compte Google n\'est pas encore inscrit. Complétez votre profil.',
                'completerLeProfil' => true,
                'identite' => [
                    'email' => $identite->email,
                    'prenom' => $identite->prenom,
                    'nom' => $identite->nom,
                ],
                'details' => array_map(
                    static fn (string $champ): array => [
                        'champ' => $champ,
                        'message' => 'Ce renseignement est nécessaire pour créer votre fiche.',
                    ],
                    $manquants,
                ),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $client = $this->inscription->inscrireParGoogle($identite, [
                'telephone' => (string) $charge['telephone'],
                'lieuHabitation' => (string) $charge['lieuHabitation'],
                'nomClient' => trim((string) ($charge['nomClient'] ?? '')) ?: null,
            ]);
        } catch (InscriptionRefuseeException $refusee) {
            $details = $refusee->getDetails();
            $conflit = [] !== array_filter(
                $details,
                static fn (array $detail): bool => in_array($detail['champ'], ['email', 'googleId'], strict: true),
            );

            return $this->json(
                ['erreur' => $refusee->getMessage(), 'details' => $details],
                $conflit ? Response::HTTP_CONFLICT : Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        return $this->jetonsPour(
            $client->getUser(),
            Response::HTTP_CREATED,
            $jwt,
            $generateurRefresh,
            $refreshTokens,
        );
    }

    /**
     * Les renseignements que Google ne donne pas, et que la fiche exige.
     *
     * @param array<string, mixed> $charge
     *
     * @return list<string>
     */
    private function champsManquants(array $charge): array
    {
        $manquants = [];

        foreach (['telephone', 'lieuHabitation'] as $champ) {
            if ('' === trim((string) ($charge[$champ] ?? ''))) {
                $manquants[] = $champ;
            }
        }

        return $manquants;
    }

    /**
     * Le même couple de jetons que la connexion par mot de passe : au-delà de
     * cet endpoint, l'application n'a pas à savoir par quelle porte elle est
     * entrée.
     */
    private function jetonsPour(
        User $compte,
        int $statut,
        JWTTokenManagerInterface $jwt,
        RefreshTokenGeneratorInterface $generateurRefresh,
        RefreshTokenManagerInterface $refreshTokens,
    ): JsonResponse {
        $refresh = $generateurRefresh->createForUserWithTtl(
            $compte,
            (int) $this->getParameter('app.jwt.refresh_ttl'),
        );
        $refreshTokens->save($refresh);

        // La fiche peut manquer : un compte du personnel qui se connecte par
        // Google n'en a pas, et l'application doit pouvoir le constater plutôt
        // que de recevoir une réponse amputée.
        $fiche = $this->clients->findOneByUser($compte);

        return $this->json([
            'token' => $jwt->create($compte),
            'refresh_token' => $refresh->getRefreshToken(),
            'utilisateur' => Vue::utilisateur($compte),
            'client' => null !== $fiche ? Vue::client($fiche) : null,
        ], $statut);
    }
}
