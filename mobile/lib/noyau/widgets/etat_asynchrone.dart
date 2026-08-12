import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'package:metho_services_mobile/noyau/api/erreur_api.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';

/// Rend un [AsyncValue] : chargement, erreur, ou données.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI CENTRALISER CE RENDU
///
///  Écrit écran par écran, le cas d'erreur finit toujours par être bâclé —
///  un `Text('$error')` qui affiche une pile d'exception à l'utilisateur, ou
///  pire, un écran vide qu'on prend pour « aucun résultat ».
///
///  Ici, une panne réseau se distingue d'un refus : la première propose de
///  réessayer, le second non — réessayer un 403 donnera toujours 403.
/// ─────────────────────────────────────────────────────────────────────────
class EtatAsynchrone<T> extends StatelessWidget {
  const EtatAsynchrone({
    super.key,
    required this.valeur,
    required this.donnees,
    required this.reessayer,
    this.messageVide,
  });

  final AsyncValue<T> valeur;
  final Widget Function(T donnees) donnees;
  final VoidCallback reessayer;

  /// Affiché quand la donnée est une liste vide.
  final String? messageVide;

  @override
  Widget build(BuildContext context) {
    return valeur.when(
      loading: () => const Center(
        child: Padding(
          padding: EdgeInsets.all(Espace.lg * 2),
          child: CircularProgressIndicator(),
        ),
      ),
      error: (echec, _) => _Panne(echec: echec, reessayer: reessayer),
      data: (contenu) {
        if (contenu is List && contenu.isEmpty && messageVide != null) {
          return _Vide(message: messageVide!);
        }

        return donnees(contenu);
      },
    );
  }
}

class _Panne extends StatelessWidget {
  const _Panne({required this.echec, required this.reessayer});

  final Object echec;
  final VoidCallback reessayer;

  @override
  Widget build(BuildContext context) {
    final erreur = echec is ErreurApi ? echec as ErreurApi : null;

    // Réessayer n'a de sens que si la cause peut disparaître d'elle-même :
    // une coupure, un serveur qui redémarre. Un refus d'habilitation, non.
    final peutReessayer = erreur == null || erreur.estReseau || (erreur.codeHttp ?? 500) >= 500;

    return Center(
      child: Padding(
        padding: const EdgeInsets.all(Espace.lg),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(
              erreur?.estReseau ?? false
                  ? Icons.wifi_off_outlined
                  : Icons.error_outline,
              size: 44,
              color: Couleurs.onSurfaceVariant,
            ),
            const SizedBox(height: Espace.md),
            Text(
              erreur?.message ?? 'Une erreur est survenue.',
              textAlign: TextAlign.center,
              style: Theme.of(context).textTheme.bodyMedium,
            ),
            if (peutReessayer) ...[
              const SizedBox(height: Espace.lg),
              OutlinedButton.icon(
                onPressed: reessayer,
                icon: const Icon(Icons.refresh),
                label: const Text('Réessayer'),
              ),
            ],
          ],
        ),
      ),
    );
  }
}

class _Vide extends StatelessWidget {
  const _Vide({required this.message});

  final String message;

  @override
  Widget build(BuildContext context) {
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(Espace.lg * 1.5),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            const Icon(Icons.inbox_outlined,
                size: 44, color: Couleurs.outlineVariant),
            const SizedBox(height: Espace.md),
            Text(
              message,
              textAlign: TextAlign.center,
              style: Theme.of(context)
                  .textTheme
                  .bodyMedium
                  ?.copyWith(color: Couleurs.onSurfaceVariant),
            ),
          ],
        ),
      ),
    );
  }
}
