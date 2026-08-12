<?php

namespace App\Notification;

/**
 * Qui doit être averti, et par quels moyens on peut le joindre.
 *
 * Assemblé par App\Notification\ServiceNotifications à partir des entités ;
 * les canaux ne connaissent que cet objet. C'est ce qui leur permet d'ignorer
 * qu'il existe des clients, des agents et des comptes utilisateur.
 */
final class Destinataire
{
    /**
     * @param list<string> $jetonsPush jetons FCM des appareils enregistrés
     */
    public function __construct(
        public readonly string $nom,
        public readonly array $jetonsPush = [],
        public readonly ?string $telephone = null,
        public readonly ?int $utilisateurId = null,
    ) {
    }

    /**
     * L'application est-elle installée quelque part ?
     *
     * C'est ce qui décide entre push et SMS : un client qui a l'application
     * n'a pas besoin d'un SMS payant pour la même information.
     */
    public function aLApplication(): bool
    {
        return [] !== $this->jetonsPush;
    }

    public function estJoignableParSms(): bool
    {
        return null !== $this->telephone && '' !== trim($this->telephone);
    }

    /**
     * Peut-on le joindre par un moyen quelconque ?
     *
     * Un destinataire injoignable n'est pas une anomalie — un client saisi au
     * comptoir sans téléphone, cela existe. L'appelant l'enregistre et passe
     * au suivant plutôt que de lever.
     */
    public function estJoignable(): bool
    {
        return $this->aLApplication() || $this->estJoignableParSms();
    }
}
