import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/date_symbol_data_local.dart';

import 'package:metho_services_mobile/client/navigation/routeur.dart';
import 'package:metho_services_mobile/noyau/application.dart';

/// Point d'entrée de **Metho Services** — l'application des clients.
///
///     flutter run -t lib/main_client.dart
///
/// Elle ne compile aucun écran de mission : les fichiers de `lib/collecteur/`
/// ne sont atteignables depuis aucun import de cet arbre, et l'éditeur de
/// liens de Dart les laisse donc entièrement de côté.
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
      child: ApplicationMetho(espace: espaceClient, routeur: routeurProvider),
    ),
  );
}
