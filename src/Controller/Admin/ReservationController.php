<?php

namespace App\Controller\Admin;

use App\Entity\Formule;
use App\Entity\Periode;
use App\Entity\Reservation;
use App\Entity\Vehicule;
use App\Enum\EtatVehicule;
use App\Enum\StatutReservation;
use App\Exception\ChauffeurIndisponibleException;
use App\Exception\VehiculeIndisponibleException;
use App\Form\AffectationChauffeurType;
use App\Form\ReservationType;
use App\Form\RetenueCautionType;
use App\Repository\DocumentCommercialRepository;
use App\Repository\ReservationRepository;
use App\Repository\VehiculeRepository;
use App\Security\Permission;
use App\Service\CalendrierParc;
use App\Service\Tarificateur;
use App\Service\VerificateurDisponibilite;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Workflow\TransitionBlocker;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Réservations du pôle Location : demande, confirmation, départ et retour du
 * véhicule.
 *
 * Aucun changement de statut n'est écrit directement : tout passe par la
 * machine à états `reservation`, qui refuse les enchaînements interdits,
 * applique les habilitations et — par TransitionReservationGuard — interdit de
 * confirmer une réservation sur un créneau déjà pris.
 *
 * La disponibilité est en outre vérifiée à la saisie, pour refuser tout de
 * suite une demande vouée à l'échec plutôt qu'à la confirmation.
 */
#[Route('/admin/reservations')]
#[IsGranted(Permission::RESERVATION_VIEW)]
class ReservationController extends AbstractController
{
    /**
     * Nombre de journées affichées par défaut sur le calendrier : deux
     * semaines tiennent à l'écran sans défilement horizontal.
     */
    private const JOURS_CALENDRIER = 14;

    private const JOURS_CALENDRIER_MAX = 60;

    public function __construct(
        private readonly WorkflowInterface $reservationStateMachine,
        private readonly Tarificateur $tarificateur,
        private readonly VerificateurDisponibilite $disponibilite,
        private readonly DocumentCommercialRepository $documents,
    ) {
    }

    #[Route('', name: 'app_admin_reservation_index', methods: ['GET'])]
    public function index(
        Request $request,
        ReservationRepository $repository,
        VehiculeRepository $vehicules,
    ): Response {
        $statut = StatutReservation::tryFrom((string) $request->query->get('statut', ''));
        $vehicule = $this->vehiculeDemande($request, $vehicules);

        return $this->render('admin/reservation/index.html.twig', [
            'reservations' => $repository->findPourSuivi($statut, $vehicule),
            'statuts' => StatutReservation::cases(),
            'vehicules' => $vehicules->findPourAdministration(),
            'statutFiltre' => $statut,
            'vehiculeFiltre' => $vehicule,
            'repartition' => $repository->compterParStatut(),
        ]);
    }

    /**
     * Calendrier des disponibilités du parc : une ligne par véhicule, une
     * colonne par journée.
     */
    #[Route('/calendrier', name: 'app_admin_reservation_calendrier', methods: ['GET'])]
    public function calendrier(
        Request $request,
        ReservationRepository $repository,
        VehiculeRepository $vehicules,
        CalendrierParc $calendrier,
    ): Response {
        $debut = $this->jourDemande($request);
        $jours = min(
            self::JOURS_CALENDRIER_MAX,
            max(1, $request->query->getInt('jours', self::JOURS_CALENDRIER)),
        );
        $fenetre = Periode::journees($debut, $debut->modify(sprintf('+%d days', $jours - 1)));

        return $this->render('admin/reservation/calendrier.html.twig', [
            'lignes' => $calendrier->construire(
                $vehicules->findPourAdministration(),
                $repository->findPourCalendrier($fenetre),
                $fenetre,
            ),
            'jours' => $calendrier->jours($fenetre),
            'fenetre' => $fenetre,
            'debut' => $debut,
            'nombreDeJours' => $jours,
            'precedent' => $debut->modify(sprintf('-%d days', $jours)),
            'suivant' => $debut->modify(sprintf('+%d days', $jours)),
            'aujourdhui' => (new \DateTimeImmutable())->setTime(0, 0),
        ]);
    }

