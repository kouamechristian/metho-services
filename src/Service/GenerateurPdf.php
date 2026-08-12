<?php

namespace App\Service;

use App\Entity\DocumentCommercial;
use Dompdf\Dompdf;
use Dompdf\Options;
use Twig\Environment;

/**
 * Rend un document commercial en PDF.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  POURQUOI DOMPDF
 *
 *  Trois candidats se présentaient : wkhtmltopdf via knp-snappy, mPDF, et
 *  Dompdf. Le premier a été écarté d'emblée : il exige un binaire installé
 *  sur le serveur, ce qu'un hébergement mutualisé ISPConfig n'offre pas
 *  toujours et que le poste de développement XAMPP n'a pas. Restaient deux
 *  bibliothèques PHP pures ; Dompdf a été retenu pour sa légèreté et son
 *  intégration naturelle avec Twig — le document est un gabarit HTML comme
 *  les autres, et se relit dans le navigateur pendant qu'on le met au point.
 *
 *  La contrepartie est connue : Dompdf ne gère qu'un sous-ensemble de CSS.
 *  D'où un gabarit volontairement sobre — tableaux, pas de grille ni de
 *  flexbox — et des styles en ligne plutôt qu'une feuille externe.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * Le PDF n'est pas stocké : il est reconstruit à chaque téléchargement à
 * partir des données figées dans le document. Comme celles-ci ne bougent plus
 * après l'émission, deux générations donnent le même papier — sans qu'il
 * faille gérer un fichier de plus.
 */
final class GenerateurPdf
{
    /**
     * @param array<string, string> $societe identité de l'agence, portée par
     *                                       les paramètres du conteneur
     */
    public function __construct(
        private readonly Environment $twig,
        private readonly array $societe,
    ) {
    }

    /**
     * Rend le document et renvoie le PDF binaire.
     */
    public function rendre(DocumentCommercial $document): string
    {
        return $this->depuisHtml($this->html($document));
    }

    /**
     * HTML du document — le même que celui envoyé au moteur PDF. Exposé pour
     * la mise au point : on peut l'afficher dans un navigateur plutôt que de
     * régénérer un PDF à chaque retouche.
     */
    public function html(DocumentCommercial $document): string
    {
        return $this->twig->render('document/pdf.html.twig', [
            'document' => $document,
            'lignes' => $document->getLignes(),
            'societe' => $this->societe,
        ]);
    }

    public function depuisHtml(string $html): string
    {
        $options = new Options();
        // Aucune ressource distante : un document ne doit dépendre de rien
        // qu'on ne maîtrise pas, et cela ferme la porte aux requêtes sortantes
        // qu'un contenu injecté pourrait provoquer.
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        // DejaVu porte les accents et le signe FCFA sans police à installer.
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('defaultPaperSize', 'A4');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return (string) $dompdf->output();
    }
}
