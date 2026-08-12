<?php

namespace App\Controller\Site;

use App\Entity\User;
use App\Form\EspaceClient\MotDePasseType;
use App\Repository\UserRepository;
use App\Security\Permission;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Le compte lui-même : ce qu'un client peut changer de ses propres
 * identifiants.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  POURQUOI CE CONTRÔLEUR EST SÉPARÉ D'EspaceClientController
 *
 *  Celui-là ne rend que des dossiers, et **uniquement en GET** : une écriture
 *  qui s'y glisserait échapperait aux machines à états du back office. C'est
 *  un invariant qui vaut d'être gardé lisible.
 *
 *  Changer son mot de passe n'est pas une opération sur un dossier : aucune
 *  machine à états n'est concernée, et le sujet de l'écriture est le compte
 *  connecté lui-même. Le ranger ici plutôt que là préserve l'invariant sans
 *  avoir à l'assortir d'une exception.
 * ═════════════════════════════════════════════════════════════════════════
 *
 *  DEUX SITUATIONS, ET LA SECONDE EST LA RAISON D'ÊTRE DE CET ÉCRAN
 *
 *  Un compte ordinaire **change** son mot de passe : il faut alors connaître
 *  l'ancien. Un compte créé par Google en **définit** un pour la première
 *  fois : il n'y en a aucun à confirmer, et l'exiger serait une impasse.
 *
 *  Le second cas est celui qui manquait : jusqu'ici, un client inscrit par
 *  Google ne pouvait entrer que par Google. Le jour où il perd l'accès à son
 *  compte Google, il perdait le nôtre avec.
 * ═════════════════════════════════════════════════════════════════════════
 */
#[Route('/espace-client', name: 'app_espace_client')]
#[IsGranted(Permission::ESPACE_CLIENT_ACCESS)]
class CompteClientController extends AbstractController
{
    public function __construct(
        private readonly UserRepository $comptes,
        private readonly UserPasswordHasherInterface $hasheur,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/mot-de-passe', name: '_mot_de_passe', methods: ['GET', 'POST'])]
    public function motDePasse(Request $requete, Security $securite): Response
    {
        /** @var User $compte */
        $compte = $this->getUser();
        $enAvaitUn = $compte->aUnMotDePasse();

        $form = $this->createForm(MotDePasseType::class, null, [
            'mot_de_passe_existant' => $enAvaitUn,
        ]);
        $form->handleRequest($requete);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($enAvaitUn && !$this->hasheur->isPasswordValid($compte, (string) $form->get('actuel')->getData())) {
                // Une session ouverte ne suffit pas à confisquer un compte :
                // le mot de passe actuel est la seule chose qui distingue le
                // titulaire de qui passait par là.
                $form->get('actuel')->addError(new FormError('Ce mot de passe ne correspond pas.'));

                return $this->rendre($form, $compte, Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $compte->setPassword($this->hasheur->hashPassword($compte, (string) $form->get('nouveau')->getData()));
            $this->comptes->save($compte);

            $this->logger->info('Mot de passe {action} par {email}.', [
                'action' => $enAvaitUn ? 'changé' : 'défini',
                'email' => $compte->getEmail(),
            ]);

            // Reconnexion immédiate, et ce n'est pas un détail : App\Entity\User
            // compare le mot de passe dans isEqualTo(), si bien que la session
            // en cours cesse de correspondre au compte dès qu'il change — le
            // client serait déconnecté par l'écran qui vient de le servir.
            // Les autres sessions, elles, tombent : c'est le comportement
            // voulu d'un changement de mot de passe.
            $securite->login($compte, 'form_login', 'main');

            $this->addFlash('success', $enAvaitUn
                ? 'Votre mot de passe a été changé.'
                : 'Votre mot de passe est défini. Vous pouvez désormais vous connecter sans Google.');

            return $this->redirectToRoute('app_espace_client');
        }

        return $this->rendre($form, $compte);
    }

    private function rendre(
        \Symfony\Component\Form\FormInterface $form,
        User $compte,
        int $statut = Response::HTTP_OK,
    ): Response {
        return $this->render('site/espace/mot_de_passe.html.twig', [
            'form' => $form,
            'compte' => $compte,
        ], new Response('', $statut));
    }
}
