<?php

namespace App\Security\Google;

/**
 * Identifiants de l'application auprès de Google, lus depuis l'environnement
 * (voir docs/connexion-google.md).
 *
 * Même parti pris que les passerelles de paiement : aucune valeur n'est
 * écrite en dur et aucune n'a de défaut utilisable. Sans identifiants,
 * `estConfiguree()` rend faux, le bouton « Continuer avec Google » ne
 * s'affiche pas et les routes correspondantes refusent — plutôt que d'envoyer
 * le visiteur chez Google pour l'y voir échouer sur un `client_id` vide.
 *
 * C'est ce qui permet de faire tourner l'application en développement sans
 * ouvrir de projet Google.
 *
 * Objet-valeur immuable, construit par l'injection de dépendances.
 */
final class ConfigurationGoogle
{
    public function __construct(
        /** Identifiant client OAuth 2.0, publié dans l'URL d'autorisation. */
        public readonly string $identifiantClient = '',

        /**
         * Secret client. Il ne quitte jamais le serveur : il ne sert qu'à
         * l'échange du code contre les jetons, de serveur à serveur.
         */
        public readonly string $secretClient = '',

        /**
         * Identifiants clients supplémentaires dont on accepte les jetons.
         *
         * ─────────────────────────────────────────────────────────────────
         *  POURQUOI UNE LISTE, ET NON UN SEUL DESTINATAIRE
         *
         *  Le destinataire (`aud`) d'un jeton d'identité est l'identifiant
         *  client qui l'a demandé. Sur Android, le SDK Google accepte un
         *  `serverClientId` et produit alors un jeton destiné à *celui-ci* —
         *  l'identifiant web ci-dessus convient donc tel quel. Sur iOS, le
         *  jeton est destiné à l'identifiant client **iOS**, qui est un autre.
         *
         *  Un seul destinataire admis obligerait donc à refuser iOS, ou à
         *  désactiver le contrôle — c'est-à-dire à ouvrir la confusion de
         *  destinataire, celle que ce contrôle existe pour fermer.
         *
         *  La liste reste **fermée** : ce sont nos identifiants, déclarés au
         *  déploiement, et rien d'autre. Elle n'affaiblit pas le contrôle,
         *  elle en énumère les valeurs légitimes.
         * ─────────────────────────────────────────────────────────────────
         *
         * @var list<string>
         */
        public readonly array $audiencesSupplementaires = [],
    ) {
    }

    /**
     * L'application peut-elle proposer la connexion par Google ?
     *
     * Le secret client ne sert qu'au flux web (échange du code). L'API mobile,
     * elle, ne fait que vérifier un jeton : l'identifiant suffirait. On exige
     * malgré tout les deux — une installation qui n'aurait que la moitié de sa
     * configuration est une installation à finir, pas un mode dégradé à
     * entretenir.
     */
    public function estConfiguree(): bool
    {
        return '' !== $this->identifiantClient && '' !== $this->secretClient;
    }

    /**
     * Tous les destinataires dont un jeton peut légitimement se réclamer.
     *
     * @return list<string>
     */
    public function audiencesAdmises(): array
    {
        $admises = array_filter(
            array_map(trim(...), [$this->identifiantClient, ...$this->audiencesSupplementaires]),
            static fn (string $audience): bool => '' !== $audience,
        );

        return array_values(array_unique($admises));
    }
}
