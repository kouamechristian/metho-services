<?php

namespace App\Passerelle;

use App\Enum\MoyenPaiement;
use App\Exception\PasserelleNonConfigureeException;

/**
 * Registre des passerelles disponibles.
 *
 * Les implémentations sont collectées automatiquement par le conteneur
 * (`#[AutoconfigureTag]` sur l'interface, voir config/services.yaml) : ajouter
 * un opérateur consiste à écrire sa classe, et rien d'autre. Aucune liste
 * n'est à tenir à jour ici.
 *
 * Le registre est aussi le seul endroit qui sache traduire un segment d'URL —
 * « wave », « orange-money » — en moyen de paiement, ce dont le contrôleur de
 * webhooks a besoin.
 */
final class Passerelles
{
    /** @var array<string, PaymentGatewayInterface> */
    private array $parMoyen = [];

    /**
     * @param iterable<PaymentGatewayInterface> $passerelles
     */
    public function __construct(iterable $passerelles)
    {
        foreach ($passerelles as $passerelle) {
            $this->parMoyen[$passerelle->moyen()->value] = $passerelle;
        }
    }

    /**
     * Passerelle couvrant ce moyen de paiement.
     *
     * @throws PasserelleNonConfigureeException si aucune implémentation ne le couvre
     */
    public function pour(MoyenPaiement $moyen): PaymentGatewayInterface
    {
        return $this->parMoyen[$moyen->value]
            ?? throw new PasserelleNonConfigureeException(sprintf(
                'Aucune passerelle ne couvre le moyen de paiement « %s ».',
                $moyen->libelle(),
            ));
    }

    public function couvre(MoyenPaiement $moyen): bool
    {
        return isset($this->parMoyen[$moyen->value]);
    }

    /**
     * Résout le segment d'URL d'un webhook. Les tirets sont admis en plus des
     * soulignés : « orange-money » comme « orange_money ».
     *
     * @throws PasserelleNonConfigureeException si le segment ne désigne rien
     */
    public function parSegment(string $segment): PaymentGatewayInterface
    {
        $moyen = MoyenPaiement::tryFrom(str_replace('-', '_', strtolower(trim($segment))));

        if (null === $moyen) {
            throw new PasserelleNonConfigureeException(sprintf(
                'Aucun opérateur ne correspond au segment « %s ».',
                $segment,
            ));
        }

        return $this->pour($moyen);
    }

    /**
     * Passerelles réellement utilisables, clés à l'appui. Sert au back office
     * pour n'offrir que les moyens de paiement opérationnels.
     *
     * @return list<PaymentGatewayInterface>
     */
    public function configurees(): array
    {
        return array_values(array_filter(
            $this->parMoyen,
            static fn (PaymentGatewayInterface $p): bool => $p->estConfiguree(),
        ));
    }

    /**
     * @return list<MoyenPaiement>
     */
    public function moyensDisponibles(): array
    {
        return array_map(
            static fn (PaymentGatewayInterface $p): MoyenPaiement => $p->moyen(),
            $this->configurees(),
        );
    }
}
