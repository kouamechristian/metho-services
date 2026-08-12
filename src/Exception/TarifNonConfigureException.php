<?php

namespace App\Exception;

/**
 * Levée lorsqu'un montant est demandé alors qu'aucune formule applicable
 * n'est configurée.
 *
 * L'application ne se rabat jamais sur une valeur par défaut : un prix absent
 * est une erreur de paramétrage à corriger dans le back office, pas une
 * situation à masquer par un montant nul ou inventé.
 */
class TarifNonConfigureException extends \DomainException
{
}
