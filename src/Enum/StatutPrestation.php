<?php

namespace App\Enum;

/**
 * Cycle de vie d'une prestation.
 *
 * Déroulé nominal : un devis est établi (DEVIS), le client l'accepte
 * (CONFIRMEE), la date est arrêtée (PLANIFIEE), l'équipe intervient
 * (EN_REALISATION), les livrables sont remis (LIVREE) puis la facture est
 * émise (FACTUREE). L'annulation reste possible tant que la facture n'est pas
 * partie.
 *
 * Comme pour le pôle Marché, les transitions autorisées n'ont pas vocation à
 * être déclarées ici : le jour où une machine à états `prestation` sera
 * ajoutée (voir docs/workflow-marche.md pour le modèle), elle en sera la
 * référence unique.
 */
enum StatutPrestation: string
{
    case DEVIS = 'devis';
    case CONFIRMEE = 'confirmee';
    case PLANIFIEE = 'planifiee';
    case EN_REALISATION = 'en_realisation';
    case LIVREE = 'livree';
    case FACTUREE = 'facturee';
    case ANNULEE = 'annulee';

    public function libelle(): string
    {
        return match ($this) {
            self::DEVIS => 'Devis',
            self::CONFIRMEE => 'Confirmée',
            self::PLANIFIEE => 'Planifiée',
            self::EN_REALISATION => 'En réalisation',
            self::LIVREE => 'Livrée',
            self::FACTUREE => 'Facturée',
            self::ANNULEE => 'Annulée',
        };
    }

    /**
     * Un statut final n'admet plus d'évolution.
     */
    public function estFinal(): bool
    {
        return self::FACTUREE === $this || self::ANNULEE === $this;
    }

    /**
     * À partir de la planification, la prestation est engagée : la date
     * d'intervention et l'agent qui la réalise doivent être connus.
     */
    public function estEngagee(): bool
    {
        return match ($this) {
            self::PLANIFIEE, self::EN_REALISATION, self::LIVREE, self::FACTUREE => true,
            self::DEVIS, self::CONFIRMEE, self::ANNULEE => false,
        };
    }

    /**
     * Les étapes de la frise que voit le client, dans l'ordre.
     *
     * Même principe que StatutCommandeMarche : les sept statuts internes se
     * regroupent en quatre repères. « Confirmée » et « planifiée » sont deux
     * moments distincts pour l'agence — l'accord, puis la date — et un seul
     * pour le client, qui retient que c'est calé. « Facturée » rejoint
     * « livrée » : la facture est un document, elle apparaît dans la liste
     * des pièces, pas comme une étape de réalisation.
     *
     * @return list<array{libelle: string, icone: string}>
     */
    public static function etapesDeSuivi(): array
    {
        return [
            ['libelle' => 'Devis', 'icone' => 'request_quote'],
            ['libelle' => 'Planifiée', 'icone' => 'event_available'],
            ['libelle' => 'En réalisation', 'icone' => 'movie'],
            ['libelle' => 'Livrée', 'icone' => 'task_alt'],
        ];
    }

    /**
     * Rang du statut dans etapesDeSuivi(), ou null pour une prestation
     * annulée — une frise n'a alors plus rien à raconter.
     */
    public function rangDeSuivi(): ?int
    {
        return match ($this) {
            self::DEVIS => 0,
            self::CONFIRMEE, self::PLANIFIEE => 1,
            self::EN_REALISATION => 2,
            self::LIVREE, self::FACTUREE => 3,
            self::ANNULEE => null,
        };
    }

    /**
     * Suffixe de classe CSS pour les badges du back office.
     */
    public function couleur(): string
    {
        return match ($this) {
            self::LIVREE, self::FACTUREE => 'creation',
            self::ANNULEE => 'suppression',
            default => 'modification',
        };
    }
}
