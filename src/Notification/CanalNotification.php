<?php

namespace App\Notification;

/**
 * Contrat commun aux moyens d'atteindre quelqu'un.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  MÊME PARTI PRIS QUE POUR LES PASSERELLES DE PAIEMENT
 *
 *  Push et SMS n'ont rien de commun : l'un s'adresse à des appareils et
 *  échoue jeton par jeton, l'autre à un numéro et se facture au segment.
 *  Cette interface est la frontière derrière laquelle ces différences restent
 *  enfermées — App\Notification\ServiceNotifications ne connaît que
 *  `Destinataire` et `EvenementNotifiable`.
 *
 *  Les implémentations sont collectées automatiquement par le conteneur
 *  (voir config/services.yaml) : ajouter WhatsApp demain consistera à écrire
 *  une classe, et rien d'autre.
 * ─────────────────────────────────────────────────────────────────────────
 */
interface CanalNotification
{
    /**
     * Nom court, pour les traces et la configuration : « push », « sms ».
     */
    public function nom(): string;

    /**
     * Le canal a-t-il ses clés ?
     *
     * Un canal non configuré est ignoré en silence par le service, qui se
     * rabat sur les autres. C'est ce qui permet de déployer sans passerelle
     * SMS sans que rien ne casse.
     */
    public function estConfigure(): bool;

    /**
     * Ce destinataire est-il atteignable par ce canal ?
     *
     * Distinct de [estConfigure] : le canal peut fonctionner sans que ce
     * destinataire-là soit joignable — un client sans téléphone, un compte
     * sans appareil enregistré.
     */
    public function peutJoindre(Destinataire $destinataire): bool;

    /**
     * Envoie le message.
     *
     * **Ne lève jamais.** Une notification est un service rendu, pas une
     * opération métier : son échec ne doit ni remonter à l'appelant, ni
     * faire échouer la transaction qui l'a déclenchée. Les pannes sont
     * journalisées et le résultat rend simplement `false`.
     */
    public function envoyer(Destinataire $destinataire, MessageNotification $message): bool;
}
