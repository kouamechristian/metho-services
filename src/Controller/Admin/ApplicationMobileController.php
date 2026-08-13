<?php

namespace App\Controller\Admin;

use App\Security\Permission;
use App\Service\ApplicationMobile;
use App\Service\CatalogueApplicationsMobiles;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Writer\SvgWriter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Applications mobiles : où les récupérer, et quoi transmettre à qui.
 *
 * Ouvert à tout le personnel (BACKOFFICE_ACCESS) : installer l'application sur
 * son propre téléphone ou envoyer le lien à un client n'engage rien, et
 * restreindre l'écran obligerait à passer par un administrateur pour une
 * adresse publique.
 *
 * L'écran ne sert pas les binaires — Apache le fait depuis `public/`, sans
 * PHP. Il ne fait qu'expliquer ce qui est publié, avec de quoi le partager :
 * l'adresse, un QR code à scanner, et l'empreinte pour vérifier.
 */
#[Route('/admin/applications-mobiles')]
#[IsGranted(Permission::BACKOFFICE_ACCESS)]
class ApplicationMobileController extends AbstractController
{
    #[Route('', name: 'app_admin_application_index', methods: ['GET'])]
    public function index(Request $requete, CatalogueApplicationsMobiles $catalogue): Response
    {
        $applications = $catalogue->toutes();

        return $this->render('admin/application/index.html.twig', [
            'applications' => $applications,
            'adresses' => array_combine(
                array_map(fn (ApplicationMobile $a) => $a->code, $applications),
                array_map(fn (ApplicationMobile $a) => $this->adresse($requete, $a), $applications),
            ),
            'qrcodes' => array_combine(
                array_map(fn (ApplicationMobile $a) => $a->code, $applications),
                array_map(
                    fn (ApplicationMobile $a) => $a->disponible
                        ? $this->qrcode($this->adresse($requete, $a))
                        : null,
                    $applications,
                ),
            ),
        ]);
    }

    /**
     * Adresse absolue du binaire.
     *
     * Absolue, et non relative : elle est faite pour être recopiée dans un
     * message ou scannée depuis un autre appareil. `getBasePath()` couvre
     * l'installation en sous-dossier du poste de développement, où le site ne
     * vit pas à la racine du domaine.
     */
    private function adresse(Request $requete, ApplicationMobile $application): string
    {
        return $requete->getSchemeAndHttpHost().$requete->getBasePath().$application->cheminPublic;
    }

    /**
     * QR code de l'adresse, en SVG intégré à la page (data URI).
     *
     * SVG et non PNG : le rendu PNG d'endroid réclame l'extension GD, absente
     * de certaines installations PHP minimales — un écran qui tombe en erreur
     * 500 faute d'une extension serait un mauvais échange contre un format
     * d'image. Le SVG n'exige rien et reste net à toute taille.
     *
     * Correction d'erreur élevée : ces codes sont affichés à l'écran et
     * scannés de biais, souvent sous une lumière médiocre.
     */
    private function qrcode(string $adresse): string
    {
        return (new Builder(
            writer: new SvgWriter(),
            data: $adresse,
            errorCorrectionLevel: ErrorCorrectionLevel::High,
            size: 220,
            margin: 8,
        ))->build()->getDataUri();
    }
}
