import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import 'package:metho_services_mobile/client/depots/depot_dossiers.dart';
import 'package:metho_services_mobile/client/navigation/routeur.dart';
import 'package:metho_services_mobile/client/widgets/carte_dossier.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/profondeur.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';
import 'package:metho_services_mobile/noyau/widgets/etat_asynchrone.dart';
import 'package:metho_services_mobile/noyau/widgets/menu_compte.dart';
import 'package:metho_services_mobile/noyau/widgets/surfaces.dart';

/// Suivi des dossiers du client : commandes, devis et réservations réunis.
///
/// Cet écran est aussi le témoin de bout en bout de l'ossature : il n'affiche
/// quelque chose que si le jeton a été lu dans le coffre, posé sur la requête,
/// accepté par l'API, et la réponse projetée en modèles.
class EcranMesDossiers extends ConsumerWidget {
  const EcranMesDossiers({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final dossiers = ref.watch(mesDossiersProvider);

    return Scaffold(
      backgroundColor: Couleurs.surface,
      body: Column(
        children: [
          EnTeteDegrade(
            degrade: Degrades.primaire,
            remplissage:
                const EdgeInsets.fromLTRB(Espace.bord, 4, Espace.bord, 24),
            enfant: SafeArea(
              bottom: false,
              child: Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        const Text(
                          'Mes dossiers',
                          style: TextStyle(
                            fontSize: 20,
                            fontWeight: FontWeight.w800,
                            color: Couleurs.onPrimary,
                          ),
                        ),
                        const SizedBox(height: 2),
                        Text(
                          dossiers.maybeWhen(
                            data: (liste) =>
                                '${liste.length} dossier${liste.length > 1 ? 's' : ''} · tous pôles',
                            orElse: () => 'tous pôles',
                          ),
                          style: TextStyle(
                            fontSize: 12,
                            color:
                                Couleurs.primaryFixed.withValues(alpha: 0.9),
                          ),
                        ),
                      ],
                    ),
                  ),
                  const MenuCompte(surFondSombre: true),
                ],
              ),
            ),
          ),
          Expanded(
            child: RefreshIndicator(
              onRefresh: () async => ref.invalidate(mesDossiersProvider),
              child: CustomScrollView(
                // Toujours défilable : sans cela, le geste de rafraîchissement
                // ne part pas quand la liste est vide — précisément le moment
                // où l'on a le plus envie de réessayer.
                physics: const AlwaysScrollableScrollPhysics(),
                slivers: [
                  SliverPadding(
                    padding: const EdgeInsets.fromLTRB(
                        Espace.bord, Espace.bord, Espace.bord, Espace.lg * 4),
                    sliver: SliverToBoxAdapter(
                      child: EtatAsynchrone(
                        valeur: dossiers,
                        reessayer: () => ref.invalidate(mesDossiersProvider),
                        messageVide: "Vous n'avez encore aucun dossier.\n"
                            'Dès votre première demande, vous suivrez ici son '
                            'avancement.',
                        donnees: (liste) => Column(
                          children: [
                            for (final dossier in liste)
                              Padding(
                                padding: const EdgeInsets.only(bottom: 12),
                                child: CarteDossier(
                                  dossier: dossier,
                                  // Seul le pôle Marché a son écran de suivi
                                  // pour l'instant : le dire vaut mieux
                                  // qu'ouvrir un écran vide.
                                  onTap: () => dossier.pole == 'marche'
                                      ? context.push(
                                          '${Chemins.suiviCommande}/${dossier.id}')
                                      : ScaffoldMessenger.of(context)
                                          .showSnackBar(const SnackBar(
                                          content:
                                              Text('Écran de détail à venir.'),
                                        )),
                                ),
                              ),
                          ],
                        ),
                      ),
                    ),
                  ),
                ],
              ),
            ),
          ),
        ],
      ),
      // Terracotta : c'est l'unique action d'appel de l'écran, et la maquette
      // réserve cette couleur à ce rôle. Elle ne réapparaît nulle part
      // ailleurs dans le parcours client.
      floatingActionButton: _BoutonNouvelleDemande(
        surPression: () => _choisirUnPole(context),
      ),
    );
  }

  /// Feuille de choix du pôle.
  ///
  /// Depuis cet écran, « nouvelle demande » n'a pas de destination évidente :
  /// les trois pôles sont également plausibles. Demander plutôt que deviner.
  void _choisirUnPole(BuildContext context) {
    showModalBottomSheet<void>(
      context: context,
      showDragHandle: true,
      builder: (feuille) => SafeArea(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(
                  Espace.bord, 0, Espace.bord, Espace.sm),
              child: Align(
                alignment: Alignment.centerLeft,
                child: Text('Quelle demande ?',
                    style: Theme.of(feuille).textTheme.titleLarge),
              ),
            ),
            const _Choix(
              couleur: Couleurs.poleMarche,
              icone: Icons.shopping_basket_outlined,
              titre: 'Commander mes courses',
              sousTitre: 'Pôle Marché',
              chemin: Chemins.commandeMarche,
            ),
            const _Choix(
              couleur: Couleurs.polePrestation,
              icone: Icons.videocam_outlined,
              titre: 'Demander un devis',
              sousTitre: 'Pôle Prestations',
              chemin: Chemins.demandePrestation,
            ),
            const _Choix(
              couleur: Couleurs.poleLocation,
              icone: Icons.directions_car_outlined,
              titre: 'Réserver un véhicule',
              sousTitre: 'Pôle Location',
              chemin: Chemins.reservation,
            ),
            const SizedBox(height: Espace.md),
          ],
        ),
      ),
    );
  }
}

