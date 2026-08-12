<?php

namespace App\Controller\Site;

use App\Entity\Periode;
use App\Enum\Pole;
use App\Exception\ChauffeurIndisponibleException;
use App\Exception\DemandeInvalideException;
use App\Exception\VehiculeIndisponibleException;
use App\Form\Site\DemandeCommandeType;
use App\Form\Site\DemandePrestationType;
use App\Form\Site\RechercheDisponibiliteType;
use App\Repository\FormuleRepository;
use App\Repository\VehiculeRepository;
use App\Service\DepotDemandes;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Formulaires publics : commande de courses, demande de prestation,
 * réservation de véhicule.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  POURQUOI DES CONTRÔLEURS, ET NON DES APPELS À L'API
 *
 *  L'API exige un jeton et une fiche client ; un visiteur anonyme n'a ni
 *  l'un ni l'autre. Passer par elle imposerait de délivrer un jeton à qui
 *  n'est pas encore client — c'est-à-dire de créer un compte pour recevoir
 *  une simple demande.
 *
 *  Ces contrôleurs appellent donc directement App\Service\DepotDemandes,
 *  **exactement le même service que les contrôleurs de l'API**. Il n'y a
 *  qu'un seul chemin de création : mêmes tarifs figés, même vérification de
 *  disponibilité, mêmes statuts initiaux. Les dossiers déposés ici sont
 *  indiscernables de ceux déposés depuis l'application mobile, et arrivent
 *  dans le back office au même endroit.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * Trois protections se cumulent sur chaque dépôt :
 *  • le **jeton CSRF**, posé par le composant Formulaire ;
 *  • les **pièges de ProtectionAntiSpamType** — pot de miel et temps de
 *    saisie — contre les robots ordinaires ;
 *  • la **limitation de débit** par adresse IP, seul rempart contre une
 *    campagne délibérée.
 */
#[Route('/demandes', name: 'app_site_demande_')]
class DemandeController extends AbstractController
{
    public function __construct(
        private readonly DepotDemandes $depot,
        private readonly RateLimiterFactory $depotDemandePubliqueLimiter,
        private readonly LoggerInterface $logger,
    ) {
    }

    // -----------------------------------------------------------------
    // Pôle Marché
    // -----------------------------------------------------------------

    #[Route('/commande', name: 'commande', methods: ['GET', 'POST'])]
    public function commande(Request $requete, FormuleRepository $formules): Response
    {
        $form = $this->createForm(DemandeCommandeType::class);
        $form->handleRequest($requete);

        if ($form->isSubmitted() && $form->isValid()) {
            if (null !== $refus = $this->refuserSiTropDeDemandes($requete)) {
                return $refus;
            }

            $donnees = $form->getData();
            $client = $this->clientDeLaDemande($donnees);

            $commande = $this->depot->deposerUneCommande(
                client: $client,
                listeCourses: (string) $donnees['listeCourses'],
                budget: (int) $donnees['budgetConfie'],
                lieuLivraison: (string) $donnees['lieuLivraison'],
                telephone: (string) $donnees['telephone'],
                formule: $donnees['formule'],
            );

            return $this->render('site/demande/confirmation.html.twig', [
                'pole' => 'pole-marche',
                'titre' => 'Votre commande est enregistrée',
                'reference' => 'Commande n° '.$commande->getId(),
                'message' => 'Un collecteur vous appellera au '.$commande->getTelephone()
                    .' pour confirmer la liste et convenir du passage.',
                'details' => [
                    ['libelle' => 'Budget confié', 'valeur' => number_format((int) $commande->getBudgetConfie(), 0, ',', ' ').' FCFA'],
                    ['libelle' => 'Frais de service', 'valeur' => number_format($commande->getFraisService()->getMontant(), 0, ',', ' ').' FCFA'],
                    ['libelle' => 'Livraison', 'valeur' => $commande->getLieuLivraison()],
                ],
                'rappel' => 'Le budget confié reste votre argent : il est dépensé sur justificatifs, '
                    .'et le reliquat vous est rendu à la livraison.',
            ]);
        }

        return $this->render('site/demande/commande.html.twig', [
            'form' => $form,
            'formules' => $formules->findActives(Pole::MARCHE),
        ]);
    }

    // -----------------------------------------------------------------
    // Pôle Prestations
    // -----------------------------------------------------------------

