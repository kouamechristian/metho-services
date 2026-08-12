<?php

namespace App\Passerelle;

/**
 * Référence que l'application attache à une transaction et transmet à
 * l'opérateur.
 *
 * C'est le fil qui relie une notification à son règlement : l'opérateur nous
 * la renvoie telle quelle, et c'est la seule chose qui permette de savoir
 * quel paiement confirmer. Elle doit donc être **unique** et **imprévisible** —
 * une référence devinable permettrait de sonder l'existence de transactions.
 *
 * Le format retenu est l'UUID v4, non par goût mais par nécessité : MTN MoMo
 * l'exige dans son en-tête `X-Reference-Id`. Wave et Orange Money acceptent
 * une chaîne libre, un format unique pour les trois évite un cas particulier.
 */
final class ReferenceInterne
{
    /**
     * UUID v4 tiré du générateur cryptographique du système.
     *
     * Écrit à la main plutôt que par une dépendance : seize octets aléatoires
     * et deux masques de bits ne justifient pas d'ajouter une bibliothèque au
     * projet.
     */
    public static function generer(): string
    {
        $octets = random_bytes(16);

        // Version 4 (aléatoire) sur le 7e octet, variante RFC 4122 sur le 9e.
        $octets[6] = chr((ord($octets[6]) & 0x0F) | 0x40);
        $octets[8] = chr((ord($octets[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($octets), 4));
    }

    /**
     * La chaîne a-t-elle la forme d'une référence produite ici ? Sert à
     * écarter d'emblée une notification dont l'identifiant ne peut pas être
     * l'un des nôtres, sans interroger la base.
     */
    public static function estValide(string $reference): bool
    {
        return 1 === preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $reference,
        );
    }
}
