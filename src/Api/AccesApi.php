<?php

namespace App\Api;

use App\Entity\Agent;
use App\Entity\Client;
use App\Entity\Reglable;
use App\Entity\User;
use App\Repository\AgentRepository;
use App\Repository\ClientRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * Résout qui parle à l'API, et ce qu'il a le droit de voir.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  DEUX QUESTIONS, DEUX MÉCANISMES
 *
 *  « A-t-il le droit de faire cela ? » relève des habilitations
 *  (App\Security\Permission), posées sur chaque endpoint.
 *
 *  « A-t-il le droit de voir **ce dossier-là** ? » relève de cette classe. Un
 *  client authentifié a bien le droit de consulter des commandes — mais les
 *  siennes, et rien d'autre. La matrice ne peut pas l'exprimer : elle
 *  s'évalue sans objet.
 *
 *  Ces deux contrôles sont **cumulatifs**. Aucun endpoint ne rend un dossier
 *  sans passer par ici : c'est ce qui empêche qu'un identifiant deviné
 *  n'ouvre le dossier du voisin.
 * ─────────────────────────────────────────────────────────────────────────
 */
final class AccesApi
{
    public function __construct(
        private readonly Security $security,
        private readonly ClientRepository $clients,
        private readonly AgentRepository $agents,
    ) {
    }

    /**
     * Compte authentifié.
     *
     * @throws UnauthorizedHttpException si le jeton est absent ou invalide
     */
    public function utilisateur(): User
    {
        $user = $this->security->getUser();

        if (!$user instanceof User) {
            throw new UnauthorizedHttpException('Bearer', 'Authentification requise.');
        }

        return $user;
    }

    /**
     * Fiche client du compte connecté.
     *
     * @throws AccessDeniedHttpException si le compte n'est rattaché à aucun client
     */
    public function client(): Client
    {
        $client = $this->clients->findOneByUser($this->utilisateur());

        if (null === $client) {
            throw new AccessDeniedHttpException(
                'Ce compte n\'est rattaché à aucune fiche client : l\'espace client ne lui est pas ouvert.'
            );
        }

        return $client;
    }

    /**
     * Fiche agent du compte connecté.
     *
     * @throws AccessDeniedHttpException si le compte n'est rattaché à aucun agent
     */
    public function agent(): Agent
    {
        $agent = $this->agents->findOneByUser($this->utilisateur());

        if (null === $agent) {
            throw new AccessDeniedHttpException(
                'Ce compte n\'est rattaché à aucune fiche agent : l\'espace agent ne lui est pas ouvert.'
            );
        }

        return $agent;
    }

    public function estClient(): bool
    {
        return $this->utilisateur()->hasRole(User::ROLE_CLIENT);
    }

    /**
     * Le compte connecté appartient-il à l'agence ? Les collaborateurs voient
     * les dossiers dont ils ont la charge, les clients seulement les leurs.
     */
    public function estPersonnel(): bool
    {
        return $this->security->isGranted('BACKOFFICE_ACCESS');
    }

    /**
     * Vérifie que le compte connecté a le droit de consulter ce dossier.
     *
     * Le personnel de l'agence passe — son périmètre est déjà borné par les
     * habilitations de l'endpoint. Un client ne passe que sur ses propres
     * dossiers.
     *
     * @throws AccessDeniedHttpException
     */
    public function exigerLAccesAu(Reglable $dossier): void
    {
        if ($this->estPersonnel()) {
            return;
        }

        $proprietaire = $dossier->getClient();
        $client = $this->clients->findOneByUser($this->utilisateur());

        if (null === $client || null === $proprietaire || $proprietaire->getId() !== $client->getId()) {
            // Volontairement le même message que pour un dossier inexistant :
            // distinguer les deux permettrait de sonder l'existence des
            // dossiers d'autrui.
            throw new AccessDeniedHttpException('Dossier introuvable.');
        }
    }

    /**
     * Vérifie qu'un agent est bien celui à qui la mission est confiée.
     *
     * @throws AccessDeniedHttpException
     */
    public function exigerLAffectation(?Agent $affecte): void
    {
        $agent = $this->agent();

        if (null === $affecte || $affecte->getId() !== $agent->getId()) {
            throw new AccessDeniedHttpException('Cette mission ne vous est pas affectée.');
        }
    }
}
