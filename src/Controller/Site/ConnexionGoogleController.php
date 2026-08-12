<?php

namespace App\Controller\Site;

use App\Exception\ConnexionGoogleException;
use App\Exception\InscriptionRefuseeException;
use App\Form\Site\CompletionProfilGoogleType;
use App\Security\Google\ClientOAuthGoogle;
use App\Security\Google\ConfigurationGoogle;
use App\Security\Google\IdentiteGoogle;
use App\Security\Google\VerificateurJetonGoogle;
use App\Service\ConnexionGoogle;
use App\Service\InscriptionClient;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Connexion et inscription par compte Google.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  LE PARCOURS, EN TROIS TEMPS
 *
 *   1. `/connexion/google` — on tire deux secrets à usage unique (`state` et
 *      le vérificateur PKCE), on les dépose en session, et on envoie le
 *      visiteur choisir son compte chez Google.
 *
 *   2. `/connexion/google/retour` — Google renvoie un code. On exige le même
 *      `state` qu'à l'aller, on échange le code contre un jeton d'identité, on
 *      le vérifie, puis :
 *        • compte connu  → session ouverte, c'est fini ;
 *        • inconnu       → l'identité est mise en session et on demande les
 *                          deux renseignements que Google ne donne pas.
 *
 *   3. `/inscription/google` — téléphone et lieu d'habitation, puis création
 *      du compte et de sa fiche, et connexion.
 *
 *  Les deux premières étapes ne créent **rien** en base. Tant que le
 *  formulaire de la troisième n'est pas envoyé, un visiteur qui abandonne ne
 *  laisse qu'une entrée de session, qui expirera.
 * ═════════════════════════════════════════════════════════════════════════
 *
 *  CE QUI EST DÉPOSÉ EN SESSION, ET POURQUOI SI PEU
 *
 *  L'identité mise en session à l'étape 2 est celle que Google a **signée**,
 *  pas celle que le navigateur affirme : le formulaire de l'étape 3 ne peut
 *  donc pas la modifier. Il n'y transmet que le téléphone, le lieu et une
 *  raison sociale éventuelle. C'est ce qui interdit de s'inscrire sous
 *  l'adresse d'autrui en retouchant un champ caché.
 *
 *  Elle est en outre **périssable** : au-delà de PEREMPTION_IDENTITE, la
 *  reprise est refusée et il faut repasser par Google. Une session oubliée
 *  sur un poste partagé ne doit pas permettre d'ouvrir un compte le
 *  lendemain.
 * ═════════════════════════════════════════════════════════════════════════
 */
class ConnexionGoogleController extends AbstractController
{
    private const SESSION_ETAT = 'google.etat';
    private const SESSION_VERIFICATEUR = 'google.verificateur';
    private const SESSION_IDENTITE = 'google.identite';

    /**
     * Durée pendant laquelle une identité Google vérifiée peut servir à
     * terminer une inscription. Large pour qui remplit deux champs, courte au
     * regard d'une session abandonnée.
     */
    private const PEREMPTION_IDENTITE = 900;

    public function __construct(
        private readonly ConfigurationGoogle $configuration,
        private readonly ClientOAuthGoogle $oauth,
        private readonly VerificateurJetonGoogle $verificateur,
        private readonly ConnexionGoogle $connexion,
        private readonly RateLimiterFactory $connexionGoogleLimiter,
        private readonly LoggerInterface $logger,
    ) {
    }

    // -----------------------------------------------------------------
    //  1. Le départ
    // -----------------------------------------------------------------

    #[Route('/connexion/google', name: 'app_google_demarrer', methods: ['GET'])]
    public function demarrer(Request $requete): Response
    {
        if (null !== $reponse = $this->refuserSiIndisponible($requete)) {
            return $reponse;
        }

        $session = $requete->getSession();
        $etat = ClientOAuthGoogle::etat();
        $verificateur = ClientOAuthGoogle::verificateur();

        $session->set(self::SESSION_ETAT, $etat);
        $session->set(self::SESSION_VERIFICATEUR, $verificateur);

        return $this->redirect($this->oauth->urlDAutorisation($this->urlDeRetour(), $etat, $verificateur));
    }

    // -----------------------------------------------------------------
    //  2. Le retour
    // -----------------------------------------------------------------

