<?php

namespace App\Security;

use App\Entity\User;

/**
 * Catalogue des habilitations de l'application et matrice rôles / permissions.
 *
 * Cette classe est la SOURCE DE VÉRITÉ unique : le voter s'y réfère pour
 * accorder ou refuser un accès, et docs/permissions.md n'en est que la
 * transcription lisible (la cohérence des deux est vérifiée par
 * tests/Security/PermissionVoterTest.php).
 *
 * Usage :
 *   PHP   : #[IsGranted(Permission::FACTURE_CREATE)]
 *           $this->denyAccessUnlessGranted(Permission::COLLECTE_VALIDATE);
 *   Twig  : {% if is_granted('FACTURE_CREATE') %}…{% endif %}
 *   YAML  : access_control: - { path: ^/admin, roles: BACKOFFICE_ACCESS }
 *
 * Pour ajouter une habilitation : déclarer la constante, l'ajouter à
 * matrix(), puis mettre à jour docs/permissions.md.
 */
final class Permission
{
    // --- Accès aux espaces ------------------------------------------------
    public const BACKOFFICE_ACCESS = 'BACKOFFICE_ACCESS';
    public const ESPACE_CLIENT_ACCESS = 'ESPACE_CLIENT_ACCESS';

    // --- Fiches clients ---------------------------------------------------
    public const CLIENT_VIEW = 'CLIENT_VIEW';
    public const CLIENT_MANAGE = 'CLIENT_MANAGE';

    // --- Comptes du personnel et des clients ------------------------------
    public const USER_LIST = 'USER_LIST';
    public const USER_CREATE = 'USER_CREATE';
    public const USER_EDIT = 'USER_EDIT';
    public const USER_TOGGLE_ACTIVE = 'USER_TOGGLE_ACTIVE';

    // --- Pôle Marché ------------------------------------------------------
    public const MARCHE_VIEW = 'MARCHE_VIEW';
    public const MARCHE_CREATE = 'MARCHE_CREATE';
    public const MARCHE_EDIT = 'MARCHE_EDIT';
    public const MARCHE_SUBMIT = 'MARCHE_SUBMIT';

    // Pilotage d'une commande Marché — une habilitation par étape du
    // workflow, appliquée par App\Security\TransitionCommandeMarcheGuard.
    public const MARCHE_COMMANDE_PAYER = 'MARCHE_COMMANDE_PAYER';
    public const MARCHE_COMMANDE_AFFECTER = 'MARCHE_COMMANDE_AFFECTER';
    public const MARCHE_COMMANDE_EXECUTER = 'MARCHE_COMMANDE_EXECUTER';
    public const MARCHE_COMMANDE_ANNULER = 'MARCHE_COMMANDE_ANNULER';

    // --- Pôle Prestations -------------------------------------------------
    public const PRESTATION_VIEW = 'PRESTATION_VIEW';
    public const PRESTATION_CREATE = 'PRESTATION_CREATE';
    public const PRESTATION_EDIT = 'PRESTATION_EDIT';

    // Pilotage d'une prestation — une habilitation par étape du workflow,
    // appliquée par App\Security\TransitionPrestationGuard.
    public const PRESTATION_CONFIRMER = 'PRESTATION_CONFIRMER';
    public const PRESTATION_PLANIFIER = 'PRESTATION_PLANIFIER';
    public const PRESTATION_REALISER = 'PRESTATION_REALISER';
    public const PRESTATION_FACTURER = 'PRESTATION_FACTURER';
    public const PRESTATION_ANNULER = 'PRESTATION_ANNULER';
    public const COLLECTE_RECORD = 'COLLECTE_RECORD';
    public const COLLECTE_VALIDATE = 'COLLECTE_VALIDATE';

    // --- Pôle Location de véhicules ---------------------------------------
    public const VEHICULE_VIEW = 'VEHICULE_VIEW';
    public const VEHICULE_MANAGE = 'VEHICULE_MANAGE';
    public const RESERVATION_VIEW = 'RESERVATION_VIEW';
    public const RESERVATION_CREATE = 'RESERVATION_CREATE';
    public const RESERVATION_VALIDATE = 'RESERVATION_VALIDATE';
    public const COURSE_UPDATE_STATUS = 'COURSE_UPDATE_STATUS';

