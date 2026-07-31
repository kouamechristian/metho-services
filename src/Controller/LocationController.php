<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Pôle Location de véhicules : flotte, réservations, contrats et entretien.
 */
#[Route('/location', name: 'app_location_')]
class LocationController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('location/index.html.twig');
    }
}
