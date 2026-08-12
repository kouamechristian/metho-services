<?php

namespace App\Passerelle;

use App\Exception\PasserelleNonConfigureeException;

/**
 * Identifiants d'accès à une passerelle de paiement, lus depuis
 * l'environnement (voir docs/paiements.md).
 *
 * Aucune valeur n'est écrite en dur, et aucune n'a de valeur par défaut
 * utilisable : une passerelle dont les clés manquent se déclare **non
 * configurée** et refuse d'initier quoi que ce soit, plutôt que d'échouer
 * obscurément au premier appel réseau. C'est ce qui permet de faire tourner
 * l'application en développement sans le moindre secret.
 *
 * Objet-valeur immuable, construit par l'injection de dépendances.
 */
final class ConfigurationPasserelle
{
    public function __construct(
        /** Clé d'API principale, envoyée à l'opérateur pour s'authentifier. */
        public readonly string $cleApi = '',

        /** Secret partagé servant à vérifier la signature des webhooks. */
        public readonly string $secretWebhook = '',

        /** Racine de l'API de l'opérateur — distincte en bac à sable. */
        public readonly string $urlBase = '',

        /** Identifiant marchand : code marchand Orange Money, `userId` MTN. */
        public readonly string $identifiantMarchand = '',

        /** Clé d'abonnement, propre au portail développeur de MTN. */
        public readonly string $cleAbonnement = '',

        /**
         * Environnement déclaré à l'opérateur. MTN l'exige dans ses en-têtes
         * (`sandbox` ou le nom du marché de production).
         */
        public readonly string $environnement = 'sandbox',
    ) {
    }

    /**
     * La passerelle dispose-t-elle du minimum pour appeler l'opérateur ?
     */
    public function permetLInitiation(): bool
    {
        return '' !== $this->cleApi && '' !== $this->urlBase;
    }

    /**
     * La passerelle peut-elle authentifier un webhook ?
     *
     * Sans secret, aucune signature n'est vérifiable : le webhook doit alors
     * être refusé, jamais accepté « par défaut ». Un endpoint public non
     * authentifié permettrait à quiconque de déclarer des paiements confirmés.
     */
    public function permetLaVerificationDeSignature(): bool
    {
        return '' !== $this->secretWebhook;
    }

    /**
     * @throws PasserelleNonConfigureeException
     */
    public function exigerLInitiation(string $operateur): void
    {
        if (!$this->permetLInitiation()) {
            throw new PasserelleNonConfigureeException(sprintf(
                'La passerelle %s n\'est pas configurée : clé d\'API ou URL manquante. Voir docs/paiements.md.',
                $operateur,
            ));
        }
    }

    /**
     * @throws PasserelleNonConfigureeException
     */
    public function exigerUnSecretWebhook(string $operateur): string
    {
        if (!$this->permetLaVerificationDeSignature()) {
            throw new PasserelleNonConfigureeException(sprintf(
                'Aucun secret de webhook n\'est configuré pour %s : la signature ne peut pas être vérifiée, '
                .'la notification est donc refusée. Voir docs/paiements.md.',
                $operateur,
            ));
        }

        return $this->secretWebhook;
    }

    /**
     * URL absolue d'un point d'entrée de l'opérateur.
     */
    public function url(string $chemin): string
    {
        return rtrim($this->urlBase, '/').'/'.ltrim($chemin, '/');
    }
}
