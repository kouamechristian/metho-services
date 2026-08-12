<?php

namespace App\Notification;

/**
 * Un message prêt à partir, tous canaux confondus.
 *
 * Construit une fois par App\Notification\ServiceNotifications à partir de
 * l'événement et du dossier ; chaque canal y prend ce qu'il sait rendre — le
 * push prend titre, corps et données, le SMS prend la ligne unique.
 */
final class MessageNotification
{
    /**
     * @param array<string, string> $donnees charge utile pour l'application mobile
     */
    public function __construct(
        public readonly EvenementNotifiable $evenement,
        public readonly string $titre,
        public readonly string $corps,
        public readonly string $sms,
        public readonly array $donnees = [],
    ) {
    }

    /**
     * Assemble le message d'un événement pour un dossier donné.
     */
    public static function pour(
        EvenementNotifiable $evenement,
        string $pole,
        int $dossierId,
    ): self {
        $reference = (string) $dossierId;

        return new self(
            evenement: $evenement,
            titre: sprintf($evenement->titre(), $reference),
            corps: $evenement->corps(),
            sms: $evenement->sms($reference),
            donnees: $evenement->donnees($pole, $dossierId),
        );
    }
}
