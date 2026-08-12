<?php

namespace App\Enum;

/**
 * Cycle de vie d'une réservation de véhicule.
 *
 * Déroulé nominal : le client demande un véhicule sur une période (DEMANDE),
 * l'agence valide et engage le véhicule (CONFIRMEE), le véhicule part
 * (EN_COURS) puis revient (TERMINEE). L'annulation reste possible tant que le
 * véhicule n'est pas rentré.
 *
 * Comme pour les autres pôles, les transitions autorisées ne sont pas
 * déclarées ici : la machine à états `reservation` de
 * config/packages/workflow.yaml en est la référence unique.
 */
enum StatutReservation: string
{
    case DEMANDE = 'demande';
    case CONFIRMEE = 'confirmee';
    case EN_COURS = 'en_cours';
    case TERMINEE = 'terminee';
    case ANNULEE = 'annulee';

    public function libelle(): string
    {
        return match ($this) {
            self::DEMANDE => 'Demande',
            self::CONFIRMEE => 'Confirmée',
            self::EN_COURS => 'En cours',
            self::TERMINEE => 'Terminée',
            self::ANNULEE => 'Annulée',
        };
    }

    /**
     * Un statut final n'admet plus d'évolution.
     */
    public function estFinal(): bool
    {
        return self::TERMINEE === $this || self::ANNULEE === $this;
    }

    /**
     * Les étapes de la frise que voit le client, dans l'ordre.
     *
     * Ici, les quatre statuts non finaux correspondent un pour un aux quatre
     * repères : rien à regrouper, à la différence des commandes Marché et des
     * prestations. La méthode existe malgré tout, pour que les trois pôles
     * répondent de la même façon au gabarit partagé.
     *
     * @return list<array{libelle: string, icone: string}>
     */
    public static function etapesDeSuivi(): array
    {
        return [
            ['libelle' => 'Demande', 'icone' => 'pending_actions'],
            ['libelle' => 'Confirmée', 'icone' => 'event_available'],
            ['libelle' => 'En cours', 'icone' => 'directions_car'],
            ['libelle' => 'Terminée', 'icone' => 'task_alt'],
        ];
    }

    /**
     * Rang du statut dans etapesDeSuivi(), ou null pour une réservation
     * annulée.
     */
    public function rangDeSuivi(): ?int
    {
        return match ($this) {
            self::DEMANDE => 0,
            self::CONFIRMEE => 1,
            self::EN_COURS => 2,
            self::TERMINEE => 3,
            self::ANNULEE => null,
        };
    }

    /**
     * Statuts qui **immobilisent** le véhicule : ils interdisent toute autre
     * réservation ferme sur la même période.
     *
     * Une DEMANDE n'immobilise rien — deux clients peuvent solliciter le même
     * véhicule aux mêmes dates, l'agence n'en confirmera qu'un. C'est la
     * confirmation qui tranche, et App\Service\VerificateurDisponibilite qui
     * l'empêche lorsque le créneau est déjà pris.
     */
    public function immobiliseLeVehicule(): bool
    {
        return match ($this) {
            self::CONFIRMEE, self::EN_COURS => true,
            self::DEMANDE, self::TERMINEE, self::ANNULEE => false,
        };
    }

    /**
     * Statuts pour lesquels la réservation est engagée : le chauffeur doit
     * être connu si la prestation en comporte un.
     */
    public function estEngagee(): bool
    {
        return match ($this) {
            self::CONFIRMEE, self::EN_COURS, self::TERMINEE => true,
            self::DEMANDE, self::ANNULEE => false,
        };
    }

    /**
     * Statuts fermes de l'énumération, sous forme de liste — les requêtes de
     * recherche de conflit s'en servent comme paramètre.
     *
     * @return list<self>
     */
    public static function immobilisants(): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $statut): bool => $statut->immobiliseLeVehicule(),
        ));
    }

    /**
     * Suffixe de classe CSS pour les badges du back office.
     */
    public function couleur(): string
    {
        return match ($this) {
            self::TERMINEE => 'creation',
            self::ANNULEE => 'suppression',
            default => 'modification',
        };
    }
}