    #[Route('/nouvelle', name: 'app_admin_reservation_new', methods: ['GET', 'POST'])]
    #[IsGranted(Permission::RESERVATION_CREATE)]
    public function new(Request $request, ReservationRepository $repository): Response
    {
        $reservation = new Reservation();
        $form = $this->createForm(ReservationType::class, $reservation);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Refus immédiat plutôt qu'à la confirmation : inutile
            // d'enregistrer une demande que le créneau condamne déjà.
            try {
                $this->disponibilite->verifierReservation($reservation);
                $this->disponibilite->verifierChauffeurDeLaReservation($reservation);
            } catch (VehiculeIndisponibleException|ChauffeurIndisponibleException $indisponible) {
                $this->addFlash('error', $indisponible->getMessage());

                return $this->render('admin/reservation/form.html.twig', [
                    'form' => $form,
                    'reservation' => $reservation,
                    'titre' => 'Nouvelle réservation',
                ]);
            }

            $this->appliquerTarif($reservation, $form->get('formule')->getData());
            $repository->save($reservation);

            $this->addFlash('success', sprintf(
                'Réservation n°%d enregistrée : %s, %s FCFA.',
                $reservation->getId(),
                $reservation->getPeriode(),
                number_format($reservation->getMontant(), 0, ',', ' '),
            ));

            $this->signalerLesDemandesConcurrentes($reservation);

            return $this->redirectToRoute('app_admin_reservation_show', ['id' => $reservation->getId()]);
        }

