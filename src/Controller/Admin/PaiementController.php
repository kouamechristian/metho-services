<?php

namespace App\Controller\Admin;

use App\Entity\Paiement;
use App\Enum\MoyenPaiement;
use App\Enum\StatutPaiement;
use App\Enum\TypePaiement;
use App\Exception\PasserelleNonConfigureeException;
use App\Exception\TransactionPasserelleException;
use App\Repository\PaiementRepository;
use App\Security\Permission;
use App\Service\InitiateurPaiement;
use App\Service\RecepteurWebhookPaiement;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Suivi des règlements reçus.
 *
 * L'écran est volontairement **en lecture**, à deux exceptions près : le
 * pointage d'un encaissement au comptoir et l'interrogation d'un opérateur.
 * Un statut de paiement ne se corrige pas à la main — il vient de la caisse ou
 * de la passerelle, et le forcer depuis une liste ouvrirait la porte à des
 * encaissements déclarés sans argent en face.
 */
#[Route('/admin/paiements')]
#[IsGranted(Permission::FACTURE_VIEW)]
class PaiementController extends AbstractController
{
    public function __construct(
        private readonly PaiementRepository $paiements,
    ) {
    }

    #[Route('', name: 'app_admin_paiement_index', methods: ['GET'])]
    public function index(Request $requete): Response
    {
        $statut = StatutPaiement::tryFrom((string) $requete->query->get('statut', ''));
        $moyen = MoyenPaiement::tryFrom((string) $requete->query->get('moyen', ''));
        $recherche = trim((string) $requete->query->get('q', ''));

        $criteres = [];

        if (null !== $statut) {
            $criteres['statut'] = $statut;
        }

        if (null !== $moyen) {
            $criteres['moyen'] = $moyen;
        }

        $paiements = $this->paiements->findBy($criteres, ['date' => 'DESC', 'id' => 'DESC'], 300);

        if ('' !== $recherche) {
            $paiements = array_values(array_filter(
                $paiements,
                static fn (Paiement $p): bool => str_contains(
                    mb_strtolower(($p->getReferenceTransaction() ?? '').' '.($p->getClient()?->getNom() ?? '')),
                    mb_strtolower($recherche),
                ),
            ));
        }

        return $this->render('admin/paiement/index.html.twig', [
            'paiements' => $paiements,
            'statuts' => StatutPaiement::cases(),
            'moyens' => MoyenPaiement::cases(),
            'types' => TypePaiement::cases(),
            'statutFiltre' => $statut,
            'moyenFiltre' => $moyen,
            'recherche' => $recherche,
            'totauxParMoyen' => $this->paiements->totauxParMoyen(),
            'enAttente' => $this->paiements->findEnAttente(),
        ]);
    }

    #[Route('/{id}', name: 'app_admin_paiement_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(Paiement $paiement): Response
    {
        return $this->render('admin/paiement/show.html.twig', ['paiement' => $paiement]);
    }

    /**
     * Interroge l'opérateur sur un règlement resté en attente.
     *
     * C'est le recours quand une notification s'est perdue : le client a payé,
     * mais rien n'est arrivé. Le geste est sans risque — l'application de la
     * réponse est idempotente (voir docs/paiements.md).
     */
    #[Route('/{id}/rafraichir', name: 'app_admin_paiement_rafraichir', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted(Permission::PAIEMENT_RECORD)]
    public function rafraichir(
        Request $requete,
        Paiement $paiement,
        InitiateurPaiement $initiateur,
        RecepteurWebhookPaiement $recepteur,
    ): Response {
        $retour = $this->redirectToRoute('app_admin_paiement_show', ['id' => $paiement->getId()]);

        if (!$this->isCsrfTokenValid('paiement'.$paiement->getId(), (string) $requete->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide : aucune modification effectuée.');

            return $retour;
        }

        if (!$paiement->passeParUnePasserelle()) {
            $this->addFlash('error', 'Ce règlement ne passe par aucune passerelle : il n\'y a rien à interroger.');

            return $retour;
        }

        try {
            $initiateur->rafraichir($paiement, $recepteur);
        } catch (TransactionPasserelleException|PasserelleNonConfigureeException $panne) {
            $this->addFlash('error', $panne->getMessage());

            return $retour;
        }

        $this->addFlash('success', sprintf(
            'Opérateur interrogé : le règlement est « %s ».',
            $paiement->getStatut()->libelle(),
        ));

        return $retour;
    }
}
