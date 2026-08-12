<?php

namespace App\Exception;

/**
 * Levée lorsqu'une notification de paiement ne peut pas être authentifiée :
 * signature absente, mal formée, erronée, ou horodatage hors tolérance.
 *
 * Le message reste volontairement laconique côté réponse HTTP : il ne faut
 * rien apprendre à qui sonde l'endpoint. Le détail va au journal.
 */
class SignatureWebhookInvalideException extends \RuntimeException
{
}
