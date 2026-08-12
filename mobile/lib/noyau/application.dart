import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import 'package:metho_services_mobile/noyau/navigation/espace.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';

/// La coquille commune aux deux applications.
///
/// Thème, langue et plafond de zoom sont identiques de part et d'autre : ce
/// sont des décisions de produit, pas d'espace. Seuls le titre et le routeur
/// changent, et ils sont passés à la construction.
class ApplicationMetho extends ConsumerWidget {
  const ApplicationMetho({
    super.key,
    required this.espace,
    required this.routeur,
  });

  final EspaceApplication espace;

  /// Le provider de routeur de l'application — celui du client ou celui du
  /// collecteur. Passé plutôt que lu directement : c'est la seule chose qui
  /// empêche cette coquille de connaître les deux camps.
  final ProviderListenable<GoRouter> routeur;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    return MaterialApp.router(
      title: espace.titre,
      debugShowCheckedModeBanner: false,
      theme: ThemeMetho.clair,

      // Une seule langue, assumée : l'application est destinée à la Côte
      // d'Ivoire et tous ses libellés — y compris ceux que rend l'API — sont
      // en français. Un basculement automatique afficherait une interface
      // moitié anglaise, moitié française.
      locale: const Locale('fr', 'CI'),
      supportedLocales: const [Locale('fr', 'CI'), Locale('fr')],
      localizationsDelegates: const [
        GlobalMaterialLocalizations.delegate,
        GlobalWidgetsLocalizations.delegate,
        GlobalCupertinoLocalizations.delegate,
      ],

      routerConfig: ref.watch(routeur),

      // Le zoom système peut aller jusqu'à ×2 sur Android et casse alors les
      // mises en page denses. Le plafonner à 1,3 préserve l'accessibilité sans
      // rendre les écrans illisibles.
      builder: (context, enfant) {
        final echelle = MediaQuery.textScalerOf(context).clamp(
          minScaleFactor: 1,
          maxScaleFactor: 1.3,
        );

        return MediaQuery(
          data: MediaQuery.of(context).copyWith(textScaler: echelle),
          child: enfant ?? const SizedBox.shrink(),
        );
      },
    );
  }
}
