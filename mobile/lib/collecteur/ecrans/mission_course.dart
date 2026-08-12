import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'package:metho_services_mobile/collecteur/depots/depot_agent.dart';
import 'package:metho_services_mobile/noyau/api/erreur_api.dart';
import 'package:metho_services_mobile/collecteur/modeles/mission.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/formats.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';
import 'package:metho_services_mobile/collecteur/ecrans/confirmation_action.dart';

/// Course affectée, vue par le chauffeur.
///
/// Plus simple que la mission Marché : un chauffeur n'engage pas d'argent. Il
/// consulte le véhicule, la période et le client, puis déclare le départ et le
/// retour. Deux gestes, deux boutons.
///
/// Les données viennent de la liste des missions plutôt que d'un appel dédié :
/// l'API n'expose pas de `GET /api/agent/courses/{id}` — seules les transitions
/// le sont. Tout ce qu'affiche cet écran est déjà dans `GET /api/agent/missions`.
class EcranMissionCourse extends ConsumerStatefulWidget {
  const EcranMissionCourse({super.key, required this.mission});

  final Mission mission;

  @override
  ConsumerState<EcranMissionCourse> createState() => _EcranMissionCourseState();
}

class _EcranMissionCourseState extends ConsumerState<EcranMissionCourse> {
  static const _couleur = Couleurs.poleLocation;

  late Mission _mission = widget.mission;
  bool _enCours = false;
  String? _erreur;

  /// Transitions ouvertes, déduites du statut.
  ///
  /// La liste des missions ne les rend pas — seul le détail d'une commande le
  /// fait. On les déduit donc du statut, et **le serveur tranche** : une
  /// transition impossible rend 409, que l'écran affiche.
  List<ActionMission> get _actions => switch (_mission.statut) {
        'confirmee' => const [ActionMission.demarrer],
        'en_cours' => const [ActionMission.terminer],
        _ => const [],
      };

  Future<void> _avancer(ActionMission action) async {
    final confirme = await confirmerLAction(
      context,
      titre: action.libelle,
      explication: action.explication,
      couleur: _couleur,
    );

    if (confirme != true || !mounted) return;

    setState(() {
      _enCours = true;
      _erreur = null;
    });

    try {
      final course = await ref.read(depotAgentProvider).avancerLaCourse(
            courseId: _mission.id,
            transition: action.code,
          );

      if (!mounted) return;

      setState(() {
        _mission = Mission(
          id: _mission.id,
          nature: 'location',
          statut: course.statut,
          statutLibelle: course.statutLibelle,
          titre: _mission.titre,
          sousTitre: _mission.sousTitre,
          quand: _mission.quand,
          montant: _mission.montant,
          telephone: _mission.telephone,
          client: _mission.client,
        );
      });

      ref.invalidate(missionsProvider);
    } on ErreurApi catch (echec) {
      if (mounted) setState(() => _erreur = echec.message);
    } finally {
      if (mounted) setState(() => _enCours = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final textes = Theme.of(context).textTheme;

    return Scaffold(
      appBar: AppBar(
        backgroundColor: _couleur,
        title: Text('Course n°${_mission.id}'),
      ),
      body: ListView(
        padding: const EdgeInsets.all(Espace.bord),
        children: [
          Container(
            width: double.infinity,
            padding: const EdgeInsets.all(Espace.md),
            decoration: BoxDecoration(
              color: _couleur,
              borderRadius: BorderRadius.circular(8),
            ),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(_mission.titre,
                    style: textes.headlineMedium
                        ?.copyWith(color: Colors.white)),
                if (_mission.sousTitre != null)
                  Text(_mission.sousTitre!,
                      style: textes.bodyLarge?.copyWith(
                          color: Colors.white.withValues(alpha: 0.85))),
                const SizedBox(height: Espace.sm),
                Container(
                  padding: const EdgeInsets.symmetric(
                      horizontal: 10, vertical: 4),
                  decoration: BoxDecoration(
                    color: Colors.white.withValues(alpha: 0.2),
                    borderRadius: BorderRadius.circular(999),
                  ),
                  child: Text(_mission.statutLibelle,
                      style: textes.labelSmall?.copyWith(
                          color: Colors.white, fontWeight: FontWeight.w700)),
                ),
              ],
            ),
          ),
          const SizedBox(height: Espace.md),

          if (_erreur != null) ...[
            Container(
              padding: const EdgeInsets.all(Espace.md),
              decoration: BoxDecoration(
                color: Couleurs.errorContainer,
                borderRadius: BorderRadius.circular(4),
              ),
              child: Text(_erreur!,
                  style: const TextStyle(color: Couleurs.onErrorContainer)),
            ),
            const SizedBox(height: Espace.md),
          ],

          _Bloc(
            titre: 'La course',
            lignes: [
              ('Client', _mission.client ?? '—'),
              ('Téléphone', _mission.telephone ?? '—'),
              ('Départ prévu', Formats.dateEtHeure(_mission.quand)),
              ('Montant', Formats.montant(_mission.montant)),
            ],
          ),
          const SizedBox(height: Espace.md),

          _Bloc(
            titre: 'Statut',
            lignes: [('Actuel', _mission.statutLibelle)],
            enfant: _actions.isEmpty
                ? Padding(
                    padding: const EdgeInsets.only(top: Espace.md),
                    child: Text(
                      _mission.estClose
                          ? 'Course terminée : plus rien à déclarer.'
                          : "L'agence doit d'abord confirmer cette réservation.",
                      style: textes.bodyMedium
                          ?.copyWith(color: Couleurs.onSurfaceVariant),
                    ),
                  )
                : Column(
                    children: [
                      const SizedBox(height: Espace.md),
                      for (final action in _actions)
                        FilledButton.icon(
                          style:
                              FilledButton.styleFrom(backgroundColor: _couleur),
                          onPressed: _enCours ? null : () => _avancer(action),
                          icon: Icon(action == ActionMission.demarrer
                              ? Icons.play_arrow
                              : Icons.flag_outlined),
                          label: Text(action.libelle.toUpperCase()),
                        ),
                    ],
                  ),
          ),
        ],
      ),
    );
  }
}

class _Bloc extends StatelessWidget {
  const _Bloc({required this.titre, required this.lignes, this.enfant});

  final String titre;
  final List<(String, String)> lignes;
  final Widget? enfant;

  @override
  Widget build(BuildContext context) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(Espace.md),
      decoration: BoxDecoration(
        color: Couleurs.surfaceContainerLowest,
        borderRadius: BorderRadius.circular(8),
        border: Border.all(color: Couleurs.outlineVariant),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(titre, style: Theme.of(context).textTheme.labelLarge),
          const SizedBox(height: Espace.sm),
          for (final (libelle, valeur) in lignes)
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 4),
              child: Row(
                children: [
                  Expanded(
                    flex: 2,
                    child: Text(libelle,
                        style: Theme.of(context).textTheme.labelSmall),
                  ),
                  Expanded(
                    flex: 3,
                    child: Text(valeur,
                        textAlign: TextAlign.right,
                        style: Theme.of(context).textTheme.bodyMedium),
                  ),
                ],
              ),
            ),
          ?enfant,
        ],
      ),
    );
  }
}
