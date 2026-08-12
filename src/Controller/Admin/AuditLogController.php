<?php

namespace App\Controller\Admin;

use App\Entity\AuditLog;
use App\Enum\AuditAction;
use App\Repository\AuditLogRepository;
use App\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Consultation du journal d'audit. Aucune action d'écriture n'est exposée :
 * une entrée du journal ne se modifie ni ne se supprime depuis l'application.
 */
#[Route('/admin/journal')]
#[IsGranted(Permission::AUDIT_LOG_VIEW)]
class AuditLogController extends AbstractController
{
    #[Route('', name: 'app_admin_audit_index', methods: ['GET'])]
    public function index(Request $request, AuditLogRepository $repository): Response
    {
        $filtres = [
            'action' => AuditAction::tryFrom((string) $request->query->get('action', '')),
            'entiteClasse' => $request->query->get('entite') ?: null,
            'auteur' => trim((string) $request->query->get('auteur')) ?: null,
            'du' => $this->date($request->query->get('du')),
            'au' => $this->date($request->query->get('au')),
        ];

        $page = $request->query->getInt('page', 1);
        $entrees = $repository->rechercher($filtres, $page);
        $total = count($entrees);

        return $this->render('admin/audit_log/index.html.twig', [
            'entrees' => $entrees,
            'total' => $total,
            'page' => max(1, $page),
            'pages' => max(1, (int) ceil($total / AuditLogRepository::PAR_PAGE)),
            'filtres' => $filtres,
            'actions' => AuditAction::cases(),
            'types' => $repository->typesJournalises(),
        ]);
    }

    #[Route('/{id}', name: 'app_admin_audit_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(AuditLog $auditLog): Response
    {
        return $this->render('admin/audit_log/show.html.twig', [
            'entree' => $auditLog,
        ]);
    }

    private function date(mixed $valeur): ?\DateTimeImmutable
    {
        if (!is_string($valeur) || '' === $valeur) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $valeur);

        return false !== $date ? $date : null;
    }
}
