import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import 'package:metho_services_mobile/collecteur/depots/depot_agent.dart';
import 'package:metho_services_mobile/noyau/auth/controleur_session.dart';
import 'package:metho_services_mobile/collecteur/modeles/mission.dart';
import 'package:metho_services_mobile/collecteur/navigation/routeur.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/formats.dart';
import 'package:metho_services_mobile/noyau/theme/profondeur.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';
import 'package:metho_services_mobile/noyau/widgets/etat_asynchrone.dart';
import 'package:metho_services_mobile/noyau/widgets/menu_compte.dart';
import 'package:metho_services_mobile/noyau/widgets/surfaces.dart';

/// Espace agent : les missions affectées.
///
/// ─────────────────────────────────────────────────────────────────────────
///  UN SEUL ÉCRAN POUR LES DEUX MÉTIERS
///
///  Un collecteur voit ses commandes, un chauffeur ses courses. Deux écrans
///  distincts imposeraient de savoir lequel ouvrir — et un agent qui exerce
///  les deux métiers devrait en changer.
///
///  L'API rend d'ailleurs les trois natures dans le même appel : c'est elle
///  qui filtre selon ce qui est **affecté**. L'application se contente
///  d'afficher, et d'ouvrir le bon écran de détail selon la nature.
/// ─────────────────────────────────────────────────────────────────────────
class EcranAccueilAgent extends ConsumerWidget {
  const EcranAccueilAgent({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final profil = ref.watch(profilProvider);
    final missions = ref.watch(missionsProvider);

    return Scaffold(
      backgroundColor: Couleurs.surface,
      body: RefreshIndicator(
        onRefresh: () async => ref.invalidate(missionsProvider),
        child: CustomScrollView(
          physics: const AlwaysScrollableScrollPhysics(),
          slivers: [
            SliverToBoxAdapter(
              // Ardoise, et non le vert de l'agence : le collecteur doit
              // savoir d'un regard qu'il est dans son outil de travail et non
              // dans l'application cliente.
              child: EnTeteDegrade(
                degrade: Degrades.ardoise,
                lueur: Couleurs.secondaryContainer,
                remplissage: const EdgeInsets.fromLTRB(
                    Espace.bord, 4, Espace.bord, 28),
                enfant: SafeArea(
                  bottom: false,
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const Align(
                        alignment: Alignment.centerRight,
                        child: MenuCompte(surFondSombre: true),
                      ),
                      Text(
                        profil?.agent?.nomComplet ??
                            profil?.utilisateur.nomComplet ??
                            '',
                        style: const TextStyle(
                          fontSize: 22,
                          fontWeight: FontWeight.w800,
                          color: Couleurs.onPrimary,
                        ),
                      ),
                      const SizedBox(height: 2),
                      Text(
                        _metier(profil?.agent?.type),
                        style: const TextStyle(
                          fontSize: 13,
                          fontWeight: FontWeight.w600,
                          color: Couleurs.secondaryFixedDim,
                        ),
                      ),
                      const SizedBox(height: Espace.md),
                      missions.maybeWhen(
                        data: (liste) => _Compteur(
                          nombre: liste.where((m) => !m.estClose).length,
                        ),
                        orElse: () => const SizedBox.shrink(),
                      ),
                    ],
                  ),
                ),
              ),
            ),
            SliverPadding(
              padding: const EdgeInsets.all(Espace.bord),
              sliver: SliverToBoxAdapter(
                child: EtatAsynchrone(
                  valeur: missions,
                  reessayer: () => ref.invalidate(missionsProvider),
                  messageVide: 'Aucune mission en cours.\n'
                      "Vous serez averti dès qu'un dossier vous sera affecté.",
                  donnees: (liste) {
                    final actives = liste.where((m) => !m.estClose).toList();
                    final closes = liste.where((m) => m.estClose).toList();

                    return Column(
                      children: [
                        for (final mission in actives)
                          Padding(
                            padding: const EdgeInsets.only(bottom: Espace.md),
                            child: _CarteMission(
                              mission: mission,
                              onTap: () => _ouvrir(context, mission),
                            ),
                          ),
                        if (closes.isNotEmpty) ...[
                          const SizedBox(height: Espace.sm),
                          Align(
                            alignment: Alignment.centerLeft,
                            child: Text('Terminées',
                                style:
                                    Theme.of(context).textTheme.labelLarge),
                          ),
                          const SizedBox(height: Espace.sm),
                          for (final mission in closes)
                            Padding(
                              padding: const EdgeInsets.only(bottom: Espace.md),
                              child: _CarteMission(
                                mission: mission,
                                onTap: () => _ouvrir(context, mission),
                              ),
                            ),
                        ],
                      ],
                    );
                  },
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }

  /// Ouvre l'écran qui correspond à la nature de la mission.
  void _ouvrir(BuildContext context, Mission mission) {
    if (mission.estCommande) {
      context.push('${Chemins.missionMarche}/${mission.id}');

      return;
    }

    if (mission.estCourse) {
      context.push(Chemins.missionCourse, extra: mission);

      return;
    }

    // Les prestations affectées n'ont pas encore d'écran de terrain : le dire
    // vaut mieux qu'ouvrir un écran vide.
    ScaffoldMessenger.of(context).showSnackBar(
      const SnackBar(content: Text('Écran de prestation à venir.')),
    );
  }

  static String _metier(String? type) => switch (type) {
        'collecteur' => 'Agent collecteur',
        'chauffeur' => 'Chauffeur',
        'technicien' => 'Technicien',
        _ => 'Agent Metho Services',
      };
}

class _Compteur extends StatelessWidget {
  const _Compteur({required this.nombre});

  final int nombre;

  @override
  Widget build(BuildContext context) {
    // Pastille blanche pleine, et non translucide : c'est le seul chiffre de
    // l'en-tête, et il doit se détacher de l'ardoise sans effort de lecture.
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: Espace.md, vertical: 9),
      decoration: BoxDecoration(
        color: Couleurs.surfaceContainerLowest,
        borderRadius: BorderRadius.circular(Rayons.pastille),
        boxShadow: Ombres.flottant(Couleurs.tertiarySombre),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          const Icon(Icons.assignment_outlined,
              size: 16, color: Couleurs.tertiary),
          const SizedBox(width: Espace.sm),
          Text(
            nombre == 0
                ? 'Aucune mission en cours'
                : '$nombre mission${nombre > 1 ? 's' : ''} en cours',
            style: const TextStyle(
              color: Couleurs.onSurface,
              fontWeight: FontWeight.w700,
              fontSize: 13,
            ),
          ),
        ],
      ),
    );
  }
}

/// Une mission dans la liste.
///
/// Hauteur généreuse et chevron : on la touche du pouce, parfois en marchant.
class _CarteMission extends StatelessWidget {
  const _CarteMission({required this.mission, required this.onTap});

  final Mission mission;
  final VoidCallback onTap;

  Color get _couleur => Couleurs.pole(mission.nature);

  IconData get _icone => switch (mission.nature) {
        'marche' => Icons.shopping_basket_outlined,
        'location' => Icons.directions_car_outlined,
        _ => Icons.videocam_outlined,
      };

  @override
  Widget build(BuildContext context) {
    final textes = Theme.of(context).textTheme;

    return CarteALisere(
      degrade: Degrades.pole(mission.nature),
      teinte: _couleur,
      attenuee: mission.estClose,
      surPression: onTap,
      enfant: ConstrainedBox(
        constraints: const BoxConstraints(minHeight: 76 - 28),
        child: Row(
          children: [
              Expanded(
                child: Padding(
                  padding: EdgeInsets.zero,
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Row(
                        children: [
                          Container(
                            height: 16,
                            width: 16,
                            decoration: BoxDecoration(
                              color: _couleur,
                              borderRadius: BorderRadius.circular(5),
                            ),
                            child: Icon(_icone, size: 10, color: Colors.white),
                          ),
                          const SizedBox(width: Espace.sm),
                          Expanded(
                            child: Text(mission.titre,
                                style: textes.titleLarge
                                    ?.copyWith(fontSize: 15),
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis),
                          ),
                          const SizedBox(width: Espace.sm),
                          Pastille(
                            libelle: mission.statutLibelle,
                            couleur: _couleur,
                            eteinte: mission.estClose,
                          ),
                        ],
                      ),
                      const SizedBox(height: Espace.sm),
                      if (mission.client != null)
                        Row(
                          children: [
                            const Icon(Icons.person_outline,
                                size: 15, color: Couleurs.outline),
                            const SizedBox(width: Espace.xs),
                            Expanded(
                              child: Text(mission.client!,
                                  style: textes.labelSmall,
                                  maxLines: 1,
                                  overflow: TextOverflow.ellipsis),
                            ),
                          ],
                        ),
                      if (mission.lieu != null)
                        Row(
                          children: [
                            const Icon(Icons.place_outlined,
                                size: 15, color: Couleurs.outline),
                            const SizedBox(width: Espace.xs),
                            Expanded(
                              child: Text(mission.lieu!,
                                  style: textes.labelSmall,
                                  maxLines: 1,
                                  overflow: TextOverflow.ellipsis),
                            ),
                          ],
                        ),
                      const SizedBox(height: Espace.xs),
                      Row(
                        children: [
                          if (mission.quand != null)
                            Text(Formats.dateCourte(mission.quand),
                                style: textes.labelSmall),
                          const Spacer(),
                          if (mission.montant != null)
                            Text(
                              Formats.montant(mission.montant),
                              style: textes.bodyMedium?.copyWith(
                                fontWeight: FontWeight.w700,
                                // Le budget confié d'une commande n'est pas un
                                // revenu : neutre, pour ne pas le lire comme
                                // une somme à encaisser.
                                color: mission.estCommande
                                    ? Couleurs.onSurfaceVariant
                                    : _couleur,
                              ),
                            ),
                        ],
                      ),
                      if (mission.estCommande && mission.montant != null)
                        Text('budget confié — argent du client',
                            style: textes.labelSmall?.copyWith(fontSize: 10)),
                    ],
                  ),
                ),
              ),
              const Chevron(),
          ],
        ),
      ),
    );
  }
}