/// Bouton flottant « Nouvelle demande », en dégradé terracotta.
///
/// `FloatingActionButton` ne peint pas de dégradé : on le construit à la main
/// plutôt que d'accepter un aplat qui jurerait avec le reste de l'écran.
class _BoutonNouvelleDemande extends StatelessWidget {
  const _BoutonNouvelleDemande({required this.surPression});

  final VoidCallback surPression;

  @override
  Widget build(BuildContext context) {
    return Container(
      height: 52,
      decoration: BoxDecoration(
        gradient: Degrades.urgence,
        borderRadius: BorderRadius.circular(26),
        boxShadow: Ombres.bouton(Couleurs.secondary),
      ),
      child: Material(
        color: Colors.transparent,
        child: InkWell(
          onTap: surPression,
          borderRadius: BorderRadius.circular(26),
          child: const Padding(
            padding: EdgeInsets.symmetric(horizontal: 22),
            child: Row(
              mainAxisSize: MainAxisSize.min,
              children: [
                Icon(Icons.add, size: 18, color: Couleurs.onSecondary),
                SizedBox(width: Espace.sm),
                Text(
                  'Nouvelle demande',
                  style: TextStyle(
                    fontSize: 13,
                    fontWeight: FontWeight.w700,
                    color: Couleurs.onSecondary,
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _Choix extends StatelessWidget {
  const _Choix({
    required this.couleur,
    required this.icone,
    required this.titre,
    required this.sousTitre,
    required this.chemin,
  });

  final Color couleur;
  final IconData icone;
  final String titre;
  final String sousTitre;
  final String chemin;

  @override
  Widget build(BuildContext context) {
    return ListTile(
      minTileHeight: 64,
      leading: Container(
        height: 40,
        width: 40,
        decoration: BoxDecoration(
          color: couleur.withValues(alpha: 0.12),
          borderRadius: BorderRadius.circular(8),
        ),
        child: Icon(icone, color: couleur),
      ),
      title: Text(titre),
      subtitle: Text(sousTitre),
      trailing: const Icon(Icons.chevron_right),
      onTap: () {
        Navigator.of(context).pop();
        context.push(chemin);
      },
    );
  }
}
