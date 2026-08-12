<?php

namespace App\Enum;

/**
 * Cycle de vie d'une commande du pôle Marché.
 *
 * Déroulé nominal : le client passe commande (NOUVELLE), confie son budget
 * (PAYEE), un collecteur lui est affecté (AFFECTEE), celui-ci part faire les
 * achats (EN_COURSE), les termine (ACHATS_TERMINES), part livrer
 * (EN_LIVRAISON) puis livre (LIVREE). L'annulation reste possible tant que la
 * livraison n'a pas eu lieu.
 *
 * Les transitions autorisées ne sont PAS déclarées ici : elles sont définies
 * une seule fois, dans la machine à états `commande_marche`
 * (config/packages/workflow.yaml). Pour savoir ce qui est possible, on
 * interroge le workflow, jamais cette énumération.
 */
enum StatutCommandeMarche: string
{
    case NOUVELLE = 'nouvelle';
    case PAYEE = 'payee';
    case AFFECTEE = 'affectee';
    case EN_COURSE = 'en_course';
    case ACHATS_TERMINES = 'achats_termines';
    case EN_LIVRAISON = 'en_livraison';
    case LIVREE = 'livree';
    case ANNULEE = 'annulee';

    public function libelle(): string
    {
        return match ($this) {
            self::NOUVELLE => 'Nouvelle',
            self::PAYEE => 'Payée',
            self::AFFECTEE => 'Affectée',
            self::EN_COURSE => 'En course',
            self::ACHATS_TERMINES => 'Achats terminés',
            self::EN_LIVRAISON => 'En livraison',
            self::LIVREE => 'Livrée',
            self::ANNULEE => 'Annulée',
        };
    }

    /**
     * Un statut final n'admet plus aucune transition.
     */
    public function estFinal(): bool
    {
        return self::LIVREE === $this || self::ANNULEE === $this;
    }

    /**
     * À partir de ce statut, la commande doit avoir un collecteur affecté.
     */
    public function exigeUnAgent(): bool
    {
        return match ($this) {
            self::AFFECTEE, self::EN_COURSE, self::ACHATS_TERMINES,
            self::EN_LIVRAISON, self::LIVREE => true,
            self::NOUVELLE, self::PAYEE, self::ANNULEE => false,
        };
    }

    /**
     * Les étapes de la frise que voit le client, dans l'ordre.
     *
     * ─────────────────────────────────────────────────────────────────────
     *  POURQUOI QUATRE ÉTAPES POUR SEPT STATUTS
     *
     *  Le cycle de vie interne distingue « affectée », « en course » et
     *  « achats terminés » : trois moments qui comptent pour l'agence, et
     *  aucun pour le client, qui n'en retient qu'une chose — son collecteur
     *  est au marché. Les lui montrer séparément ferait passer une frise pour
     *  un organigramme.
     *
     *  La maquette en prévoyait trois. Une quatrième a été ajoutée :
     *  « en livraison » est le seul statut qui réponde à la question que le
     *  client se pose vraiment — c'est parti, ça arrive. La fondre dans
     *  « livrée » afficherait la commande comme remise alors qu'elle est
     *  encore en route.
     *
     *  Le regroupement vit ici, et non dans un gabarit : c'est une règle
     *  métier, et le `match` exhaustif ci-dessous oblige à trancher le cas du
     *  jour où un statut sera ajouté.
     * ─────────────────────────────────────────────────────────────────────
     *
     * @return list<array{libelle: string, icone: string}>
     */
    public static function etapesDeSuivi(): array
    {
        return [
            ['libelle' => 'Confirmée', 'icone' => 'check_circle'],
            ['libelle' => 'En collecte', 'icone' => 'shopping_basket'],
            ['libelle' => 'En livraison', 'icone' => 'local_shipping'],
            ['libelle' => 'Livrée', 'icone' => 'home'],
        ];
    }

    /**
     * Rang du statut dans etapesDeSuivi(), ou null pour une commande annulée
     * — une frise n'a alors plus rien à raconter.
     */
    public function rangDeSuivi(): ?int
    {
        return match ($this) {
            self::NOUVELLE, self::PAYEE => 0,
            self::AFFECTEE, self::EN_COURSE, self::ACHATS_TERMINES => 1,
            self::EN_LIVRAISON => 2,
            self::LIVREE => 3,
            self::ANNULEE => null,
        };
    }

    /**
     * Suffixe de classe CSS pour les badges du back office.
     */
    public function couleur(): string
    {
        return match ($this) {
            self::LIVREE => 'creation',
            self::ANNULEE => 'suppression',
            default => 'modification',
        };
    }
}
