import 'package:flutter/material.dart';

import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';

/// Écran d'attente pendant que la session est restaurée.
///
/// Il ne dure que le temps de lire le coffre et d'interroger `/api/moi` —
/// quelques centaines de millisecondes en temps normal, davantage sur un
/// réseau lent. Sans lui, l'application afficherait brièvement la connexion
/// avant de basculer sur l'accueil, ce qui donne l'impression d'un bogue.
class EcranDemarrage extends StatelessWidget {
  const EcranDemarrage({super.key});

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: Couleurs.primary,
      body: Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Container(
              height: 72,
              width: 72,
              decoration: BoxDecoration(
                color: Couleurs.onPrimary.withValues(alpha: 0.12),
                borderRadius: BorderRadius.circular(16),
              ),
              child: const Icon(Icons.hub_outlined,
                  size: 36, color: Couleurs.onPrimary),
            ),
            const SizedBox(height: Espace.lg),
            Text(
              'Metho Services',
              style: Theme.of(context)
                  .textTheme
                  .headlineMedium
                  ?.copyWith(color: Couleurs.onPrimary),
            ),
            const SizedBox(height: Espace.sm),
            Text(
              'Marché · Prestations · Location',
              style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                    color: Couleurs.onPrimary.withValues(alpha: 0.75),
                  ),
            ),
            const SizedBox(height: Espace.lg * 2),
            const SizedBox(
              height: 24,
              width: 24,
              child: CircularProgressIndicator(
                strokeWidth: 2.5,
                color: Couleurs.primaryFixedDim,
              ),
            ),
          ],
        ),
      ),
    );
  }
}
