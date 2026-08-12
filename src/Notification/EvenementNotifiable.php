<?php

namespace App\Notification;

/**
 * Les changements d'état qui méritent de déranger quelqu'un.
 *
 * ═════════════════════════════════════════════════════════════════════════
 *  POURQUOI UNE LISTE FERMÉE, ET COURTE
 *
 *  Les workflows comptent une trentaine de transitions. Les notifier toutes
 *  reviendrait à envoyer une dizaine de messages par dossier — et la seule
 *  réaction possible d'un utilisateur, c'est de couper les notifications de
 *  l'application. Une fois coupées, elles ne se rallument jamais.
 *
 *  Ne figurent donc ici que les étapes où **quelque chose change pour le
 *  destinataire** : il doit se préparer, attendre quelqu'un, ou son argent a
 *  bougé. « Achats terminés » n'y est pas : le client n'a rien à en faire
 *  tant que la livraison n'est pas partie.
 * ═════════════════════════════════════════════════════════════════════════
 *
 * Le texte est court par construction : une notification s'affiche sur deux
 * lignes, et la première est tronquée au-delà de quarante caractères.
 */
enum EvenementNotifiable: string
{
    // ---- Pôle Marché, vers le client --------------------------------
    case COMMANDE_CONFIRMEE = 'commande_confirmee';
    case COMMANDE_AFFECTEE = 'commande_affectee';
    case COMMANDE_EN_LIVRAISON = 'commande_en_livraison';
    case COMMANDE_LIVREE = 'commande_livree';

    // ---- Pôle Marché, vers l'agent ----------------------------------
    case MISSION_AFFECTEE = 'mission_affectee';

    // ---- Pôle Prestations -------------------------------------------
    case PRESTATION_CONFIRMEE = 'prestation_confirmee';
    case PRESTATION_LIVREE = 'prestation_livree';

    // ---- Pôle Location ----------------------------------------------
    case RESERVATION_CONFIRMEE = 'reservation_confirmee';
    case COURSE_AFFECTEE = 'course_affectee';

    /**
     * Titre de la notification.
     *
     * Il porte le numéro du dossier, que l'appelant y substitue : sans lui,
     * un client qui a deux commandes en cours ne sait pas laquelle avance.
     */
    public function titre(): string
    {
        return match ($this) {
            self::COMMANDE_CONFIRMEE => 'Commande n°%s confirmée',
            self::COMMANDE_AFFECTEE => 'Un collecteur prend votre commande n°%s',
            self::COMMANDE_EN_LIVRAISON => 'Votre commande n°%s arrive',
            self::COMMANDE_LIVREE => 'Commande n°%s livrée',
            self::MISSION_AFFECTEE => 'Nouvelle mission n°%s',
            self::PRESTATION_CONFIRMEE => 'Devis n°%s accepté',
            self::PRESTATION_LIVREE => 'Prestation n°%s livrée',
            self::RESERVATION_CONFIRMEE => 'Réservation n°%s confirmée',
            self::COURSE_AFFECTEE => 'Course n°%s à assurer',
        };
    }

    /**
     * Corps du message.
     *
     * ─────────────────────────────────────────────────────────────────────
     *  RIEN DE SENSIBLE ICI
     *
     *  Une notification s'affiche sur un écran **verrouillé**, à la vue de qui
     *  passe. « Votre commande arrive » se publie sans risque ; un montant,
     *  une adresse ou un numéro de téléphone, non.
     *
     *  C'est pourquoi aucun de ces textes ne porte de chiffre d'argent, et
     *  pourquoi l'adresse de livraison n'y figure pas — même pour l'agent, qui
     *  la trouvera dans l'application.
     * ─────────────────────────────────────────────────────────────────────
     */
    public function corps(): string
    {
        return match ($this) {
            self::COMMANDE_CONFIRMEE =>
                'Votre règlement est enregistré. Nous affectons un collecteur.',
            self::COMMANDE_AFFECTEE =>
                'Il vous appellera avant de partir au marché.',
            self::COMMANDE_EN_LIVRAISON =>
                'Le collecteur est en route vers votre adresse.',
            self::COMMANDE_LIVREE =>
                'Retrouvez le détail des dépenses dans votre espace.',
            self::MISSION_AFFECTEE =>
                'Une commande vous est affectée. Ouvrez l\'application pour la voir.',
            self::PRESTATION_CONFIRMEE =>
                'Nous vous recontactons pour la planifier.',
            self::PRESTATION_LIVREE =>
                'Vos fichiers sont disponibles dans votre espace.',
            self::RESERVATION_CONFIRMEE =>
                'Le véhicule est réservé pour vos dates.',
            self::COURSE_AFFECTEE =>
                'Une course vous est affectée. Ouvrez l\'application pour la voir.',
        };
    }

    /**
     * Version SMS : titre et corps réunis, sans mise en forme.
     *
     * Un SMS n'a ni titre ni corps, et se facture au segment de 160
     * caractères. La signature de l'agence y est indispensable — un message
     * anonyme se prend pour du démarchage.
     */
    public function sms(string $reference): string
    {
        return sprintf(
            '%s. %s Metho Services.',
            sprintf($this->titre(), $reference),
            $this->corps(),
        );
    }

    /**
     * Le destinataire est-il l'agent affecté plutôt que le client ?
     */
    public function viseLAgent(): bool
    {
        return match ($this) {
            self::MISSION_AFFECTEE, self::COURSE_AFFECTEE => true,
            default => false,
        };
    }

    /**
     * Ce changement mérite-t-il un SMS quand le destinataire n'a pas
     * l'application ?
     *
     * Trois sur neuf seulement. Le SMS se facture à l'unité et arrive sans
     * qu'on puisse le refuser : il est réservé à ce qui appelle une action ou
     * une présence — être là pour la livraison, savoir que l'argent est passé.
     */
    public function justifieUnSms(): bool
    {
        return match ($this) {
            self::COMMANDE_CONFIRMEE,
            self::COMMANDE_EN_LIVRAISON,
            self::COMMANDE_LIVREE => true,
            default => false,
        };
    }

    /**
     * Charge utile transmise à l'application, pour qu'un appui sur la
     * notification ouvre le bon écran.
     *
     * @return array<string, string>
     */
    public function donnees(string $pole, int $dossierId): array
    {
        return [
            'evenement' => $this->value,
            'pole' => $pole,
            'dossier' => (string) $dossierId,
        ];
    }
}
