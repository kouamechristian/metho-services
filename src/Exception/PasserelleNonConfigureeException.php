<?php

namespace App\Exception;

/**
 * Levée lorsqu'une passerelle de paiement est sollicitée sans disposer de ses
 * clés d'accès.
 *
 * L'application ne se rabat sur aucun mode dégradé : une clé absente est une
 * erreur de déploiement à corriger dans l'environnement, pas une situation à
 * masquer. Un webhook sans secret de vérification est refusé pour la même
 * raison — accepter une notification non authentifiée reviendrait à laisser
 * quiconque déclarer un paiement confirmé.
 *
 * Voir docs/paiements.md.
 */
class PasserelleNonConfigureeException extends \RuntimeException
{
}
