import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'package:metho_services_mobile/noyau/auth/controleur_session.dart';
import 'package:metho_services_mobile/noyau/navigation/espace.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';

/// « Vos identifiants sont bons, mais ce n'est pas votre application. »
///
/// ─────────────────────────────────────────────────────────────────────────
///  UN ÉCRAN QUE L'APPLICATION UNIQUE N'AVAIT PAS
///
///  Tant que les deux espaces vivaient dans la même application, un compte du
///  mauvais périmètre était simplement renvoyé vers son accueil à lui. Ce
///  recours n'existe plus : l'application cliente ne contient aucun écran de
///  mission, et réciproquement.
///
///  Sans cet écran, un collecteur qui se connecte à l'application cliente
///  serait renvoyé à la connexion par la règle « pas d'accès », ressaisirait
///  ses identifiants corrects, et serait renvoyé encore. Une boucle sans
///  message, sur des identifiants pourtant valides — le pire des diagnostics
///  à poser pour l'utilisateur comme pour le support.
/// ─────────────────────────────────────────────────────────────────────────
class EcranMauvaisEspace extends ConsumerWidget {
  const EcranMauvaisEspace({super.key, required this.espace});

  final EspaceApplication espace;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final textes = Theme.of(context).textTheme;
    final profil = ref.watch(profilProvider);

    return Scaffold(
      body: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.all(Espace.bord),
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 420),
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  const Icon(Icons.no_accounts_outlined,
                      size: 56, color: Couleurs.onSurfaceVariant),
                  const SizedBox(height: Espace.lg),
                  Text(
                    'Ce compte n\'ouvre pas cette application',
                    style: textes.headlineMedium,
                    textAlign: TextAlign.center,
                  ),
                  const SizedBox(height: Espace.md),
                  Text(
                    espace.refus,
                    style: textes.bodyMedium
                        ?.copyWith(color: Couleurs.onSurfaceVariant),
                    textAlign: TextAlign.center,
                  ),

                  if (profil != null) ...[
                    const SizedBox(height: Espace.lg),
                    Container(
                      padding: const EdgeInsets.all(Espace.md),
                      decoration: BoxDecoration(
                        color: Couleurs.surfaceContainerHigh,
                        borderRadius: BorderRadius.circular(4),
                      ),
                      child: Column(
                        children: [
                          Text(profil.utilisateur.nomComplet,
                              style: textes.titleLarge?.copyWith(fontSize: 15)),
                          Text(profil.utilisateur.email,
                              style: textes.labelSmall),
                          if (profil.scopes.isNotEmpty)
                            Padding(
                              padding:
                                  const EdgeInsets.only(top: Espace.xs),
                              child: Text('Accès : ${profil.scopes.join(', ')}',
                                  style: textes.labelSmall),
                            ),
                        ],
                      ),
                    ),
                  ],

                  const SizedBox(height: Espace.lg),
                  FilledButton.icon(
                    // Le routeur observe la session : effacer les jetons
                    // ramène de lui-même à la connexion.
                    onPressed: () =>
                        ref.read(sessionProvider.notifier).deconnecter(),
                    icon: const Icon(Icons.logout),
                    label: const Text('CHANGER DE COMPTE'),
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}