        return $this->render('admin/reservation/form.html.twig', [
            'form' => $form,
            'reservation' => $reservation,
            'titre' => 'Nouvelle réservation',
        ]);
    }

    #[Route('/{id}', name: 'app_admin_reservation_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(Reservation $reservation): Response
    {
        $vehicule = $reservation->getVehicule();

        return $this->render('admin/reservation/show.html.twig', [
            'reservation' => $reservation,
            'transitions' => $this->reservationStateMachine->getEnabledTransitions($reservation),
            'conflits' => null !== $vehicule
                ? $this->disponibilite->conflits($vehicule, $reservation->getPeriode(), $reservation)
                : [],
            'concurrentes' => null !== $vehicule
                ? $this->disponibilite->demandesConcurrentes($vehicule, $reservation->getPeriode(), $reservation)
                : [],
            'formChauffeur' => $this->createForm(AffectationChauffeurType::class, $reservation, [
                'action' => $this->generateUrl('app_admin_reservation_chauffeur', ['id' => $reservation->getId()]),
                'chauffeurs' => $reservation->isAvecChauffeur() ? $this->chauffeursDisponibles($reservation) : [],
            ])->createView(),
            'formRetenue' => $this->createForm(RetenueCautionType::class, null, [
                'action' => $this->generateUrl('app_admin_reservation_caution_retenir', ['id' => $reservation->getId()]),
                'caution' => (int) $reservation->getCaution()->getMontant(),
            ])->createView(),
            'cautionSoldable' => $reservation->cautionEstSoldable(),
            'documents' => $this->documents->findPourReglable($reservation),
        ]);
    }

    /**
     * Modification de la demande. Fermée dès la confirmation : le véhicule est
     * alors engagé auprès du client, et déplacer les dates reviendrait à
     * réserver de nouveau.
     */
    #[Route('/{id}/modifier', name: 'app_admin_reservation_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    #[IsGranted(Permission::RESERVATION_CREATE)]
    public function edit(Request $request, Reservation $reservation, ReservationRepository $repository): Response
    {
        if (StatutReservation::DEMANDE !== $reservation->getStatut()) {
            $this->addFlash('error', sprintf(
                'La réservation n\'est plus modifiable : elle est au statut « %s ».',
                $reservation->getStatut()->libelle(),
            ));

            return $this->redirectToRoute('app_admin_reservation_show', ['id' => $reservation->getId()]);
        }

        $form = $this->createForm(ReservationType::class, $reservation);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                // La réservation s'exclut elle-même : elle ne peut pas entrer
                // en conflit avec sa propre période.
                $this->disponibilite->verifierReservation($reservation);
                $this->disponibilite->verifierChauffeurDeLaReservation($reservation);
            } catch (VehiculeIndisponibleException|ChauffeurIndisponibleException $indisponible) {
                $this->addFlash('error', $indisponible->getMessage());

                return $this->render('admin/reservation/form.html.twig', [
                    'form' => $form,
                    'reservation' => $reservation,
                    'titre' => sprintf('Modifier la réservation n°%d', $reservation->getId()),
                ]);
            }

            // Le tarif est recalculé : la durée ou la formule ont pu changer.
            $this->appliquerTarif($reservation, $form->get('formule')->getData());
            $repository->save($reservation);

            $this->addFlash('success', sprintf(
                'Réservation mise à jour : %s FCFA.',
                number_format($reservation->getMontant(), 0, ',', ' '),
            ));

            return $this->redirectToRoute('app_admin_reservation_show', ['id' => $reservation->getId()]);
        }

        return $this->render('admin/reservation/form.html.twig', [
            'form' => $form,
            'reservation' => $reservation,
            'titre' => sprintf('Modifier la réservation n°%d', $reservation->getId()),
        ]);
    }

    /**
     * Affectation ou remplacement du chauffeur, possible après confirmation :
     * la demande est souvent prise sans savoir qui conduira.
     *
     * La disponibilité du chauffeur sur la période est vérifiée ici, comme
     * celle du véhicule l'est à la réservation : nul ne conduit deux véhicules
     * à la fois.
     */
    #[Route('/{id}/chauffeur', name: 'app_admin_reservation_chauffeur', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted(Permission::RESERVATION_VALIDATE)]
    public function affecterChauffeur(
        Request $request,
        Reservation $reservation,
        ReservationRepository $repository,
    ): Response {
        $retour = $this->redirectToRoute('app_admin_reservation_show', ['id' => $reservation->getId()]);

        if (!$reservation->isAvecChauffeur()) {
            $this->addFlash('error', 'Cette location est sans chauffeur : aucune affectation n\'est possible.');

            return $retour;
        }

        $precedent = $reservation->getChauffeur();
        $form = $this->createForm(AffectationChauffeurType::class, $reservation, [
            'chauffeurs' => $this->chauffeursDisponibles($reservation),
        ]);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('error', $this->premiereErreur($form) ?? 'Le chauffeur n\'a pas pu être affecté.');

            return $retour;
        }

        // La liste proposée a pu vieillir entre l'affichage et l'envoi : on
        // revérifie avant d'écrire.
        try {
            $this->disponibilite->verifierChauffeurDeLaReservation($reservation);
        } catch (ChauffeurIndisponibleException $indisponible) {
            $reservation->setChauffeur($precedent);
            $this->addFlash('error', $indisponible->getMessage());

            return $retour;
        }

        $repository->save($reservation);
        $this->addFlash('success', sprintf(
            null === $precedent ? 'Réservation confiée à %s.' : 'Chauffeur remplacé : %s prend la course.',
            $reservation->getChauffeur()?->getNomComplet(),
        ));

        return $retour;
    }

    /**
     * Retrait du chauffeur affecté — un remplacement sans successeur immédiat.
     * Refusé sur une location déjà partie : le véhicule roule avec quelqu'un.
     */
    #[Route(
        '/{id}/chauffeur/retirer',
        name: 'app_admin_reservation_chauffeur_retirer',
        requirements: ['id' => '\d+'],
        methods: ['POST'],
    )]
    #[IsGranted(Permission::RESERVATION_VALIDATE)]
    public function retirerChauffeur(
        Request $request,
        Reservation $reservation,
        ReservationRepository $repository,
    ): Response {
        $retour = $this->redirectToRoute('app_admin_reservation_show', ['id' => $reservation->getId()]);

        if (!$this->isCsrfTokenValid('chauffeur'.$reservation->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide : aucune modification effectuée.');

            return $retour;
        }

        if (StatutReservation::EN_COURS === $reservation->getStatut()) {
            $this->addFlash('error', 'Le véhicule est en course : le chauffeur ne peut pas être retiré.');

            return $retour;
        }

        $ancien = $reservation->getChauffeur()?->getNomComplet();
        $reservation->setChauffeur(null);
        $repository->save($reservation);

        $this->addFlash('success', sprintf('%s n\'est plus affecté à cette réservation.', $ancien ?? 'Le chauffeur'));

        return $retour;
    }

    /**
     * Contrat de location, prêt à imprimer et à signer.
     *
     * Il n'est pas stocké : c'est la restitution en clair des données de la
     * réservation à un instant donné. Le rééditer après une modification
     * produit un contrat à jour, et le numéro — dérivé de l'identifiant et de
     * l'année — reste le même.
     */
    #[Route('/{id}/contrat', name: 'app_admin_reservation_contrat', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function contrat(Reservation $reservation): Response
    {
        // Une simple demande n'engage encore personne : il n'y a rien à
        // signer tant que l'agence n'a pas confirmé.
        if (StatutReservation::DEMANDE === $reservation->getStatut()) {
            $this->addFlash('error', 'Le contrat ne peut être édité qu\'une fois la réservation confirmée.');

            return $this->redirectToRoute('app_admin_reservation_show', ['id' => $reservation->getId()]);
        }

        if (StatutReservation::ANNULEE === $reservation->getStatut()) {
            $this->addFlash('error', 'Cette réservation est annulée : son contrat n\'a plus lieu d\'être.');

            return $this->redirectToRoute('app_admin_reservation_show', ['id' => $reservation->getId()]);
        }

        return $this->render('admin/reservation/contrat.html.twig', [
            'reservation' => $reservation,
            'editeLe' => new \DateTimeImmutable(),
        ]);
    }

    /**
     * Restitution de la caution : le cas nominal, véhicule rendu en état.
     */
    #[Route(
        '/{id}/caution/restituer',
        name: 'app_admin_reservation_caution_restituer',
        requirements: ['id' => '\d+'],
        methods: ['POST'],
    )]
    #[IsGranted(Permission::RESERVATION_VALIDATE)]
    public function restituerCaution(
        Request $request,
        Reservation $reservation,
        ReservationRepository $repository,
    ): Response {
        $retour = $this->redirectToRoute('app_admin_reservation_show', ['id' => $reservation->getId()]);

        if (!$this->isCsrfTokenValid('caution'.$reservation->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide : aucune modification effectuée.');

            return $retour;
        }

        if (null !== $refus = $this->motifDeRefusDeReglement($reservation)) {
            $this->addFlash('error', $refus);

            return $retour;
        }

        $reservation->restituerCaution();
        $repository->save($reservation);

        $this->addFlash('success', sprintf(
            'Caution de %s FCFA restituée au client.',
            number_format((int) $reservation->getCaution()->getMontant(), 0, ',', ' '),
        ));

        return $retour;
    }

    /**
     * Retenue de tout ou partie de la caution, motif à l'appui.
     */
    #[Route(
        '/{id}/caution/retenir',
        name: 'app_admin_reservation_caution_retenir',
        requirements: ['id' => '\d+'],
        methods: ['POST'],
    )]
    #[IsGranted(Permission::RESERVATION_VALIDATE)]
    public function retenirCaution(
        Request $request,
        Reservation $reservation,
        ReservationRepository $repository,
    ): Response {
        $retour = $this->redirectToRoute('app_admin_reservation_show', ['id' => $reservation->getId()]);

        if (null !== $refus = $this->motifDeRefusDeReglement($reservation)) {
            $this->addFlash('error', $refus);

            return $retour;
        }

        $form = $this->createForm(RetenueCautionType::class, null, [
            'caution' => (int) $reservation->getCaution()->getMontant(),
        ]);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('error', $this->premiereErreur($form) ?? 'La retenue n\'a pas pu être enregistrée.');

            return $retour;
        }

        $reservation->retenirCaution(
            (int) $form->get('montantRetenu')->getData(),
            (string) $form->get('motif')->getData(),
        );
        $repository->save($reservation);

        $caution = $reservation->getCaution();
        $this->addFlash('success', sprintf(
            'Caution : %s FCFA retenus%s. Motif : %s.',
            number_format((int) $caution->getMontantRetenu(), 0, ',', ' '),
            $caution->estPartielle()
                ? sprintf(', %s FCFA restitués', number_format($caution->montantRestitue(), 0, ',', ' '))
                : ' en totalité',
            $caution->getMotif(),
        ));

        return $retour;
    }

    /**
     * Une caution ne se solde qu'une fois : ni avant la clôture de la
     * location, ni deux fois.
     */
    private function motifDeRefusDeReglement(Reservation $reservation): ?string
    {
        $caution = $reservation->getCaution();

        if (!$caution->estDemandee()) {
            return 'Aucune caution n\'a été consignée pour cette réservation.';
        }

        if ($caution->estReglee()) {
            return sprintf('La caution a déjà été réglée : %s.', $caution);
        }

        if (!$reservation->getStatut()->estFinal()) {
            return sprintf(
                'La caution ne peut être réglée qu\'une fois la location close : elle est au statut « %s ».',
                $reservation->getStatut()->libelle(),
            );
        }

        return null;
    }

    /**
     * @return list<\App\Entity\Agent>
     */
    private function chauffeursDisponibles(Reservation $reservation): array
    {
        $libres = $this->disponibilite->chauffeursDisponibles($reservation->getPeriode(), $reservation);
        $actuel = $reservation->getChauffeur();

        // Le chauffeur déjà affecté reste proposé : la liste doit pouvoir
        // afficher la valeur courante du champ, même s'il vient de passer en
        // congé.
        if (null !== $actuel && !in_array($actuel, $libres, true)) {
            array_unshift($libres, $actuel);
        }

        return $libres;
    }

    #[Route(
        '/{id}/transition/{transition}',
        name: 'app_admin_reservation_transition',
        requirements: ['id' => '\d+', 'transition' => '[a-z_]+'],
        methods: ['POST'],
    )]
    public function transition(
        Request $request,
        Reservation $reservation,
        string $transition,
        ReservationRepository $repository,
    ): Response {
        if (!$this->isCsrfTokenValid('transition'.$reservation->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide : aucune modification effectuée.');

            return $this->redirectToRoute('app_admin_reservation_show', ['id' => $reservation->getId()]);
        }

        if (!$this->reservationStateMachine->can($reservation, $transition)) {
            $this->addFlash('error', $this->motifDeBlocage($reservation, $transition));

            return $this->redirectToRoute('app_admin_reservation_show', ['id' => $reservation->getId()]);
        }

        $statutPrecedent = $reservation->getStatut();
        $this->reservationStateMachine->apply($reservation, $transition);
        $this->refleterSurLeVehicule($reservation, $statutPrecedent);
        $repository->save($reservation);

        $this->addFlash('success', sprintf(
            'Réservation n°%d : statut « %s ».',
            $reservation->getId(),
            $reservation->getStatut()->libelle(),
        ));

        return $this->redirectToRoute('app_admin_reservation_show', ['id' => $reservation->getId()]);
    }

    /**
     * L'état du véhicule suit le départ et le retour : il décrit où se trouve
     * le véhicule aujourd'hui, là où la réservation décrit une période.
     *
     * Le retour au parc n'est écrit que si c'est bien cette location qui avait
     * sorti le véhicule : annuler une simple demande ne libère rien, et un
     * véhicule en maintenance n'est jamais ramené à « disponible » par une
     * réservation — son immobilisation relève de l'atelier.
     */
    private function refleterSurLeVehicule(Reservation $reservation, StatutReservation $precedent): void
    {
        $vehicule = $reservation->getVehicule();

        if (null === $vehicule || EtatVehicule::MAINTENANCE === $vehicule->getEtat()) {
            return;
        }

        if (StatutReservation::EN_COURS === $reservation->getStatut()) {
            $vehicule->setEtat(EtatVehicule::LOUE);

            return;
        }

        if (StatutReservation::EN_COURS === $precedent && $reservation->getStatut()->estFinal()) {
            $vehicule->setEtat(EtatVehicule::DISPONIBLE);
        }
    }

    /**
     * Fige le tarif à partir de la formule choisie. Une formule « par jour »
     * est multipliée par la durée de la location.
     */
    private function appliquerTarif(Reservation $reservation, Formule $formule): void
    {
        $reservation->setTarif(
            $this->tarificateur->figerPourJours($formule, $reservation->getNombreDeJours())
        );
    }

    /**
     * Prévient l'agence qu'une autre demande vise le même créneau : elle
     * n'empêche rien, mais confirmer l'une condamnera les autres.
     */
    private function signalerLesDemandesConcurrentes(Reservation $reservation): void
    {
        $vehicule = $reservation->getVehicule();

        if (null === $vehicule) {
            return;
        }

        $concurrentes = $this->disponibilite->demandesConcurrentes(
            $vehicule,
            $reservation->getPeriode(),
            $reservation,
        );

        if ([] !== $concurrentes) {
            $this->addFlash('info', sprintf(
                '%d autre(s) demande(s) visent ce véhicule sur la même période : la confirmation les rendra caduques.',
                count($concurrentes),
            ));
        }
    }

    private function vehiculeDemande(Request $request, VehiculeRepository $vehicules): ?Vehicule
    {
        $id = $request->query->getInt('vehicule');

        return $id > 0 ? $vehicules->find($id) : null;
    }

    private function jourDemande(Request $request): \DateTimeImmutable
    {
        $demande = (string) $request->query->get('debut', '');
        $jour = '' !== $demande ? \DateTimeImmutable::createFromFormat('Y-m-d', $demande) : false;

        return (false !== $jour ? $jour : new \DateTimeImmutable())->setTime(0, 0);
    }

    /**
     * Distingue le refus dû à l'enchaînement des statuts de celui dû aux
     * habilitations ou aux règles métier — la double réservation, notamment —
     * pour que le message reste compréhensible.
     */
    private function motifDeBlocage(Reservation $reservation, string $transition): string
    {
        $refusParStatut = sprintf(
            'Opération impossible depuis le statut « %s ».',
            $reservation->getStatut()->libelle(),
        );

        foreach ($this->reservationStateMachine->buildTransitionBlockerList($reservation, $transition) as $blocage) {
            return TransitionBlocker::BLOCKED_BY_MARKING === $blocage->getCode()
                ? $refusParStatut
                : $blocage->getMessage();
        }

        return $refusParStatut;
    }

    private function premiereErreur(FormInterface $form): ?string
    {
        foreach ($form->getErrors(true) as $erreur) {
            return $erreur->getMessage();
        }

        return null;
    }
}
