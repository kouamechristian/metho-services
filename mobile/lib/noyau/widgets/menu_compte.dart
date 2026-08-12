import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'package:metho_services_mobile/noyau/auth/controleur_session.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';

/// Avatar et menu du compte, dans la barre de titre.
///
/// Porte la déconnexion, seule action commune aux deux espaces.
class MenuCompte extends ConsumerWidget {
  const MenuCompte({super.key, this.surFondSombre = false});

  /// Posé sur un en-tête dégradé plutôt que sur une barre claire. L'avatar
  /// devient alors un disque translucide bordé de blanc : un aplat menthe s'y
  /// détacherait comme une pastille collée.
  final bool surFondSombre;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final profil = ref.watch(profilProvider);

    if (profil == null) return const SizedBox.shrink();

    return PopupMenuButton<String>(
      tooltip: 'Mon compte',
      offset: const Offset(0, 48),
      icon: Container(
        height: 38,
        width: 38,
        alignment: Alignment.center,
        decoration: BoxDecoration(
          shape: BoxShape.circle,
          color: surFondSombre
              ? Colors.white.withValues(alpha: 0.16)
              : Couleurs.primaryFixed,
          border: surFondSombre
              ? Border.all(color: Colors.white.withValues(alpha: 0.25))
              : null,
        ),
        child: Text(
          profil.utilisateur.initiales,
          style: TextStyle(
            color: surFondSombre ? Colors.white : Couleurs.onPrimaryFixed,
            fontWeight: FontWeight.w700,
            fontSize: 12,
          ),
        ),
      ),
      itemBuilder: (context) => [
        PopupMenuItem<String>(
          enabled: false,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(profil.utilisateur.nomComplet,
                  style: Theme.of(context).textTheme.titleLarge?.copyWith(fontSize: 15)),
              const SizedBox(height: Espace.xs),
              Text(profil.utilisateur.email,
                  style: Theme.of(context).textTheme.labelSmall),
              if (profil.scopes.isNotEmpty)
                Padding(
                  padding: const EdgeInsets.only(top: Espace.xs),
                  child: Text('Accès : ${profil.scopes.join(', ')}',
                      style: Theme.of(context).textTheme.labelSmall),
                ),
            ],
          ),
        ),
        const PopupMenuDivider(),
        const PopupMenuItem<String>(
          value: 'deconnexion',
          child: ListTile(
            contentPadding: EdgeInsets.zero,
            leading: Icon(Icons.logout, color: Couleurs.error),
            title: Text('Se déconnecter'),
          ),
        ),
      ],
      onSelected: (choix) {
        if (choix == 'deconnexion') {
          // Le routeur observe la session : il ramènera lui-même sur la
          // connexion. Naviguer d'ici ferait double emploi.
          ref.read(sessionProvider.notifier).deconnecter();
        }
      },
    );
  }
}
