<?php

namespace App\Entity;

/**
 * Dossier susceptible d'être réglé par un ou plusieurs paiements : commande du
 * pôle Marché, prestation, réservation de véhicule.
 *
 * L'interface ne porte volontairement **aucune méthode de montant**. Ce que
 * doit un client ne se lit pas sur le dossier : il se calcule, et le calcul
 * appartient aux services qui font autorité — MarcheFinanceService pour le
 * pôle Marché, App\Service\SuiviReglements pour la synthèse. Poser ici un
 * `getMontantDu()` remettrait de l'arithmétique financière dans les entités,
 * précisément ce que le projet s'interdit (voir docs/finance-marche.md).
 *
 * Elle sert donc à deux choses, et à deux choses seulement : garantir qu'un
 * paiement ne se rattache qu'à un dossier connu, et donner au suivi le client
 * à qui adresser le solde.
 */
interface Reglable extends \Stringable
{
    public function getId(): ?int;

    public function getClient(): ?Client;
}
