<?php

namespace App\DataFixtures;

/**
 * Vocabulaire du jeu de données de test.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  POURQUOI DES CONSTANTES PLUTÔT QUE DES CHAÎNES
 *
 *  Un test qui écrit `getReference('vehicule-libre')` échoue à l'exécution,
 *  et seulement à l'exécution, si la fixture renomme la référence. Un test
 *  qui écrit `JeuDeDonnees::VEHICULE_LIBRE` ne compile plus — l'erreur
 *  remonte à l'analyse statique, avant que la suite ne tourne.
 *
 *  Les mots de passe sont ici pour la même raison : les tests fonctionnels
 *  s'authentifient réellement, et doivent connaître les identifiants du jeu.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * Le jeu est **déterministe** : aucune donnée aléatoire, aucune date « il y a
 * trois jours » calculée au moment de la génération. Les périodes s'expriment
 * en jours par rapport à un pivot fixe (voir `pivot()`), ce qui permet à un
 * test d'affirmer qu'un créneau est pris ou libre sans que le résultat dépende
 * du jour où la suite est lancée.
 */
final class JeuDeDonnees
{
    // -----------------------------------------------------------------
    //  Comptes — le mot de passe est commun, il n'y a rien à protéger ici
    // -----------------------------------------------------------------

    public const MOT_DE_PASSE = 'motdepasse-de-test';

    public const EMAIL_ADMIN = 'admin@metho-services.test';
    public const EMAIL_SUPERVISEUR = 'superviseur@metho-services.test';
    public const EMAIL_COMPTABLE = 'comptable@metho-services.test';
    public const EMAIL_COLLECTEUR = 'collecteur@metho-services.test';
    public const EMAIL_CHAUFFEUR = 'chauffeur@metho-services.test';
    public const EMAIL_CHAUFFEUR_EN_CONGE = 'chauffeur.conge@metho-services.test';
    public const EMAIL_CLIENT = 'client@metho-services.test';
    public const EMAIL_CLIENT_SANS_DOSSIER = 'client.vierge@metho-services.test';
    public const EMAIL_COMPTE_DESACTIVE = 'desactive@metho-services.test';

    public const USER_ADMIN = 'user-admin';
    public const USER_SUPERVISEUR = 'user-superviseur';
    public const USER_COMPTABLE = 'user-comptable';
    public const USER_COLLECTEUR = 'user-collecteur';
    public const USER_CHAUFFEUR = 'user-chauffeur';
    public const USER_CHAUFFEUR_EN_CONGE = 'user-chauffeur-conge';
    public const USER_CLIENT = 'user-client';
    public const USER_CLIENT_SANS_DOSSIER = 'user-client-sans-dossier';
    public const USER_DESACTIVE = 'user-desactive';

    public const AGENT_COLLECTEUR = 'agent-collecteur';
    public const AGENT_CHAUFFEUR = 'agent-chauffeur';
    public const AGENT_CHAUFFEUR_EN_CONGE = 'agent-chauffeur-conge';

    // -----------------------------------------------------------------
    //  Clients
    // -----------------------------------------------------------------

    /** Client titulaire d'un compte, porteur de tous les dossiers. */
    public const CLIENT_PRINCIPAL = 'client-principal';

    /** Client titulaire d'un compte, mais sans aucun dossier. */
    public const CLIENT_SANS_DOSSIER = 'client-sans-dossier';

    /**
     * Client de comptoir, sans compte de connexion — le cas le plus courant.
     * Sert à vérifier qu'un dossier peut vivre sans espace client, et qu'un
     * client connecté ne voit pas les dossiers des autres.
     */
    public const CLIENT_DE_COMPTOIR = 'client-de-comptoir';

    // -----------------------------------------------------------------
    //  Catalogue tarifaire
    // -----------------------------------------------------------------

    public const FORMULE_FRAIS_MARCHE = 'formule-frais-marche';
    public const FORMULE_LOCATION_JOUR = 'formule-location-jour';
    public const FORMULE_REPORTAGE = 'formule-reportage';
    public const FORMULE_RETIREE = 'formule-retiree';

    // -----------------------------------------------------------------
    //  Parc
    // -----------------------------------------------------------------

    /** Aucune réservation : disponible sur toute période. */
    public const VEHICULE_LIBRE = 'vehicule-libre';

