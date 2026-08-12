<?php

namespace App\Exception;

/**
 * Levée lorsqu'une inscription ne peut pas aboutir : adresse déjà prise,
 * mot de passe trop court, données invalides.
 *
 * L'exception porte le **détail par champ** : une application mobile peut
 * alors surligner le bon champ de son formulaire, ce qu'un message global ne
 * permet pas.
 */
class InscriptionRefuseeException extends \DomainException
{
    /**
     * @param list<array{champ: string, message: string}>|list<string> $details
     */
    public function __construct(
        string $message,
        private readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    /**
     * @return list<array{champ: string, message: string}>
     */
    public function getDetails(): array
    {
        $details = [];

        foreach ($this->details as $detail) {
            // Un simple nom de champ vaut pour « ce champ est en cause » ; le
            // message est alors celui de l'exception.
            $details[] = is_string($detail)
                ? ['champ' => $detail, 'message' => $this->getMessage()]
                : $detail;
        }

        return $details;
    }
}