    #[Route('/prestation', name: 'prestation', methods: ['GET', 'POST'])]
    public function prestation(Request $requete, FormuleRepository $formules): Response
    {
        $form = $this->createForm(DemandePrestationType::class);
        $form->handleRequest($requete);

        if ($form->isSubmitted() && $form->isValid()) {
            if (null !== $refus = $this->refuserSiTropDeDemandes($requete)) {
                return $refus;
            }

            $donnees = $form->getData();
            $client = $this->clientDeLaDemande($donnees);

            $prestation = $this->depot->deposerUneDemandeDePrestation(
                client: $client,
                type: $donnees['type'],
                formule: $donnees['formule'],
                dureeSecondes: $donnees['dureeSecondes'] ?? null,
                lieu: $donnees['lieu'] ?? null,
                datePrevue: $donnees['datePrevue'] ?? null,
            );

            return $this->render('site/demande/confirmation.html.twig', [
                'pole' => 'pole-prestation',
                'titre' => 'Votre devis est établi',
                'reference' => 'Devis n° '.$prestation->getId(),
                'message' => 'Nous vous rappelons pour en préciser les détails. '
                    .'Le devis n\'engage à rien tant que vous ne l\'avez pas accepté.',
                'details' => [
                    ['libelle' => 'Prestation', 'valeur' => $prestation->getType()->libelle()],
                    ['libelle' => 'Montant du devis', 'valeur' => number_format($prestation->getMontant(), 0, ',', ' ').' FCFA'],
                    ['libelle' => 'Formule retenue', 'valeur' => $prestation->getTarif()->getLibelle()],
                ],
                'rappel' => 'Ce prix est figé : une évolution ultérieure de notre grille restera sans effet sur votre devis.',
            ]);
        }

        return $this->render('site/demande/prestation.html.twig', [
            'form' => $form,
            'formules' => $formules->findActives(Pole::PRESTATION),
        ]);
    }

    // -----------------------------------------------------------------
    // Pôle Location
    // -----------------------------------------------------------------

    /**
     * Recherche de disponibilité puis dépôt de la demande, sur le même écran :
     * on cherche un créneau, on voit ce qui est libre, on réserve.
     */
    #[Route('/reservation', name: 'reservation', methods: ['GET', 'POST'])]
    public function reservation(
        Request $requete,
        VehiculeRepository $vehicules,
        FormuleRepository $formules,
        RateLimiterFactory $rechercheDisponibiliteLimiter,
    ): Response {
        $recherche = $this->createForm(RechercheDisponibiliteType::class);
        $recherche->handleRequest($requete);

        $periode = null;
        $libres = null;

        if ($recherche->isSubmitted() && $recherche->isValid()) {
            if (!$rechercheDisponibiliteLimiter->create($requete->getClientIp())->consume()->isAccepted()) {
                $this->addFlash('error', 'Trop de recherches en peu de temps. Patientez quelques minutes.');
            } else {
                $donnees = $recherche->getData();
                $periode = new Periode($donnees['du'], $donnees['au']);
                $libres = $this->filtrer(
                    $this->depot->chercherLesVehiculesLibres($periode),
                    $donnees['categorie'] ?? null,
                    $donnees['places'] ?? null,
                );
            }
        }

        // Dépôt de la demande, une fois le véhicule choisi.
        if ($requete->isMethod('POST') && $requete->request->has('reserver')) {
            return $this->deposerLaReservation($requete, $vehicules, $formules);
        }

        return $this->render('site/demande/reservation.html.twig', [
            'recherche' => $recherche,
            'periode' => $periode,
            'vehicules' => $libres,
            'formules' => $formules->findActives(Pole::LOCATION),
        ]);
    }

