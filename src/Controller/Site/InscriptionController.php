<?php

namespace App\Controller\Site;

use App\Exception\InscriptionRefuseeException;
use App\Form\Site\InscriptionType;
use App\Service\InscriptionClient;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Création d'un compte client depuis le site public.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  LE MÊME SERVICE QUE L'API, POUR LA MÊME RAISON QUE LES DEMANDES
 *
 *  L'application mobile inscrit déjà ses clients par
 *  POST /api/auth/inscription. Ce contrôleur n'ouvre pas un second chemin :
 *  il appelle App\Service\InscriptionClient, **exactement le service
 *  qu'appelle l'API**. Compte et fiche naissent donc dans la même
 *  transaction, avec le même rôle unique et le même seuil de mot de passe,
 *  qu'on s'inscrive depuis un téléphone ou depuis le site.
 *
 *  Même parti pris que App\Controller\Site\DemandeController, et pour le
 *  même motif : un visiteur anonyme n'a pas de jeton, il ne peut donc pas
 *  passer par l'API — mais il doit aboutir au même résultat.
 * ─────────────────────────────────────────────────────────────────────────
 *
 *  CE QUE L'INSCRIPTION NE FAIT PAS : RÉCUPÉRER UNE FICHE EXISTANTE
 *
 *  On peut commander sans compte ; une fiche client est alors créée à partir
 *  du numéro de téléphone (voir DepotDemandes::trouverOuCreerLeClient). Il
 *  serait tentant, à l'inscription, de rattacher le nouveau compte à cette
 *  fiche pour que le visiteur y retrouve ses commandes passées.
 *
 *  C'est refusé, et délibérément. Le rapprochement par téléphone est admis
 *  pour *déposer* une demande précisément parce qu'il ne divulgue rien ;
 *  s'en servir pour ouvrir un compte inverserait la règle — il suffirait de
 *  connaître le numéro d'un tiers pour lire ses dossiers, ses montants et
 *  son adresse. L'inscription crée donc sa propre fiche, comme le fait
 *  l'API. Rattacher un historique antérieur est un acte d'agence, qui se
 *  fait depuis le back office après vérification de l'identité.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * Trois protections, les mêmes que sur les formulaires de demande : jeton
 * CSRF posé par le composant Formulaire, pièges de ProtectionAntiSpamType, et
 * limitation de débit par adresse IP.
 */
#[Route('/inscription', name: 'app_site_inscription')]
class InscriptionController extends AbstractController
{
    public function __construct(
        private readonly InscriptionClient $inscription,
        private readonly RateLimiterFactory $inscriptionPubliqueLimiter,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('', name: '', methods: ['GET', 'POST'])]
    public function inscription(Request $requete, Security $securite): Response
    {
        // Quelqu'un de déjà connecté n'a pas de compte à créer.
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('app_espace_client');
        }

        $form = $this->createForm(InscriptionType::class);
        $form->handleRequest($requete);

        if ($form->isSubmitted() && $form->isValid()) {
            if (null !== $refus = $this->refuserSiTropDInscriptions($requete)) {
                return $refus;
            }

            try {
                $client = $this->inscription->inscrire($form->getData());
            } catch (InscriptionRefuseeException $refusee) {
                $this->reporterLeRefusSurLeFormulaire($form, $refusee);

                return $this->rendre($form, Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            // Inscription et connexion en un seul geste, comme le fait l'API
            // en délivrant ses jetons : faire ressaisir un mot de passe à qui
            // vient de le choisir n'apporte rien.
            $securite->login($client->getUser(), 'form_login', 'main');

            $this->addFlash(
                'success',
                sprintf('Bienvenue %s. Votre compte est créé.', $client->getUser()->getPrenom()),
            );

            return $this->redirectToRoute('app_espace_client');
        }

        return $this->rendre($form);
    }

    private function rendre(FormInterface $form, int $statut = Response::HTTP_OK): Response
    {
        return $this->render('site/inscription.html.twig', ['form' => $form], new Response('', $statut));
    }

    /**
     * Reporte sous le bon champ le refus prononcé par le service.
     *
     * Le formulaire a déjà validé ce qu'il pouvait ; ce qui remonte ici, ce
     * sont les contrôles que lui seul ne pouvait pas faire — l'unicité de
     * l'adresse au premier chef. Le champ visé n'existe pas toujours dans le
     * formulaire (une violation peut porter sur `telephones[0].numero`) :
     * l'erreur est alors posée sur le formulaire entier plutôt que perdue.
     */
    private function reporterLeRefusSurLeFormulaire(FormInterface $form, InscriptionRefuseeException $refusee): void
    {
        foreach ($refusee->getDetails() as $detail) {
            $champ = $this->champCorrespondant($form, $detail['champ']);

            ($champ ?? $form)->addError(new FormError($detail['message']));
        }

        if ([] === $refusee->getDetails()) {
            $form->addError(new FormError($refusee->getMessage()));
        }
    }

    /**
     * Le champ de formulaire visé par un nom de propriété, s'il existe.
     *
     * Le mot de passe est saisi deux fois : l'erreur se pose sur la première
     * case, celle que le visiteur lit en premier.
     */
    private function champCorrespondant(FormInterface $form, string $propriete): ?FormInterface
    {
        if ('motDePasse' === $propriete) {
            return $form->get('motDePasse')->get('first');
        }

        // « nom » vaut pour le compte comme pour la fiche client, dont le nom
        // est alimenté par la raison sociale quand elle est renseignée.
        return $form->has($propriete) ? $form->get($propriete) : null;
    }

    /**
     * Limitation de débit par adresse IP.
     *
     * Placée **après** la validation du formulaire, comme sur les dépôts de
     * demande : une faute de frappe corrigée ne doit pas consommer le quota.
     * Ce qui est compté, ce sont les inscriptions réellement tentées.
     */
    private function refuserSiTropDInscriptions(Request $requete): ?Response
    {
        $limite = $this->inscriptionPubliqueLimiter->create($requete->getClientIp())->consume();

        if ($limite->isAccepted()) {
            return null;
        }

        $this->logger->warning('Inscription refusée — quota atteint pour {ip}.', [
            'ip' => $requete->getClientIp(),
        ]);

        return $this->render('site/demande/trop_de_demandes.html.twig', [
            'reprise' => $limite->getRetryAfter(),
        ], new Response('', Response::HTTP_TOO_MANY_REQUESTS));
    }
}
