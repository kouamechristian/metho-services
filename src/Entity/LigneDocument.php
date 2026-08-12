<?php

namespace App\Entity;

/**
 * Ligne détaillée d'un devis ou d'une facture.
 *
 * Ce n'est **pas** une entité : les lignes sont recopiées dans le document au
 * moment de son émission et conservées en JSON. Un devis établi il y a deux ans
 * doit se rouvrir tel quel, même si la prestation a changé depuis, si la
 * formule a été renommée ou si le véhicule a quitté le parc. C'est le même
 * principe que MontantFige, appliqué à la présentation.
 *
 * Toutes les valeurs sont des entiers en FCFA, sauf la quantité.
 *
 * Une ligne peut être **hors taxe de plein droit** : le budget confié d'une
 * commande Marché et la caution d'une location ne sont pas des prestations de
 * service, ils ne supportent donc aucune TVA. Le drapeau `taxable` porte cette
 * distinction, et c'est lui qui garantit qu'aucune taxe ne s'applique à
 * l'argent du client.
 */
final class LigneDocument
{
    public function __construct(
        public readonly string $designation,
        public readonly int $prixUnitaire,
        public readonly float $quantite = 1.0,
        public readonly bool $taxable = true,
        public readonly ?string $detail = null,
        /**
         * Ligne purement informative : elle est imprimée mais n'entre dans
         * aucun total. Sert à montrer la monnaie rendue d'une commande Marché
         * sans la compter deux fois.
         */
        public readonly bool $informative = false,
    ) {
    }

    /**
     * Montant de la ligne. Une ligne informative ne pèse rien.
     */
    public function total(): int
    {
        if ($this->informative) {
            return 0;
        }

        return (int) round($this->prixUnitaire * $this->quantite);
    }

    /**
     * Assiette taxable de la ligne : nulle pour une ligne hors taxe de plein
     * droit ou informative.
     */
    public function baseTaxable(): int
    {
        return $this->taxable ? $this->total() : 0;
    }

    public function quantiteLisible(): string
    {
        return $this->quantite === floor($this->quantite)
            ? (string) (int) $this->quantite
            : rtrim(rtrim(number_format($this->quantite, 2, ',', ' '), '0'), ',');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'designation' => $this->designation,
            'prixUnitaire' => $this->prixUnitaire,
            'quantite' => $this->quantite,
            'taxable' => $this->taxable,
            'detail' => $this->detail,
            'informative' => $this->informative,
        ];
    }

    /**
     * @param array<string, mixed> $donnees
     */
    public static function fromArray(array $donnees): self
    {
        return new self(
            designation: (string) ($donnees['designation'] ?? ''),
            prixUnitaire: (int) ($donnees['prixUnitaire'] ?? 0),
            quantite: (float) ($donnees['quantite'] ?? 1),
            taxable: (bool) ($donnees['taxable'] ?? true),
            detail: isset($donnees['detail']) ? (string) $donnees['detail'] : null,
            informative: (bool) ($donnees['informative'] ?? false),
        );
    }
}