    private function deposerLaReservation(
        Request $requete,
        VehiculeRepository $vehicules,
        FormuleRepository $formules,
    ): Response {
        if (!$this->isCsrfTokenValid('reserver', (string) $requete->request->get('_token'))) {
            $this->addFlash('error', 'Votre session a expiré. Refaites votre recherche.');

            return $this->redirectToRoute('app_site_demande_reservation');
        }

        if (null !== $refus = $this->refuserSiTropDeDemandes($requete)) {
            return $refus;
        }

        $vehicule = $vehicules->find($requete->request->getInt('vehicule'));
        $formule = $formules->find($requete->request->getInt('formule'));
        $periode = new Periode(
            $this->instant($requete->request->get('du')),
            $this->instant($requete->request->get('au')),
        );

        if (null === $vehicule || null === $formule || !$periode->estComplete()) {
            $this->addFlash('error', 'Votre demande est incomplète. Refaites votre recherche.');

            return $this->redirectToRoute('app_site_demande_reservation');
        }

        // Ce sous-formulaire est lu champ par champ dans la requête, sans
        // passer par le composant Formulaire : la validation ne peut venir que
        // des contraintes de l'entité, que DepotDemandes fait jouer.
        try {
            $client = $this->depot->trouverOuCreerLeClient(
                (string) $requete->request->get('nom', ''),
                (string) $requete->request->get('telephone', ''),
                (string) $requete->request->get('lieu', 'Abidjan'),
                (string) $requete->request->get('email', ''),
            );

            $reservation = $this->depot->deposerUneReservation(
                client: $client,
                vehicule: $vehicule,
                periode: $periode,
                formule: $formule,
                avecChauffeur: $requete->request->getBoolean('avecChauffeur'),
            );
        } catch (VehiculeIndisponibleException|ChauffeurIndisponibleException $indisponible) {
            // Entre la recherche et l'envoi, quelqu'un a pu réserver.
            $this->addFlash('error', $indisponible->getMessage().' Choisissez un autre véhicule ou d\'autres dates.');

            return $this->redirectToRoute('app_site_demande_reservation');
        } catch (DemandeInvalideException $refusee) {
            $this->addFlash('error', $this->premierMotifDe($refusee));

            return $this->redirectToRoute('app_site_demande_reservation');
        }

        return $this->render('site/demande/confirmation.html.twig', [
            'pole' => 'pole-location',
            'titre' => 'Votre demande de réservation est enregistrée',
            'reference' => 'Réservation n° '.$reservation->getId(),
            'message' => 'Nous vous confirmons la disponibilité par téléphone, puis le contrat vous est remis.',
            'details' => [
                ['libelle' => 'Véhicule', 'valeur' => $vehicule->getDesignation()],
                ['libelle' => 'Période', 'valeur' => (string) $reservation->getPeriode()],
                ['libelle' => 'Montant', 'valeur' => number_format($reservation->getMontant(), 0, ',', ' ').' FCFA'],
            ],
            'rappel' => 'Votre demande n\'immobilise pas encore le véhicule : c\'est notre confirmation qui l\'engage.',
        ]);
    }

    // -----------------------------------------------------------------
    // Outils
    // -----------------------------------------------------------------

    /**
     * Limitation de débit par adresse IP.
     *
     * Placée **après** la validation du formulaire : un visiteur qui corrige
     * une faute de frappe ne doit pas consommer son quota. Ce qui est compté,
     * ce sont les demandes réellement déposées.
     */
    private function refuserSiTropDeDemandes(Request $requete): ?Response
    {
        $limite = $this->depotDemandePubliqueLimiter->create($requete->getClientIp())->consume();

        if ($limite->isAccepted()) {
            return null;
        }

        $this->logger->warning('Dépôt public refusé — quota atteint pour {ip}.', [
            'ip' => $requete->getClientIp(),
        ]);

        return $this->render('site/demande/trop_de_demandes.html.twig', [
            'reprise' => $limite->getRetryAfter(),
        ], new Response('', Response::HTTP_TOO_MANY_REQUESTS));
    }

    /**
     * Le premier motif de refus, en clair.
     *
     * Un seul suffit ici : le sous-formulaire de réservation ne compte que
     * quatre champs, et le visiteur les a tous sous les yeux.
     */
    private function premierMotifDe(DemandeInvalideException $refusee): string
    {
        foreach ($refusee->violations() as $violation) {
            return (string) $violation->getMessage();
        }

        return 'Votre demande est incomplète. Refaites votre recherche.';
    }

    /**
     * @param array<string, mixed> $donnees
     */
    private function clientDeLaDemande(array $donnees): \App\Entity\Client
    {
        return $this->depot->trouverOuCreerLeClient(
            (string) $donnees['nom'],
            (string) $donnees['telephone'],
            (string) ($donnees['lieuLivraison'] ?? $donnees['lieu'] ?? 'Abidjan'),
            isset($donnees['email']) ? (string) $donnees['email'] : null,
        );
    }

    /**
     * @param list<\App\Entity\Vehicule> $vehicules
     *
     * @return list<\App\Entity\Vehicule>
     */
    private function filtrer(array $vehicules, mixed $categorie, ?int $places): array
    {
        return array_values(array_filter($vehicules, static function ($vehicule) use ($categorie, $places): bool {
            if (null !== $categorie && $vehicule->getCategorie() !== $categorie) {
                return false;
            }

            return null === $places || (int) $vehicule->getNombrePlaces() >= $places;
        }));
    }

    private function instant(mixed $valeur): ?\DateTimeImmutable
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
