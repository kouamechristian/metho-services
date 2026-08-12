<?php

namespace App\Controller\Admin;

use App\Entity\Periode;
use App\Security\Permission;
use App\Service\TableauDeBord;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Tableau de bord de pilotage : chiffre d'affaires, volumes, occupation du
 * parc et charge des agents.
 *
 * Réservé à l'encadrement (TABLEAU_BORD_VIEW : administrateur et superviseur).
 * L'écran réunit deux informations sensibles — le chiffre d'affaires des trois
 * pôles et l'activité **nominative** des agents — qui n'ont pas à circuler
 * plus loin. Le tableau de bord général de `/admin` reste, lui, ouvert à tout
 * le personnel.
 */
#[Route('/admin/pilotage')]
#[IsGranted(Permission::TABLEAU_BORD_VIEW)]
class PilotageController extends AbstractController
{
    /**
     * Périodes proposées d'un clic. La clé voyage dans l'URL.
     *
     * @var array<string, string>
     */
    private const RACCOURCIS = [
        'mois' => 'Mois en cours',
        'mois-dernier' => 'Mois dernier',
        'trimestre' => '3 derniers mois',
        'annee' => 'Année en cours',
        '12-mois' => '12 derniers mois',
    ];

    /** Au-delà, le graphique d'évolution devient illisible. */
    private const MOIS_MAX = 36;

    #[Route('', name: 'app_admin_pilotage', methods: ['GET'])]
    public function index(Request $requete, TableauDeBord $tableau): Response
    {
        $raccourci = (string) $requete->query->get('periode', 'mois');
        $periode = $this->periode($requete, $raccourci);

        return $this->render('admin/pilotage/index.html.twig', [
            'synthese' => $tableau->synthese($periode),
            'periode' => $periode,
            'raccourcis' => self::RACCOURCIS,
            'raccourciActif' => isset(self::RACCOURCIS[$raccourci]) ? $raccourci : null,
            'du' => $periode->getDebut(),
            'au' => $periode->getFin()?->modify('-1 day'),
        ]);
    }

    /**
     * Période observée. Les dates saisies à la main l'emportent sur le
     * raccourci : c'est ce qu'attend quelqu'un qui vient de les renseigner.
     */
    private function periode(Request $requete, string $raccourci): Periode
    {
        $du = $this->jour($requete, 'du');
        $au = $this->jour($requete, 'au');

        if (null !== $du && null !== $au) {
            // Bornes inclusives à la saisie, semi-ouvertes en interne : « du 1er
            // au 31 » couvre bien le 31 tout entier.
            return $this->borner(Periode::journees(min($du, $au), max($du, $au)));
        }

        $aujourdhui = new \DateTimeImmutable('today');

        return $this->borner(match ($raccourci) {
            'mois-dernier' => Periode::journees(
                $aujourdhui->modify('first day of last month'),
                $aujourdhui->modify('last day of last month'),
            ),
            'trimestre' => Periode::journees(
                $aujourdhui->modify('first day of this month')->modify('-2 months'),
                $aujourdhui->modify('last day of this month'),
            ),
            'annee' => Periode::journees(
                $aujourdhui->modify('first day of January'),
                $aujourdhui->modify('last day of December'),
            ),
            '12-mois' => Periode::journees(
                $aujourdhui->modify('first day of this month')->modify('-11 months'),
                $aujourdhui->modify('last day of this month'),
            ),
            default => Periode::journees(
                $aujourdhui->modify('first day of this month'),
                $aujourdhui->modify('last day of this month'),
            ),
        });
    }

    /**
     * Une période trop longue rendrait le graphique d'évolution illisible et
     * la page lente : elle est ramenée à ses derniers mois.
     */
    private function borner(Periode $periode): Periode
    {
        $debut = $periode->getDebut();
        $fin = $periode->getFin();

        if (null === $debut || null === $fin) {
            return $periode;
        }

        $limite = $fin->modify(sprintf('-%d months', self::MOIS_MAX));

        return $debut >= $limite ? $periode : new Periode($limite, $fin);
    }

    private function jour(Request $requete, string $parametre): ?\DateTimeImmutable
    {
        $valeur = (string) $requete->query->get($parametre, '');

        if ('' === $valeur) {
            return null;
        }

        $jour = \DateTimeImmutable::createFromFormat('Y-m-d', $valeur);

        return false !== $jour ? $jour->setTime(0, 0) : null;
    }
}
