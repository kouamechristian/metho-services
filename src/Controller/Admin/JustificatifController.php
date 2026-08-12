<?php

namespace App\Controller\Admin;

use App\Entity\DepenseMarche;
use App\Security\Permission;
use App\Service\StockageJustificatifs;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Seule voie d'accès aux photos de reçus.
 *
 * Les fichiers étant stockés hors de public/, le serveur web ne peut pas les
 * livrer : toute consultation passe par ici et donc par le contrôle
 * d'habilitation, qui s'applique aussi bien à l'affichage d'une vignette
 * qu'à une URL recopiée dans un autre onglet.
 */
#[Route('/admin/marche/justificatifs')]
#[IsGranted(Permission::MARCHE_VIEW)]
class JustificatifController extends AbstractController
{
    #[Route(
        '/{id}',
        name: 'app_admin_marche_justificatif',
        requirements: ['id' => '\d+'],
        methods: ['GET'],
    )]
    public function servir(DepenseMarche $depense, StockageJustificatifs $stockage): Response
    {
        $cheminRelatif = $depense->getJustificatif();

        if (null === $cheminRelatif || null === $chemin = $stockage->cheminAbsolu($cheminRelatif)) {
            throw $this->createNotFoundException('Aucun justificatif pour cette dépense.');
        }

        // Le type est redéterminé à la lecture, à partir du contenu réel : on
        // ne renvoie jamais un en-tête déduit d'une donnée stockée en base.
        $type = $stockage->typeMime($cheminRelatif);

        if (null === $type) {
            throw $this->createNotFoundException('Le justificatif n\'est plus un fichier image valide.');
        }

        $reponse = new BinaryFileResponse($chemin);
        $reponse->headers->set('Content-Type', $type);

        // Affichage dans le navigateur, sous un nom lisible qui ne révèle pas
        // le nom de stockage.
        $reponse->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_INLINE,
            sprintf('recu-depense-%d.%s', $depense->getId(), pathinfo($chemin, \PATHINFO_EXTENSION)),
        );

        // Interdit au navigateur de réinterpréter le type annoncé, et aux
        // caches partagés de conserver une pièce comptable.
        $reponse->headers->set('X-Content-Type-Options', 'nosniff');
        $reponse->setPrivate();
        $reponse->setMaxAge(0);

        return $reponse;
    }
}
