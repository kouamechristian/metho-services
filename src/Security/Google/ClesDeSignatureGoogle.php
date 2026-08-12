<?php

namespace App\Security\Google;

/**
 * Fournit les clés publiques avec lesquelles Google signe ses jetons
 * d'identité.
 *
 * L'interface existe pour que le vérificateur soit éprouvable : les tests lui
 * donnent une paire de clés qu'ils maîtrisent et forgent leurs propres
 * jetons — valides, expirés, mal signés, destinés à une autre application.
 * Sans cela, on ne pourrait vérifier le vérificateur qu'en appelant Google.
 */
interface ClesDeSignatureGoogle
{
    /**
     * Clé publique portant cet identifiant (`kid` de l'en-tête du jeton), au
     * format PEM, ou null si Google ne publie aucune clé de ce nom.
     *
     * L'implémentation doit tenir compte de la **rotation** : Google renouvelle
     * ses clés régulièrement, et un identifiant inconnu peut simplement
     * signifier que le jeu en cache a vieilli.
     */
    public function clePublique(string $identifiant): ?string;
}
