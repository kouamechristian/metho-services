<?php

namespace App\Controller;

use App\Enum\Pole;
use App\Form\Site\RechercheDisponibiliteType;
use App\Repository\FormuleRepository;
use App\Repository\VehiculeRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Page publique du pôle Location de véhicules.
 *
 * La flotte présentée est celle réellement disponible. Rien n'y révèle
 * l'exploitation — ni photo interne, ni état d'immobilisation : un visiteur
 * voit la catégorie, la capacité et le modèle, ce qui suffit à choisir.
 *
 * Le module « Réservation Rapide » dessiné par la maquette est le formulaire
 * de recherche de disponibilité de `Site\DemandeController`, rendu ici et
 * soumis là-bas. Il part en GET, sans jeton : une recherche n'écrit rien et
 * doit rester partageable par son URL (voir RechercheDisponibiliteType).
 */
#[Route('/location', name: 'app_location_')]
class LocationController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(FormuleRepository $formules, VehiculeRepository $vehicules): Response
    {
        $tarifs = $formules->findActives(Pole::LOCATION);

        return $this->render('location/index.html.twig', [
            'formules' => $tarifs,
            'vehicules' => $vehicules->findDisponibles(),
            // Prix d'appel de la flotte : le plus bas des tarifs journaliers
            // publiés. Calculé ici plutôt que dans le gabarit — c'est de
            // l'arithmétique, et elle n'a pas sa place dans une vue.
            'tarifMinimal' => $this->tarifJournalierLePlusBas($tarifs),
            'recherche' => $this->createForm(RechercheDisponibiliteType::class, null, [
                'action' => $this->generateUrl('app_site_demande_reservation'),
            ]),
        ]);
    }

    /**
     * Le plus petit montant parmi les formules facturées à la journée, ou null
     * si le catalogue n'en publie aucune — auquel cas la page n'affiche pas de
     * prix plutôt que d'en inventer un.
     *
     * @param list<\App\Entity\Formule> $formules
     */
    private function tarifJournalierLePlusBas(array $formules): ?int
    {
        $montants = [];

        foreach ($formules as $formule) {
            if (\App\Enum\TypeTarif::PAR_JOUR === $formule->getTypeTarif()) {
                $montants[] = (int) $formule->getMontant();
            }
        }

        return [] === $montants ? null : min($montants);
    }
}