    /** Porte la réservation ferme ci-dessous : occupé sur ce créneau. */
    public const VEHICULE_RESERVE = 'vehicule-reserve';

    /** En maintenance : jamais engageable, quelle que soit la période. */
    public const VEHICULE_EN_MAINTENANCE = 'vehicule-en-maintenance';

    /**
     * Immatriculations des mêmes véhicules.
     *
     * Les références de fixtures ne survivent pas à la requête HTTP : un test
     * fonctionnel relit donc ses véhicules en base, et l'immatriculation est
     * le critère stable qui s'y prête.
     */
    public const VEHICULE_LIBRE_IMMAT = 'AA-111-BB';
    public const VEHICULE_RESERVE_IMMAT = 'CC-222-DD';
    public const VEHICULE_MAINTENANCE_IMMAT = 'EE-333-FF';

    // -----------------------------------------------------------------
    //  Dossiers
    // -----------------------------------------------------------------

    /** Réservation confirmée : immobilise VEHICULE_RESERVE. */
    public const RESERVATION_FERME = 'reservation-ferme';

    /** Simple demande : n'immobilise rien, mais signale une concurrence. */
    public const RESERVATION_DEMANDE = 'reservation-demande';

    /** Réservation du client de comptoir — invisible depuis l'espace client. */
    public const RESERVATION_AUTRUI = 'reservation-autrui';

    /** Commande neuve : sert de point de départ aux tests de workflow. */
    public const COMMANDE_NOUVELLE = 'commande-nouvelle';

    /** Commande en cours de course, avec dépenses : budget partiellement consommé. */
    public const COMMANDE_EN_COURSE = 'commande-en-course';

    /** Commande livrée dont les dépenses excèdent le budget confié. */
    public const COMMANDE_EN_DEPASSEMENT = 'commande-en-depassement';

    /** Commande annulée : ne produit aucun revenu. */
    public const COMMANDE_ANNULEE = 'commande-annulee';

    /** Commande du client de comptoir — invisible depuis l'espace client. */
    public const COMMANDE_AUTRUI = 'commande-autrui';

    public const PRESTATION_DEVIS = 'prestation-devis';
    public const PRESTATION_EN_REALISATION = 'prestation-en-realisation';

    /** Datée mais pas commencée : le repère intermédiaire de la frise client. */
    public const PRESTATION_PLANIFIEE = 'prestation-planifiee';

    /** Tous livrables remis : le seul dossier téléchargeable par le client. */
    public const PRESTATION_LIVREE = 'prestation-livree';

    // -----------------------------------------------------------------
    //  Montants — repris tels quels par les assertions
    // -----------------------------------------------------------------

    /** Budget confié de COMMANDE_EN_COURSE, en FCFA. */
    public const BUDGET_EN_COURSE = 50_000;

    /** Dépenses déjà engagées sur COMMANDE_EN_COURSE : 12 000 + 18 000. */
    public const DEPENSES_EN_COURSE = 30_000;

    /** Frais de service appliqués aux commandes du jeu, en FCFA. */
    public const FRAIS_SERVICE = 2_000;

    /** Budget confié de COMMANDE_EN_DEPASSEMENT. */
    public const BUDGET_EN_DEPASSEMENT = 20_000;

    /** Dépenses de COMMANDE_EN_DEPASSEMENT : 15 000 + 10 000. */
    public const DEPENSES_EN_DEPASSEMENT = 25_000;

    /** Tarif journalier de FORMULE_LOCATION_JOUR. */
    public const TARIF_LOCATION_JOUR = 35_000;

    // -----------------------------------------------------------------
    //  Repère temporel
    // -----------------------------------------------------------------

    /**
     * Pivot de toutes les dates du jeu : aujourd'hui à minuit.
     *
     * Les dossiers sont placés dans le futur par rapport à ce pivot, afin
     * qu'aucun ne se périme d'une exécution à l'autre. Les tests construisent
     * leurs propres périodes à partir de `jour()`, et savent donc exactement
     * lesquelles chevauchent celles du jeu.
     */
    public static function pivot(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today midnight');
    }

    /**
     * Minuit du N-ième jour après le pivot. `jour(-2)` recule de deux jours.
     */
    public static function jour(int $decalage): \DateTimeImmutable
    {
        return self::pivot()->modify(sprintf('%+d days', $decalage));
    }
}
