<?php

namespace App\Controller;

use App\Entity\CommandeMarche;
use App\Entity\Formule;
use App\Entity\MontantFige;
use App\Enum\Pole;
use App\Repository\FormuleRepository;
use App\Service\MarcheFinanceService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Page publique du pôle Marché : ce que l'agence fait, et à quel prix.
 *
 * Les tarifs viennent du catalogue paramétrable, pas du gabarit : modifier une
 * formule dans le back office change le site au rechargement suivant. Il n'y a
 * donc jamais deux vérités à tenir d'accord.
 */
#[Route('/marche', name: 'app_marche_')]
class MarcheController extends AbstractController
{
    /**
     * Budget d'exemple de la simulation affichée sur la page, en FCFA.
     *
     * C'est le seul chiffre inventé du bloc tarifaire, et il est présenté comme
     * tel : le budget est l'argent du client, il n'y a donc aucun montant à
     * annoncer — seulement une illustration de la façon dont il s'additionne
     * aux frais de service.
     */
    private const BUDGET_EXEMPLE = 25_000;

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(FormuleRepository $formules, MarcheFinanceService $finance): Response
    {
        $catalogue = $formules->findActives(Pole::MARCHE);

        return $this->render('marche/index.html.twig', [
            'formules' => $catalogue,
            'simulation' => $this->simuler($catalogue, $finance),
        ]);
    }

    /**
     * Simulation affichée dans la carte « Ce que vous remettez au comptoir ».
     *
     * Le total n'est pas additionné ici : il est demandé à
     * MarcheFinanceService, seule autorité sur les montants du pôle. Le site
     * annonce ainsi exactement ce que la caisse réclamera — les deux chiffres
     * viennent du même calcul, et ne peuvent pas diverger.
     *
     * Rend null si le catalogue ne publie aucune formule : mieux vaut ne rien
     * afficher qu'un prix inventé.
     *
     * @param list<Formule> $catalogue
     *
     * @return array{formule: Formule, budget: int, frais: int, total: int}|null
     */
    private function simuler(array $catalogue, MarcheFinanceService $finance): ?array
    {
        $formule = $this->laMoinsChere($catalogue);

        if (null === $formule) {
            return null;
        }

        // Commande de démonstration : ni enregistrée, ni validée. Elle n'existe
        // que pour porter les deux montants jusqu'au service qui sait les
        // additionner.
        $commande = new CommandeMarche(
            null,
            new MontantFige((int) $formule->getMontant(), (string) $formule->getLibelle(), $formule->getId()),
        );
        $commande->setBudgetConfie(self::BUDGET_EXEMPLE);

        return [
            'formule' => $formule,
            'budget' => self::BUDGET_EXEMPLE,
            'frais' => $finance->fraisService($commande),
            'total' => $finance->montantAEncaisser($commande),
        ];
    }

    /**
     * @param list<Formule> $catalogue
     */
    private function laMoinsChere(array $catalogue): ?Formule
    {
        $retenue = null;

        foreach ($catalogue as $formule) {
            if (null === $retenue || (int) $formule->getMontant() < (int) $retenue->getMontant()) {
                $retenue = $formule;
            }
        }

        return $retenue;
    }
}
