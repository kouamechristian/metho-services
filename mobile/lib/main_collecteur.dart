import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/date_symbol_data_local.dart';

import 'package:metho_services_mobile/collecteur/navigation/routeur.dart';
import 'package:metho_services_mobile/noyau/application.dart';

/// Point d'entrée de **Metho Collecteur** — l'application des agents.
///
///     flutter run -t lib/main_collecteur.dart
///
/// Elle ne compile aucun écran de demande, de dossier ni de paiement. Un
/// collecteur qui perd son téléphone au marché n'expose donc rien du parcours
/// client, et l'application reste assez légère pour un appareil d'entrée de
/// gamme sur un réseau médiocre.
Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();

  // Charge les noms de mois et de jours français. Sans cet appel, tout
  // `DateFormat(..., 'fr')` lève à la première utilisation — et c'est dans un
  // widget, donc loin de la cause.
  await initializeDateFormatting('fr');

  // `ProviderScope` est la racine de Riverpod : tout provider lu plus bas y
  // trouve son conteneur. L'oublier produit une erreur au premier `ref.watch`,
  // et nulle part ailleurs.
  runApp(
    ProviderScope(
      child: ApplicationMetho(
        espace: espaceCollecteur,
        routeur: routeurProvider,
      ),
    ),
  );
}
