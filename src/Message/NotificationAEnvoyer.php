<?php

namespace App\Message;

use App\Notification\EvenementNotifiable;

/**
 * Ordre d'envoyer une notification, traité hors de la requête.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  POURQUOI PASSER PAR MESSENGER
 *
 *  Une transition de workflow s'exécute dans une requête que quelqu'un
 *  attend : un collecteur qui déclare une livraison, debout dans la rue.
 *  Y greffer un appel à Firebase — et peut-être un second à une passerelle
 *  SMS — ajouterait deux allers-retours réseau à sa requête, et la ferait
 *  échouer si Google est lent.
 *
 *  L'ordre est donc mis en file. La transition est enregistrée tout de suite ;
 *  la notification part dans la seconde qui suit, sur un autre processus.
 *
 *  Ce message ne porte que des **identifiants**, jamais d'entités : une file
 *  se sérialise, et une entité Doctrine sérialisée est une source d'ennuis
 *  (références détachées, données périmées au moment du traitement). Le
 *  gestionnaire recharge depuis la base, où l'état fait foi.
 * ═════════════════════════════════════════════════════════════════════════
 */
final class NotificationAEnvoyer
{
    public function __construct(
        public readonly EvenementNotifiable $evenement,
        public readonly string $pole,
        public readonly int $dossierId,
    ) {
    }
}
