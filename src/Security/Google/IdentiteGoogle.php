<?php

namespace App\Security\Google;

/**
 * Ce que Google affirme d'une personne, une fois son jeton d'identité vérifié.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  POURQUOI `sub` ET NON L'ADRESSE E-MAIL
 *
 *  L'adresse est ce qu'on reconnaît, mais ce n'est pas ce qui identifie : un
 *  compte Google peut être renommé, et une adresse d'entreprise libérée puis
 *  réattribuée à quelqu'un d'autre. Le `sub` — « subject » du jeton — est
 *  stable pour la vie du compte et ne change jamais.
 *
 *  L'adresse sert donc au **premier** rapprochement, celui qui relie un compte
 *  Google à un compte applicatif préexistant ; c'est le `sub` qui est conservé
 *  et qui sert à toutes les connexions suivantes.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * Objet-valeur immuable : il n'est produit que par
 * App\Security\Google\VerificateurJetonGoogle, jamais assemblé à la main
 * depuis une requête. Détenir une instance signifie que Google a signé.
 */
final class IdentiteGoogle
{
    public function __construct(
        /** Identifiant Google du compte — « sub » du jeton, stable et unique. */
        public readonly string $sub,

        /** Adresse e-mail, dont Google a confirmé qu'elle est vérifiée. */
        public readonly string $email,

        public readonly string $prenom,

        public readonly string $nom,
    ) {
    }

    /**
     * Nom d'usage, pour les cas où Google ne renseigne ni `given_name` ni
     * `family_name` — un compte peut n'avoir qu'un nom d'affichage.
     */
    public function nomComplet(): string
    {
        return trim($this->prenom.' '.$this->nom);
    }
}
