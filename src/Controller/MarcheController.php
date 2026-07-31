<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Pôle Marché : appels d'offres, marchés publics et privés, suivi des dossiers.
 */
#[Route('/marche', name: 'app_marche_')]
class MarcheController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('marche/index.html.twig');
    }
}
