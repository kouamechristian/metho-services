<?php

namespace App\Controller\Admin;

use App\Entity\Client;
use App\Form\ClientType;
use App\Repository\ClientRepository;
use App\Repository\CommandeMarcheRepository;
use App\Repository\DocumentCommercialRepository;
use App\Repository\PrestationRepository;
use App\Repository\ReservationRepository;
use App\Security\Permission;
use App\Service\SuiviReglements;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Répertoire des clients de l'agence.
 *
 * La fiche client est le point de convergence des trois pôles : c'est depuis
 * elle qu'on voit d'un coup d'œil ce qu'un client a commandé, ce qu'il doit et
 * ce qu'on lui a facturé. Les dossiers eux-mêmes se pilotent depuis leur pôle.
 */
#[Route('/admin/clients')]
#[IsGranted(Permission::CLIENT_VIEW)]
class ClientController extends AbstractController
{
    public function __construct(
        private readonly ClientRepository $clients,
    ) {
    }

    #[Route('', name: 'app_admin_client_index', methods: ['GET'])]
    public function index(Request $requete): Response
    {
        $recherche = trim((string) $requete->query->get('q', ''));

        return $this->render('admin/client/index.html.twig', [
            'clients' => '' !== $recherche
                ? $this->clients->rechercher($recherche)
                : $this->clients->findBy([], ['nom' => 'ASC'], 200),
            'recherche' => $recherche,
        ]);
    }

    #[Route('/nouveau', name: 'app_admin_client_new', methods: ['GET', 'POST'])]
    #[IsGranted(Permission::CLIENT_MANAGE)]
    public function new(Request $requete): Response
    {
        $client = new Client();
        $form = $this->createForm(ClientType::class, $client);
        $form->handleRequest($requete);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->clients->save($client);
            $this->addFlash('success', sprintf('Fiche client « %s » créée.', $client->getNom()));

            return $this->redirectToRoute('app_admin_client_show', ['id' => $client->getId()]);
        }

        return $this->render('admin/client/form.html.twig', [
            'form' => $form,
            'client' => $client,
            'titre' => 'Nouveau client',
        ]);
    }

    #[Route('/{id}', name: 'app_admin_client_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(
        Client $client,
        CommandeMarcheRepository $commandes,
        PrestationRepository $prestations,
        ReservationRepository $reservations,
        DocumentCommercialRepository $documents,
        SuiviReglements $suivi,
    ): Response {
        return $this->render('admin/client/show.html.twig', [
            'client' => $client,
            'commandes' => $commandes->findPourClient($client),
            'prestations' => $prestations->findPourClient($client),
            'reservations' => $reservations->findPourClient($client),
            'documents' => $documents->findPourClient($client),
            'bilan' => $suivi->bilanClient($client),
        ]);
    }

    #[Route('/{id}/modifier', name: 'app_admin_client_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    #[IsGranted(Permission::CLIENT_MANAGE)]
    public function edit(Request $requete, Client $client): Response
    {
        $form = $this->createForm(ClientType::class, $client);
        $form->handleRequest($requete);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->clients->save($client);
            $this->addFlash('success', 'Fiche client mise à jour.');

            return $this->redirectToRoute('app_admin_client_show', ['id' => $client->getId()]);
        }

        return $this->render('admin/client/form.html.twig', [
            'form' => $form,
            'client' => $client,
            'titre' => sprintf('Modifier « %s »', $client->getNom()),
        ]);
    }
}
