<?php

namespace App\Controller\Admin;

use App\Entity\User;
use App\Form\UserType;
use App\Repository\AgentRepository;
use App\Repository\UserRepository;
use App\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Comptes du personnel.
 *
 * Un compte ne se supprime pas : il se **désactive**. La suppression
 * emporterait l'historique des dossiers, des collectes et des factures qui lui
 * sont rattachés, et personne ne saurait plus qui a fait quoi. C'est la raison
 * pour laquelle la matrice ne comporte aucune permission de suppression (voir
 * docs/permissions.md).
 */
#[Route('/admin/utilisateurs')]
#[IsGranted(Permission::USER_LIST)]
class UserController extends AbstractController
{
    public function __construct(
        private readonly UserRepository $comptes,
        private readonly UserPasswordHasherInterface $hasheur,
    ) {
    }

    #[Route('', name: 'app_admin_user_index', methods: ['GET'])]
    public function index(Request $requete): Response
    {
        $recherche = trim((string) $requete->query->get('q', ''));
        $role = (string) $requete->query->get('role', '');
        $actif = (string) $requete->query->get('actif', '');

        $comptes = array_values(array_filter(
            $this->comptes->findBy([], ['nom' => 'ASC', 'prenom' => 'ASC']),
            static function (User $compte) use ($recherche, $role, $actif): bool {
                if ('' !== $recherche
                    && !str_contains(
                        mb_strtolower($compte->getNomComplet().' '.$compte->getEmail()),
                        mb_strtolower($recherche),
                    )) {
                    return false;
                }

                if ('' !== $role && !$compte->hasRole($role)) {
                    return false;
                }

                return '' === $actif || ('actifs' === $actif) === $compte->isActif();
            },
        ));

        return $this->render('admin/user/index.html.twig', [
            'comptes' => $comptes,
            'recherche' => $recherche,
            'roleFiltre' => $role,
            'actifFiltre' => $actif,
            'roles' => User::ROLES,
        ]);
    }

    #[Route('/nouveau', name: 'app_admin_user_new', methods: ['GET', 'POST'])]
    #[IsGranted(Permission::USER_CREATE)]
    public function new(Request $requete): Response
    {
        $compte = new User();
        $form = $this->createForm(UserType::class, $compte, ['nouveau' => true]);
        $form->handleRequest($requete);

        if ($form->isSubmitted() && $form->isValid()) {
            $compte->setPassword($this->hasheur->hashPassword($compte, (string) $form->get('motDePasse')->getData()));
            $this->comptes->save($compte);
            $this->addFlash('success', sprintf('Compte de %s créé.', $compte->getNomComplet()));

            return $this->redirectToRoute('app_admin_user_show', ['id' => $compte->getId()]);
        }

        return $this->render('admin/user/form.html.twig', [
            'form' => $form,
            'compte' => $compte,
            'titre' => 'Nouveau compte',
        ]);
    }

    #[Route('/{id}', name: 'app_admin_user_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(User $compte, AgentRepository $agents): Response
    {
        return $this->render('admin/user/show.html.twig', [
            'compte' => $compte,
            'agent' => $agents->findOneByUser($compte),
            // Ce que ce compte peut faire, tel que la matrice le prévoit :
            // l'écran de vérification quand on se demande pourquoi quelqu'un
            // n'accède pas à un module.
            'permissions' => array_values(array_filter(
                Permission::all(),
                static fn (string $permission): bool => $compte->hasRole(User::ROLE_ADMIN)
                    || [] !== array_intersect(Permission::rolesFor($permission), $compte->getRoles()),
            )),
        ]);
    }

    #[Route('/{id}/modifier', name: 'app_admin_user_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $requete, User $compte): Response
    {
        // Chacun peut modifier sa propre fiche : l'affinage par sujet est
        // porté par PermissionVoter, pas répété ici.
        $this->denyAccessUnlessGranted(Permission::USER_EDIT, $compte);

        $form = $this->createForm(UserType::class, $compte);
        $form->handleRequest($requete);

        if ($form->isSubmitted() && $form->isValid()) {
            $nouveau = (string) $form->get('motDePasse')->getData();

            if ('' !== $nouveau) {
                $compte->setPassword($this->hasheur->hashPassword($compte, $nouveau));
            }

            $this->comptes->save($compte);
            $this->addFlash('success', 'Compte mis à jour.');

            return $this->redirectToRoute('app_admin_user_show', ['id' => $compte->getId()]);
        }

        return $this->render('admin/user/form.html.twig', [
            'form' => $form,
            'compte' => $compte,
            'titre' => sprintf('Modifier le compte de %s', $compte->getNomComplet()),
        ]);
    }

    /**
     * Activation ou désactivation. Nul ne se désactive soi-même : cela
     * permettrait au dernier administrateur de se verrouiller hors de
     * l'application (règle portée par PermissionVoter).
     */
    #[Route('/{id}/basculer', name: 'app_admin_user_toggle', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function basculer(Request $requete, User $compte): Response
    {
        $this->denyAccessUnlessGranted(Permission::USER_TOGGLE_ACTIVE, $compte);

        if (!$this->isCsrfTokenValid('basculer'.$compte->getId(), (string) $requete->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide : aucune modification effectuée.');

            return $this->redirectToRoute('app_admin_user_show', ['id' => $compte->getId()]);
        }

        $compte->setActif(!$compte->isActif());
        $this->comptes->save($compte);

        $this->addFlash('success', sprintf(
            'Compte de %s %s.',
            $compte->getNomComplet(),
            $compte->isActif() ? 'réactivé' : 'désactivé',
        ));

        return $this->redirectToRoute('app_admin_user_show', ['id' => $compte->getId()]);
    }
}
