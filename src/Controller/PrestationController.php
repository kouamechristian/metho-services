<?php

namespace App\Controller;

use App\Enum\Pole;
use App\Enum\TypePrestation;
use App\Form\Site\DemandePrestationType;
use App\Repository\FormuleRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Page publique du pôle Prestations.
 *
 * Le catalogue des natures de prestation est porté par une énumération, les
 * prix par les formules actives : rien n'est écrit en dur dans le gabarit.
 *
 * La page porte en outre le formulaire de « devis express » dessiné par la
 * maquette. Ce n'est pas un second formulaire : c'est **le** formulaire de
 * demande de prestation, celui de `Site\DemandeController`, simplement rendu
 * ici et soumis là-bas. Le dépôt, la validation, les pièges anti-robots et la
 * limitation de débit restent ainsi en un seul endroit — un formulaire public
 * qui aurait deux traitements finirait par avoir deux comportements.
 */
#[Route('/prestations', name: 'app_prestation_')]
class PrestationController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(FormuleRepository $formules): Response
    {
        return $this->render('prestation/index.html.twig', [
            'types' => TypePrestation::cases(),
            'formules' => $formules->findActives(Pole::PRESTATION),
            // Construit ici, soumis à `app_site_demande_prestation` : c'est ce
            // que dit l'option `action`, reprise par `form_start()`.
            'form' => $this->createForm(DemandePrestationType::class, null, [
                'action' => $this->generateUrl('app_site_demande_prestation'),
            ]),
        ]);
    }
}
