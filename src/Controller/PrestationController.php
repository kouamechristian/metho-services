<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Pôle Prestations : catalogue de services, devis, interventions et facturation.
 */
#[Route('/prestations', name: 'app_prestation_')]
class PrestationController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('prestation/index.html.twig');
    }
}
