import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import 'package:metho_services_mobile/collecteur/ecrans/accueil_agent.dart';
import 'package:metho_services_mobile/collecteur/ecrans/mission_course.dart';
import 'package:metho_services_mobile/collecteur/ecrans/mission_marche.dart';
import 'package:metho_services_mobile/collecteur/modeles/mission.dart';
import 'package:metho_services_mobile/noyau/modeles/profil.dart';
import 'package:metho_services_mobile/noyau/navigation/espace.dart';
import 'package:metho_services_mobile/noyau/navigation/routeur_commun.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/profondeur.dart';

/// Les chemins de l'application collecteur.
///
/// Ni demande, ni paiement, ni dossier : ces écrans ne sont pas compilés dans
/// ce binaire. L'application tient sur les missions affectées, et rien d'autre
/// — c'est ce qui la rend utilisable d'une main, debout, au marché.
class Chemins {
  const Chemins._();

  /// Liste des missions affectées.
  static const missions = '/missions';

  /// Mission Marché affectée : `/missions/marche/42`.
  static const missionMarche = '/missions/marche';

  /// Course affectée. Reçoit sa `Mission` par `extra` : l'API n'expose pas de
  /// détail dédié, tout ce qu'affiche l'écran vient déjà de la liste.
  static const missionCourse = '/missions/course';
}

/// L'espace collecteur, tel que le routeur commun a besoin de le connaître.
const espaceCollecteur = EspaceApplication(
  titre: 'Metho Collecteur',
  intitule: 'Espace Collecteur',
  accueil: Chemins.missions,
  // Pas d'inscription : une fiche agent est créée par l'administration.
  accepte: _accepteLAgent,
  accroche: 'Prêt pour\nle terrain',
  // Ardoise, et non terracotta : celui-ci reste réservé à l'urgence. En faire
  // la couleur de l'espace lui ferait perdre ce sens au moment précis où une
  // alerte en aurait besoin — un budget dépassé, un reçu manquant.
  degrade: Degrades.ardoise,
  lueur: Couleurs.secondaryFixedDim,
  accent: Couleurs.tertiary,
  mention: 'Un compte agent est créé par l\'agence —\n'
      'aucune inscription depuis l\'application',
  refus: 'Ce compte est un compte client. Pour déposer une demande ou suivre '
      'vos dossiers, utilisez l\'application Metho Services.',
);

/// Un compte porteur d'une fiche agent — collecteur ou chauffeur.
///
/// Fonction nommée et non fermeture : [espaceCollecteur] est `const`, et une
/// fermeture anonyme ne l'est pas.
bool _accepteLAgent(Profil profil) => profil.estAgent;

final routeurProvider = Provider<GoRouter>((ref) {
  return construireLeRouteur(
    ref: ref,
    espace: espaceCollecteur,
    routes: [
      GoRoute(
        path: Chemins.missions,
        builder: (_, _) => const EcranAccueilAgent(),
      ),
      GoRoute(
        path: '${Chemins.missionMarche}/:id',
        builder: (_, etat) => EcranMissionMarche(
          id: int.tryParse(etat.pathParameters['id'] ?? '') ?? 0,
        ),
      ),
      GoRoute(
        path: Chemins.missionCourse,
        builder: (_, etat) {
          final mission = etat.extra;

          // Sans mission transmise, l'écran n'aurait rien à montrer : on
          // renvoie à la liste plutôt que d'ouvrir une page vide.
          if (mission is! Mission) return const EcranAccueilAgent();

          return EcranMissionCourse(mission: mission);
        },
      ),
    ],
  );
});
