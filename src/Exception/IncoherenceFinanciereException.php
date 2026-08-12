<?php

namespace App\Exception;

/**
 * Levée lorsque les comptes d'une commande Marché ne tombent pas juste.
 *
 * Un écart entre le budget confié, les dépenses et la monnaie rendue porte
 * sur l'argent d'un client : il doit interrompre le traitement et non être
 * arrondi, ignoré ou corrigé silencieusement.
 */
class IncoherenceFinanciereException extends \DomainException
{
}
