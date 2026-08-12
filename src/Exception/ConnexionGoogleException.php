<?php

namespace App\Exception;

/**
 * Levée lorsqu'une connexion par Google ne peut pas aboutir : jeton
 * illisible, signature invalide, jeton destiné à une autre application,
 * adresse non vérifiée, échange du code refusé.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  DEUX MESSAGES, ET C'EST DÉLIBÉRÉ
 *
 *  Le message de l'exception décrit le motif exact — il part dans le journal,
 *  où il sert à diagnostiquer. `motifPublic()` rend une phrase générique,
 *  celle que voit le visiteur.
 *
 *  Distinguer les deux évite de publier un diagnostic : savoir *lequel* des
 *  contrôles a échoué renseigne qui essaie de forger un jeton, et n'apprend
 *  rien d'utile à un visiteur de bonne foi — sa conduite à tenir est la même
 *  dans tous les cas, réessayer ou passer par le mot de passe.
 * ─────────────────────────────────────────────────────────────────────────
 */
class ConnexionGoogleException extends \RuntimeException
{
    private const MOTIF_PUBLIC = 'La connexion avec Google n\'a pas pu aboutir. '
        .'Réessayez, ou connectez-vous avec votre mot de passe.';

    /**
     * Un refus est un refus d'authentification, sauf mention contraire.
     *
     * Le statut voyage avec l'exception plutôt que d'être déduit du message
     * par l'appelant : le site web n'en fait rien — il redirige toujours vers
     * le formulaire de connexion —, mais l'API doit répondre juste, et c'est
     * ici qu'on sait *pourquoi* on refuse.
     */
    private const STATUT_PAR_DEFAUT = 401;

    public function __construct(
        string $message,
        private readonly ?string $motifPublic = null,
        ?\Throwable $precedente = null,
        private readonly int $statutHttp = self::STATUT_PAR_DEFAUT,
    ) {
        parent::__construct($message, 0, $precedente);
    }

    /**
     * Statut à rendre au client d'API.
     */
    public function statutHttp(): int
    {
        return $this->statutHttp;
    }

    /**
     * Ce qu'on affiche au visiteur.
     *
     * Générique par défaut ; un motif explicite n'est donné que lorsqu'il lui
     * indique une action utile — par exemple qu'il doit d'abord valider son
     * adresse chez Google.
     */
    public function motifPublic(): string
    {
        return $this->motifPublic ?? self::MOTIF_PUBLIC;
    }
}