    #[Route('/connexion/google/retour', name: 'app_google_retour', methods: ['GET'])]
    public function retour(Request $requete, Security $securite): Response
    {
        if (null !== $reponse = $this->refuserSiIndisponible($requete)) {
            return $reponse;
        }

        $session = $requete->getSession();

        // Les deux secrets ne servent qu'une fois : ils sont retirés avant
        // tout traitement, y compris en cas d'échec. Sans cela, un `state`
        // resté en session autoriserait un second passage.
        $etatAttendu = (string) $session->remove(self::SESSION_ETAT);
        $verificateur = (string) $session->remove(self::SESSION_VERIFICATEUR);

        if ('' !== (string) $requete->query->get('error', '')) {
            // Le visiteur a refusé l'autorisation, ou fermé la fenêtre.
            $this->addFlash('error', 'La connexion avec Google a été interrompue.');

            return $this->redirectToRoute('app_connexion');
        }

        $etatRecu = (string) $requete->query->get('state', '');
        $code = (string) $requete->query->get('code', '');

        if ('' === $etatAttendu || '' === $etatRecu || !hash_equals($etatAttendu, $etatRecu)) {
            $this->logger->warning('Retour Google refusé : « state » absent ou discordant.');

            return $this->echouer('Votre session a expiré. Recommencez la connexion.');
        }

        if ('' === $code) {
            return $this->echouer('Google n\'a transmis aucun code d\'autorisation.');
        }

        try {
            $identite = $this->verificateur->verifier(
                $this->oauth->echangerLeCode($code, $this->urlDeRetour(), $verificateur),
            );

            $compte = $this->connexion->compteExistantPour($identite);
        } catch (ConnexionGoogleException $refus) {
            $this->logger->warning('Connexion Google refusée : {motif}', ['motif' => $refus->getMessage()]);

            return $this->echouer($refus->motifPublic());
        }

        if (null !== $compte) {
            $this->addFlash('success', sprintf('Bonjour %s.', $compte->getPrenom()));

            // La réponse rendue est celle d'App\Security\RedirectionApresConnexion,
            // le gestionnaire du pare-feu : la connexion par Google aboutit
            // donc exactement au même endroit que celle par mot de passe.
            return $securite->login($compte, 'form_login', 'main')
                ?? $this->redirectToRoute('app_espace_client');
        }

        // Compte inconnu : l'identité attend le temps de deux questions.
        $session->set(self::SESSION_IDENTITE, [
            'sub' => $identite->sub,
            'email' => $identite->email,
            'prenom' => $identite->prenom,
            'nom' => $identite->nom,
            'jusqua' => time() + self::PEREMPTION_IDENTITE,
        ]);

        return $this->redirectToRoute('app_google_completer');
    }

    // -----------------------------------------------------------------
    //  3. Les deux questions que Google ne sait pas poser
    // -----------------------------------------------------------------

    #[Route('/inscription/google', name: 'app_google_completer', methods: ['GET', 'POST'])]
    public function completer(
        Request $requete,
        Security $securite,
        InscriptionClient $inscription,
    ): Response {
        $identite = $this->identiteEnAttente($requete->getSession());

        if (null === $identite) {
            $this->addFlash('error', 'Votre inscription a expiré. Recommencez la connexion avec Google.');

            return $this->redirectToRoute('app_site_inscription');
        }

        $form = $this->createForm(CompletionProfilGoogleType::class);
        $form->handleRequest($requete);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $client = $inscription->inscrireParGoogle($identite, $form->getData());
            } catch (InscriptionRefuseeException $refusee) {
                // L'adresse ou le compte Google a été pris entre-temps — ou la
                // fiche est refusée par une contrainte que le formulaire ne
                // porte pas. Le motif est affiché ; l'identité reste en
                // session, le visiteur peut corriger.
                $this->addFlash('error', $refusee->getMessage());

                return $this->render('site/google_completer.html.twig', [
                    'form' => $form,
                    'identite' => $identite,
                ], new Response('', Response::HTTP_UNPROCESSABLE_ENTITY));
            }

            $requete->getSession()->remove(self::SESSION_IDENTITE);

            $this->addFlash('success', sprintf('Bienvenue %s. Votre compte est créé.', $identite->prenom));

            return $securite->login($client->getUser(), 'form_login', 'main')
                ?? $this->redirectToRoute('app_espace_client');
        }

        return $this->render('site/google_completer.html.twig', [
            'form' => $form,
            'identite' => $identite,
        ]);
    }

    // -----------------------------------------------------------------
    //  Outils
    // -----------------------------------------------------------------

    /**
     * L'identité Google déposée à l'étape 2, si elle est encore fraîche.
     */
    private function identiteEnAttente(SessionInterface $session): ?IdentiteGoogle
    {
        $depot = $session->get(self::SESSION_IDENTITE);

        if (!is_array($depot) || (int) ($depot['jusqua'] ?? 0) < time()) {
            $session->remove(self::SESSION_IDENTITE);

            return null;
        }

        return new IdentiteGoogle(
            sub: (string) $depot['sub'],
            email: (string) $depot['email'],
            prenom: (string) $depot['prenom'],
            nom: (string) $depot['nom'],
        );
    }

    /**
     * URL de retour, absolue.
     *
     * Elle doit correspondre **au caractère près** à l'URI de redirection
     * déclarée dans la console Google : c'est Google qui compare, et il refuse
     * sans indulgence. Voir docs/connexion-google.md.
     */
    private function urlDeRetour(): string
    {
        return $this->generateUrl('app_google_retour', [], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * Refuse d'emblée quand la connexion par Google ne peut pas fonctionner :
     * identifiants absents, visiteur déjà connecté, ou trop de tentatives.
     */
    private function refuserSiIndisponible(Request $requete): ?Response
    {
        if (!$this->configuration->estConfiguree()) {
            // Aucun bouton ne mène ici dans ce cas ; on y arrive par une URL
            // écrite à la main. Un 404 dit la vérité : la fonctionnalité
            // n'existe pas sur cette installation.
            throw $this->createNotFoundException('La connexion par Google n\'est pas configurée.');
        }

        if (null !== $this->getUser()) {
            return $this->redirectToRoute('app_espace_client');
        }

        if (!$this->connexionGoogleLimiter->create($requete->getClientIp())->consume()->isAccepted()) {
            $this->logger->warning('Connexion Google refusée — quota atteint pour {ip}.', [
                'ip' => $requete->getClientIp(),
            ]);

            $this->addFlash('error', 'Trop de tentatives de connexion. Patientez quelques minutes.');

            return $this->redirectToRoute('app_connexion');
        }

        return null;
    }

    /**
     * Un échec renvoie toujours au formulaire de connexion, avec le motif
     * public : le visiteur y trouve l'autre façon d'entrer.
     */
    private function echouer(string $motif): Response
    {
        $this->addFlash('error', $motif);

        return $this->redirectToRoute('app_connexion');
    }
}
