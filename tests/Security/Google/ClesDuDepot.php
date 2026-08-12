<?php

namespace App\Tests\Security\Google;

use App\Security\Google\ClesDeSignatureGoogle;

/**
 * Le jeu de clés de Google, en environnement de test : celui du dépôt.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  POURQUOI SUBSTITUER LE FOURNISSEUR PLUTÔT QUE DÉSACTIVER LE CONTRÔLE
 *
 *  Les tests fonctionnels doivent traverser le vérificateur pour de bon —
 *  c'est lui qui garde la porte, et un test qui le contourne ne prouve rien
 *  de l'endpoint qu'il éprouve. Il faut donc que les jetons forgés soient
 *  **réellement valides** aux yeux du serveur.
 *
 *  La seule chose qu'on remplace est donc la source des clés publiques : au
 *  lieu d'aller les chercher chez Google, on rend celle du dépôt. Tout le
 *  reste — signature, algorithme, émetteur, destinataire, fenêtre de
 *  validité, adresse vérifiée — s'applique sans indulgence.
 *
 *  Le branchement se fait dans le bloc `when@test` de config/services.yaml.
 *  Aucun code de production n'en sait rien.
 * ─────────────────────────────────────────────────────────────────────────
 */
final class ClesDuDepot implements ClesDeSignatureGoogle
{
    public function clePublique(string $identifiant): ?string
    {
        return ForgeurDeJetons::IDENTIFIANT_CLE === $identifiant
            ? ForgeurDeJetons::clePublique()
            : null;
    }
}
