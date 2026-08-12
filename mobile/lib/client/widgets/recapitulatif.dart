import 'package:flutter/material.dart';

import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';

/// Une ligne du récapitulatif.
class LigneRecap {
  const LigneRecap(this.libelle, this.valeur, {this.enEvidence = false});

  final String libelle;
  final String valeur;

  /// Met la valeur en avant — pour un montant, une période.
  final bool enEvidence;
}

/// Récapitulatif avant validation, commun aux trois pôles.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI UNE ÉTAPE DE PLUS
///
///  Une demande déposée engage une visite, un devis, ou immobilise un
///  véhicule. La corriger après coup demande un appel téléphonique.
///
///  Cet écran ne coûte qu'un geste, et il rattrape la faute de frappe sur le
///  budget ou l'inversion de deux dates — les deux erreurs qui coûtent le plus
///  cher ensuite.
/// ─────────────────────────────────────────────────────────────────────────
class Recapitulatif extends StatelessWidget {
  const Recapitulatif({
    super.key,
    required this.titre,
    required this.lignes,
    required this.couleur,
    required this.libelleValidation,
    required this.onValider,
    required this.onModifier,
    this.avertissement,
    this.enCours = false,
    this.erreur,
  });

  final String titre;
  final List<LigneRecap> lignes;
  final Color couleur;

  final String libelleValidation;
  final VoidCallback onValider;
  final VoidCallback onModifier;

  /// Ce que l'utilisateur doit savoir avant de valider — la règle de l'argent
  /// du pôle Marché, le fait qu'une demande n'immobilise rien.
  final String? avertissement;

  final bool enCours;
  final String? erreur;

  @override
  Widget build(BuildContext context) {
    final textes = Theme.of(context).textTheme;

    return ListView(
      padding: const EdgeInsets.all(Espace.bord),
      children: [
        Text(titre, style: textes.headlineMedium),
        const SizedBox(height: Espace.xs),
        Text('Vérifiez avant d\'envoyer. Rien n\'est encore transmis.',
            style: textes.bodyMedium
                ?.copyWith(color: Couleurs.onSurfaceVariant)),
        const SizedBox(height: Espace.lg),

        if (erreur != null) ...[
          _Bandeau(message: erreur!),
          const SizedBox(height: Espace.md),
        ],

        Container(
          decoration: BoxDecoration(
            color: Couleurs.surfaceContainerLowest,
            borderRadius: BorderRadius.circular(8),
            border: Border.all(color: Couleurs.outlineVariant),
          ),
          child: Column(
            children: [
              for (var i = 0; i < lignes.length; i++)
                Container(
                  padding: const EdgeInsets.symmetric(
                      horizontal: Espace.md, vertical: 14),
                  decoration: BoxDecoration(
                    border: i == 0
                        ? null
                        : const Border(
                            top: BorderSide(color: Couleurs.outlineVariant)),
                  ),
                  child: Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Expanded(
                        flex: 2,
                        child: Text(lignes[i].libelle,
                            style: textes.labelSmall),
                      ),
                      Expanded(
                        flex: 3,
                        child: Text(
                          lignes[i].valeur,
                          textAlign: TextAlign.right,
                          style: lignes[i].enEvidence
                              ? textes.bodyLarge?.copyWith(
                                  fontWeight: FontWeight.w700, color: couleur)
                              : textes.bodyMedium,
                        ),
                      ),
                    ],
                  ),
                ),
            ],
          ),
        ),

        if (avertissement != null) ...[
          const SizedBox(height: Espace.md),
          Container(
            padding: const EdgeInsets.all(Espace.md),
            decoration: BoxDecoration(
              color: Couleurs.surfaceContainerLow,
              borderRadius: BorderRadius.circular(4),
            ),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Icon(Icons.info_outline,
                    size: 20, color: Couleurs.onSurfaceVariant),
                const SizedBox(width: Espace.sm),
                Expanded(
                  child: Text(avertissement!,
                      style: textes.bodyMedium
                          ?.copyWith(color: Couleurs.onSurfaceVariant)),
                ),
              ],
            ),
          ),
        ],

        const SizedBox(height: Espace.lg),

        FilledButton(
          style: FilledButton.styleFrom(backgroundColor: couleur),
          onPressed: enCours ? null : onValider,
          child: enCours
              ? const SizedBox(
                  height: 20,
                  width: 20,
                  child: CircularProgressIndicator(
                      strokeWidth: 2, color: Couleurs.onPrimary),
                )
              : Text(libelleValidation.toUpperCase()),
        ),
        const SizedBox(height: Espace.sm),
        OutlinedButton(
          onPressed: enCours ? null : onModifier,
          child: const Text('Modifier ma demande'),
        ),
        const SizedBox(height: Espace.lg),
      ],
    );
  }
}

class _Bandeau extends StatelessWidget {
  const _Bandeau({required this.message});

  final String message;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(Espace.md),
      decoration: BoxDecoration(
        color: Couleurs.errorContainer,
        borderRadius: BorderRadius.circular(4),
        border: Border.all(color: Couleurs.error.withValues(alpha: 0.35)),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Icon(Icons.error_outline,
              size: 20, color: Couleurs.onErrorContainer),
          const SizedBox(width: Espace.sm),
          Expanded(
            child: Text(message,
                style: Theme.of(context)
                    .textTheme
                    .bodyMedium
                    ?.copyWith(color: Couleurs.onErrorContainer)),
          ),
        ],
      ),
    );
  }
}

/// Écran de confirmation, après un dépôt réussi.
class DemandeDeposee extends StatelessWidget {
  const DemandeDeposee({
    super.key,
    required this.titre,
    required this.reference,
    required this.message,
    required this.couleur,
    required this.onTerminer,
    this.rappel,
  });

  final String titre;
  final String reference;
  final String message;
  final Color couleur;
  final VoidCallback onTerminer;
  final String? rappel;

  @override
  Widget build(BuildContext context) {
    final textes = Theme.of(context).textTheme;

    return Padding(
      padding: const EdgeInsets.all(Espace.bord),
      child: Column(
        mainAxisAlignment: MainAxisAlignment.center,
        children: [
          Container(
            height: 72,
            width: 72,
            decoration: BoxDecoration(
              color: couleur.withValues(alpha: 0.12),
              shape: BoxShape.circle,
            ),
            child: Icon(Icons.check_rounded, size: 40, color: couleur),
          ),
          const SizedBox(height: Espace.lg),
          Text(titre, style: textes.headlineMedium, textAlign: TextAlign.center),
          const SizedBox(height: Espace.sm),
          Text(reference,
              style: textes.labelLarge?.copyWith(color: couleur)),
          const SizedBox(height: Espace.md),
          Text(message,
              style: textes.bodyMedium
                  ?.copyWith(color: Couleurs.onSurfaceVariant),
              textAlign: TextAlign.center),
          if (rappel != null) ...[
            const SizedBox(height: Espace.lg),
            Container(
              padding: const EdgeInsets.all(Espace.md),
              decoration: BoxDecoration(
                color: Couleurs.surfaceContainerLow,
                borderRadius: BorderRadius.circular(4),
              ),
              child: Text(rappel!,
                  style: textes.bodyMedium
                      ?.copyWith(color: Couleurs.onSurfaceVariant),
                  textAlign: TextAlign.center),
            ),
          ],
          const SizedBox(height: Espace.lg * 1.5),
          FilledButton(
            style: FilledButton.styleFrom(backgroundColor: couleur),
            onPressed: onTerminer,
            child: const Text('VOIR MES DOSSIERS'),
          ),
        ],
      ),
    );
  }
}
