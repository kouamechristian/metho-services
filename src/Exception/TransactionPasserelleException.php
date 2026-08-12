<?php

namespace App\Exception;

/**
 * Levée lorsqu'un échange avec une passerelle échoue : opérateur injoignable,
 * refus, ou réponse inexploitable.
 *
 * Distincte de PasserelleNonConfigureeException, qui relève du déploiement :
 * celle-ci décrit un incident d'exploitation, souvent transitoire, dont
 * l'utilisateur doit être informé sans que le règlement soit perdu.
 */
class TransactionPasserelleException extends \RuntimeException
{
}
