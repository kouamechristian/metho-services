<?php

namespace App\Controller;

use App\Service\CatalogueApplicationsMobiles;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Page publique de téléchargement des applications Android.
 *
 * Publique parce que c'est l'adresse qu'on envoie par message à un client ou à
 * un agent qui vient d'être recruté : lui demander de se connecter d'abord,
 * pour obtenir l'application avec laquelle il se connecterait, tournerait en
 * rond.
 *
 * Les binaires eux-mêmes sont servis par le serveur web depuis
 * `public/telechargements/` ; cette page ne fait que les présenter et
 * expliquer l'installation hors magasin, qu'Android n'accepte qu'après une
 * autorisation explicite — sans cette explication, l'installation échoue sur
 * un message que l'utilisateur interprète comme un fichier corrompu.
 */
class TelechargementController extends AbstractController
{
    #[Route('/telechargements', name: 'app_telechargements', methods: ['GET'])]
    public function index(CatalogueApplicationsMobiles $catalogue): Response
    {
        return $this->render('site/telechargement.html.twig', [
            'applications' => $catalogue->toutes(),
        ]);
    }
}
