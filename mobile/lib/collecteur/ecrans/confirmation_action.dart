import 'package:flutter/material.dart';

import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';

/// Confirmation avant un changement de statut.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI DEMANDER À CHAQUE FOIS
///
///  Un agent tape d'une main, souvent en marchant. Un appui involontaire sur
///  « Confirmer la livraison » clôt une commande que **seul lui** pouvait
///  faire avancer : la corriger demande d'appeler l'agence, qui devra
///  intervenir en base.
///
///  Le coût d'une confirmation est d'un geste ; celui d'une erreur, d'un appel
///  téléphonique et d'une correction manuelle.
/// ─────────────────────────────────────────────────────────────────────────
Future<bool?> confirmerLAction(
  BuildContext context, {
  required String titre,
  required String explication,
  required Color couleur,
  String? avertissement,
}) {
  return showDialog<bool>(
    context: context,
    builder: (dialogue) => AlertDialog(
      title: Text(titre),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(explication),
          if (avertissement != null) ...[
            const SizedBox(height: Espace.md),
            Container(
              padding: const EdgeInsets.all(Espace.sm + 2),
              decoration: BoxDecoration(
                color: Couleurs.secondaryFixed,
                borderRadius: BorderRadius.circular(4),
              ),
              child: Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const Icon(Icons.warning_amber_rounded,
                      size: 20, color: Couleurs.onSecondaryFixed),
                  const SizedBox(width: Espace.sm),
                  Expanded(
                    child: Text(
                      avertissement,
                      style: Theme.of(dialogue).textTheme.bodyMedium?.copyWith(
                            color: Couleurs.onSecondaryFixed,
                          ),
                    ),
                  ),
                ],
              ),
            ),
          ],
        ],
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.of(dialogue).pop(false),
          child: const Text('Annuler'),
        ),
        FilledButton(
          style: FilledButton.styleFrom(backgroundColor: couleur),
          onPressed: () => Navigator.of(dialogue).pop(true),
          child: const Text('Confirmer'),
        ),
      ],
    ),
  );
}
