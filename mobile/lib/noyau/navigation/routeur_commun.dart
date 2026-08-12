import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import 'package:metho_services_mobile/noyau/auth/controleur_session.dart';
import 'package:metho_services_mobile/noyau/ecrans/connexion.dart';
import 'package:metho_services_mobile/noyau/ecrans/demarrage.dart';
import 'package:metho_services_mobile/noyau/ecrans/mauvais_espace.dart';
import 'package:metho_services_mobile/noyau/navigation/espace.dart';

/// Adaptateur entre un provider Riverpod et le `refreshListenable` de
/// GoRouter, qui attend un `Listenable`.
///
/// Sans lui, le routeur ne saurait pas qu'une session vient de tomber : il
/// faudrait pousser une navigation depuis le contrôleur, ce qui reviendrait à
/// disperser les règles d'aiguillage dans toute l'application.
class _Sentinelle extends ChangeNotifier {
  _Sentinelle(Ref ref) {
    _abonnement = ref.listen<Session>(
      sessionProvider,
      (_, _) => notifyListeners(),
      fireImmediately: false,
    );
  }

  late final ProviderSubscription<Session> _abonnement;

  @override
  void dispose() {
    _abonnement.close();
    super.dispose();
  }
}

/// Assemble le routeur d'une application à partir de sa description.
///
/// ─────────────────────────────────────────────────────────────────────────
///  L'AIGUILLAGE EST ICI, ET NULLE PART AILLEURS
///
///  Aucun écran ne décide « si pas connecté, aller à la connexion ». Cette
///  règle vit dans `redirect`, une fois, et sert les deux applications :
///  c'est ce qui garantit qu'un écran ajouté demain — de l'un ou l'autre
///  côté — sera protégé sans que personne n'ait à y penser.
/// ─────────────────────────────────────────────────────────────────────────
GoRouter construireLeRouteur({
  required Ref ref,
  required EspaceApplication espace,
  required List<RouteBase> routes,
}) {
  final sentinelle = _Sentinelle(ref);
  ref.onDispose(sentinelle.dispose);

  return GoRouter(
    initialLocation: CheminsCommuns.demarrage,
    refreshListenable: sentinelle,
    routes: [
      GoRoute(
        path: CheminsCommuns.demarrage,
        builder: (_, _) => const EcranDemarrage(),
      ),
      GoRoute(
        path: CheminsCommuns.connexion,
        builder: (_, _) => EcranConnexion(espace: espace),
      ),
      GoRoute(
        path: CheminsCommuns.mauvaisEspace,
        builder: (_, _) => EcranMauvaisEspace(espace: espace),
      ),
      ...routes,
    ],
    redirect: (context, etat) {
      final session = ref.read(sessionProvider);
      final ou = etat.matchedLocation;

      // Tant que le coffre n'a pas été lu, on ne sait pas : on reste sur
      // l'écran de démarrage plutôt que d'afficher une connexion qui
      // disparaîtrait aussitôt.
      if (session.estIndeterminee) {
        return ou == CheminsCommuns.demarrage
            ? null
            : CheminsCommuns.demarrage;
      }

      // Écrans accessibles sans session. L'inscription n'en fait partie que
      // si l'application en propose une : côté collecteur, sa route n'existe
      // même pas.
      final surUnEcranPublic = ou == CheminsCommuns.connexion ||
          (espace.inscription != null && ou == espace.inscription);

      if (!session.estConnecte) {
        return surUnEcranPublic ? null : CheminsCommuns.connexion;
      }

      final profil = session.profil;

      // Connecté, mais dans la mauvaise application. On ne le renvoie pas à
      // la connexion : ses identifiants sont bons, il les ressaisirait en
      // boucle. On le lui dit.
      if (profil == null || !espace.accepte(profil)) {
        return ou == CheminsCommuns.mauvaisEspace
            ? null
            : CheminsCommuns.mauvaisEspace;
      }

      // Compte accepté : la connexion, le démarrage et l'écran de refus
      // n'ont plus lieu d'être.
      if (surUnEcranPublic ||
          ou == CheminsCommuns.demarrage ||
          ou == CheminsCommuns.mauvaisEspace) {
        return espace.accueil;
      }

      return null;
    },
    errorBuilder: (context, etat) => Scaffold(
      appBar: AppBar(title: const Text('Page introuvable')),
      body: Center(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Icon(Icons.explore_off_outlined, size: 48),
              const SizedBox(height: 16),
              Text(
                "Cet écran n'existe pas : ${etat.uri}",
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 24),
              FilledButton(
                onPressed: () => context.go(CheminsCommuns.demarrage),
                child: const Text('Revenir à l\'accueil'),
              ),
            ],
          ),
        ),
      ),
    ),
  );
}