    // --- Facturation et comptabilité --------------------------------------
    // Le devis est un acte commercial, la facture un acte comptable : les
    // deux habilitations sont distinctes, et ne visent pas les mêmes rôles.
    public const DEVIS_CREATE = 'DEVIS_CREATE';
    public const FACTURE_VIEW = 'FACTURE_VIEW';
    public const FACTURE_CREATE = 'FACTURE_CREATE';
    public const FACTURE_VALIDATE = 'FACTURE_VALIDATE';
    public const PAIEMENT_RECORD = 'PAIEMENT_RECORD';
    public const RAPPORT_FINANCIER_VIEW = 'RAPPORT_FINANCIER_VIEW';

    // --- Tarification -----------------------------------------------------
    public const TARIF_VIEW = 'TARIF_VIEW';
    public const TARIF_MANAGE = 'TARIF_MANAGE';

    // --- Paramétrage et supervision ---------------------------------------
    public const PARAMETRES_MANAGE = 'PARAMETRES_MANAGE';
    public const AUDIT_LOG_VIEW = 'AUDIT_LOG_VIEW';
    public const TABLEAU_BORD_VIEW = 'TABLEAU_BORD_VIEW';

    /**
     * Matrice des habilitations : permission => rôles qui l'accordent.
     *
     * Les rôles sont évalués APRÈS application de la hiérarchie : citer
     * ROLE_PERSONNEL accorde donc la permission à tous les collaborateurs.
     * ROLE_ADMIN dispose de toute la matrice par construction (voir
     * PermissionVoter) ; il n'est cité que pour les permissions dont il est
     * le seul détenteur, afin que la matrice reste lisible telle quelle.
     *
     * @return array<string, list<string>>
     */
    public static function matrix(): array
    {
        return [
            // Accès aux espaces
            self::BACKOFFICE_ACCESS => [User::ROLE_PERSONNEL],
            self::ESPACE_CLIENT_ACCESS => [User::ROLE_CLIENT],

            // Fiches clients — le répertoire commercial de l'agence. Le
            // comptable les consulte pour ses relances, l'encadrement les tient
            // à jour ; les agents de terrain n'en ont pas l'usage.
            self::CLIENT_VIEW => [User::ROLE_SUPERVISEUR, User::ROLE_COMPTABLE],
            self::CLIENT_MANAGE => [User::ROLE_SUPERVISEUR],

            // Comptes
            self::USER_LIST => [User::ROLE_SUPERVISEUR],
            self::USER_CREATE => [User::ROLE_ADMIN],
            self::USER_EDIT => [User::ROLE_ADMIN],
            self::USER_TOGGLE_ACTIVE => [User::ROLE_ADMIN],

            // Pôle Marché
            self::MARCHE_VIEW => [
                User::ROLE_SUPERVISEUR,
                User::ROLE_COMPTABLE,
                // Le collecteur doit voir la commande qu'il exécute.
                User::ROLE_AGENT_COLLECTEUR,
            ],
            self::MARCHE_CREATE => [User::ROLE_SUPERVISEUR],
            self::MARCHE_EDIT => [User::ROLE_SUPERVISEUR],
            // Le dépôt engage l'entreprise : réservé à l'administration.
            self::MARCHE_SUBMIT => [User::ROLE_ADMIN],

            // Encaissement du budget : geste de caisse.
            self::MARCHE_COMMANDE_PAYER => [User::ROLE_SUPERVISEUR, User::ROLE_COMPTABLE],
            // Répartition du travail : encadrement.
            self::MARCHE_COMMANDE_AFFECTER => [User::ROLE_SUPERVISEUR],
            // Exécution sur le terrain. Le collecteur ne l'obtient que sur
            // les commandes qui lui sont affectées — affinage par sujet dans
            // PermissionVoter, d'où son absence de cette liste.
            self::MARCHE_COMMANDE_EXECUTER => [User::ROLE_SUPERVISEUR],
            self::MARCHE_COMMANDE_ANNULER => [User::ROLE_SUPERVISEUR],

            // Pôle Prestations
            self::PRESTATION_VIEW => [
                User::ROLE_SUPERVISEUR,
                User::ROLE_AGENT_COLLECTEUR,
                User::ROLE_COMPTABLE,
                User::ROLE_CLIENT,
            ],
            self::PRESTATION_CREATE => [User::ROLE_SUPERVISEUR],
            self::PRESTATION_EDIT => [User::ROLE_SUPERVISEUR],

            // Acceptation du devis puis organisation : encadrement.
            self::PRESTATION_CONFIRMER => [User::ROLE_SUPERVISEUR],
            self::PRESTATION_PLANIFIER => [User::ROLE_SUPERVISEUR],
            // Réalisation et dépôt des livrables. L'agent affecté l'obtient
            // sur sa seule prestation — affinage par sujet dans
            // PermissionVoter, d'où son absence de cette liste.
            self::PRESTATION_REALISER => [User::ROLE_SUPERVISEUR],
            // L'émission de la facture relève de la comptabilité.
            self::PRESTATION_FACTURER => [User::ROLE_COMPTABLE],
            self::PRESTATION_ANNULER => [User::ROLE_SUPERVISEUR],
            // Saisie terrain par l'agent, validation par l'encadrement :
            // séparation volontaire des tâches.
            self::COLLECTE_RECORD => [User::ROLE_AGENT_COLLECTEUR],
            self::COLLECTE_VALIDATE => [User::ROLE_SUPERVISEUR],

            // Pôle Location de véhicules
            self::VEHICULE_VIEW => [User::ROLE_SUPERVISEUR, User::ROLE_CHAUFFEUR],
            self::VEHICULE_MANAGE => [User::ROLE_SUPERVISEUR],
            self::RESERVATION_VIEW => [
                User::ROLE_SUPERVISEUR,
                User::ROLE_CHAUFFEUR,
                User::ROLE_COMPTABLE,
                User::ROLE_CLIENT,
            ],
            self::RESERVATION_CREATE => [User::ROLE_SUPERVISEUR, User::ROLE_CLIENT],
            self::RESERVATION_VALIDATE => [User::ROLE_SUPERVISEUR],
            self::COURSE_UPDATE_STATUS => [User::ROLE_CHAUFFEUR],

            // Facturation et comptabilité
            // Le devis engage commercialement, non comptablement : il relève
            // de qui négocie le dossier.
            self::DEVIS_CREATE => [User::ROLE_SUPERVISEUR, User::ROLE_COMPTABLE],
            self::FACTURE_VIEW => [User::ROLE_COMPTABLE, User::ROLE_SUPERVISEUR, User::ROLE_CLIENT],
            self::FACTURE_CREATE => [User::ROLE_COMPTABLE],
            self::FACTURE_VALIDATE => [User::ROLE_COMPTABLE],
            self::PAIEMENT_RECORD => [User::ROLE_COMPTABLE],
            self::RAPPORT_FINANCIER_VIEW => [User::ROLE_COMPTABLE],

            // Tarification — la grille des prix engage l'entreprise sur tous
            // les pôles à la fois : consultation comme modification restent
            // à l'administration.
            self::TARIF_VIEW => [User::ROLE_ADMIN],
            self::TARIF_MANAGE => [User::ROLE_ADMIN],

            // Paramétrage et supervision
            self::PARAMETRES_MANAGE => [User::ROLE_ADMIN],
            // Le journal d'audit trace l'activité de tous les collaborateurs :
            // sa consultation reste réservée à l'administration.
            self::AUDIT_LOG_VIEW => [User::ROLE_ADMIN],
            // Le tableau de bord de pilotage réunit le chiffre d'affaires des
            // trois pôles et l'activité nominative des agents : c'est une vue
            // d'encadrement, pas un écran de travail.
            self::TABLEAU_BORD_VIEW => [User::ROLE_SUPERVISEUR],
        ];
    }

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return array_keys(self::matrix());
    }

    public static function exists(string $permission): bool
    {
        return isset(self::matrix()[$permission]);
    }

    /**
     * @return list<string>
     */
    public static function rolesFor(string $permission): array
    {
        return self::matrix()[$permission] ?? [];
    }
}
