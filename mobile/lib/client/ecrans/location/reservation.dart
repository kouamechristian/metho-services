import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import 'package:metho_services_mobile/noyau/api/erreur_api.dart';
import 'package:metho_services_mobile/client/depots/depot_catalogue.dart';
import 'package:metho_services_mobile/client/depots/depot_demandes.dart';
import 'package:metho_services_mobile/client/depots/depot_dossiers.dart';
import 'package:metho_services_mobile/client/modeles/catalogue.dart';
import 'package:metho_services_mobile/client/modeles/dossier.dart';
import 'package:metho_services_mobile/client/modeles/formule.dart';
import 'package:metho_services_mobile/client/navigation/routeur.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/formats.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';
import 'package:metho_services_mobile/noyau/widgets/etat_asynchrone.dart';
import 'package:metho_services_mobile/client/widgets/recapitulatif.dart';
import 'package:metho_services_mobile/client/widgets/selecteur_formule.dart';

enum _Etape { dates, choixVehicule, recapitulatif, deposee }

/// Réservation d'un véhicule : dates, disponibilité, choix, récapitulatif.
///
/// ─────────────────────────────────────────────────────────────────────────
///  LA COURSE ENTRE LA RECHERCHE ET L'ENVOI
///
///  Entre le moment où l'on affiche les véhicules libres et celui où
///  l'utilisateur valide, quelqu'un d'autre a pu réserver. Rien ne peut
///  l'empêcher — réserver le créneau pendant la réflexion immobiliserait le
///  parc pour des demandes jamais confirmées.
///
///  Le serveur revérifie donc à l'enregistrement et rend **409**. L'écran le
///  traite comme un cas normal : il le dit, et ramène à la recherche.
/// ─────────────────────────────────────────────────────────────────────────
class EcranReservation extends ConsumerStatefulWidget {
  const EcranReservation({super.key});

  @override
  ConsumerState<EcranReservation> createState() => _EcranReservationState();
}

class _EcranReservationState extends ConsumerState<EcranReservation> {
  static const _couleur = Couleurs.poleLocation;

  _Etape _etape = _Etape.dates;

  DateTime? _du;
  DateTime? _au;
  Vehicule? _vehicule;
  Formule? _formule;
  bool _avecChauffeur = false;

  bool _enCours = false;
  String? _erreur;
  Dossier? _deposee;

  /// Durée facturée, telle que le serveur l'a comptée lors de la recherche.
  ///
  /// Jamais recalculée ici : la borne de fin est exclue et quelques heures se
  /// facturent une journée. Deux calculs, ce sont deux résultats un jour.
  int? _joursFactures;

  bool get _periodeComplete =>
      _du != null && _au != null && _au!.isAfter(_du!);

  RechercheVehicules? get _criteres => _periodeComplete
      ? RechercheVehicules(du: _du!, au: _au!)
      : null;

  Future<void> _choisirLaPeriode() async {
    final maintenant = DateTime.now();

    final plage = await showDateRangePicker(
      context: context,
      firstDate: DateTime(maintenant.year, maintenant.month, maintenant.day),
      lastDate: maintenant.add(const Duration(days: 365)),
      initialDateRange: _du != null && _au != null
          ? DateTimeRange(start: _du!, end: _au!)
          : null,
      helpText: 'Période de location',
      saveText: 'Valider',
    );

    if (plage == null || !mounted) return;

    setState(() {
      // Départ à 8 h, retour à 8 h : des heures ouvrables plausibles, que
      // l'agence ajustera à la confirmation. Demander l'heure ici alourdirait
      // la saisie pour une précision que la location n'exige pas.
      _du = DateTime(plage.start.year, plage.start.month, plage.start.day, 8);
      _au = DateTime(plage.end.year, plage.end.month, plage.end.day, 8);

      // Une nouvelle période invalide le véhicule retenu : il n'est peut-être
      // plus libre sur ces dates.
      _vehicule = null;
      _joursFactures = null;
      _erreur = null;
    });
  }

  Future<void> _envoyer() async {
    setState(() {
      _enCours = true;
      _erreur = null;
    });

    try {
      final dossier = await ref.read(depotDemandesProvider).reserverUnVehicule(
            vehiculeId: _vehicule!.id,
            du: _du!,
            au: _au!,
            formuleId: _formule!.id,
            avecChauffeur: _avecChauffeur,
          );

      if (!mounted) return;

      ref.invalidate(mesDossiersProvider);
      setState(() {
        _deposee = dossier;
        _etape = _Etape.deposee;
      });
    } on ErreurApi catch (echec) {
      if (!mounted) return;

      setState(() {
        if (echec.estConflit) {
          // Quelqu'un a réservé entre-temps. La liste affichée est périmée :
          // la relancer plutôt que de laisser réessayer sur un choix mort.
          _erreur = '${echec.message} Choisissez un autre véhicule ou '
              'd\'autres dates.';
          _vehicule = null;
          _etape = _Etape.choixVehicule;

          if (_criteres != null) {
            ref.invalidate(vehiculesLibresProvider(_criteres!));
          }
        } else {
          _erreur = echec.message;
        }
      });
    } finally {
      if (mounted) setState(() => _enCours = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        backgroundColor: _couleur,
        title: const Text('Réserver un véhicule'),
        leading: switch (_etape) {
          _Etape.choixVehicule => IconButton(
              icon: const Icon(Icons.arrow_back),
              onPressed: () => setState(() => _etape = _Etape.dates),
            ),
          _Etape.recapitulatif => IconButton(
              icon: const Icon(Icons.arrow_back),
              onPressed: () => setState(() => _etape = _Etape.choixVehicule),
            ),
          _ => null,
        },
        automaticallyImplyLeading: _etape != _Etape.deposee,
      ),
      body: switch (_etape) {
        _Etape.dates => _etapeDates(),
        _Etape.choixVehicule => _etapeVehicules(),
        _Etape.recapitulatif => _etapeRecapitulatif(),
        _Etape.deposee => DemandeDeposee(
            titre: 'Votre demande est enregistrée',
            reference: 'Réservation n° ${_deposee?.id}',
            message: 'Nous vous confirmons la disponibilité par téléphone, '
                'puis le contrat vous est remis.',
            couleur: _couleur,
            rappel: 'Votre demande n\'immobilise pas encore le véhicule : '
                'c\'est notre confirmation qui l\'engage.',
            onTerminer: () => context.go(Chemins.mesDossiers),
          ),
      },
    );
  }

  // -----------------------------------------------------------------
  // Étape 1 — la période
  // -----------------------------------------------------------------

  Widget _etapeDates() {
    final textes = Theme.of(context).textTheme;

    return ListView(
      padding: const EdgeInsets.all(Espace.bord),
      children: [
        Text(
          'Indiquez vos dates : nous ne montrons que les véhicules réellement '
          'libres sur toute la période.',
          style: textes.bodyMedium?.copyWith(color: Couleurs.onSurfaceVariant),
        ),
        const SizedBox(height: Espace.lg),

        InkWell(
          onTap: _choisirLaPeriode,
          borderRadius: BorderRadius.circular(8),
          child: Container(
            padding: const EdgeInsets.all(Espace.md),
            decoration: BoxDecoration(
              color: Couleurs.surfaceContainerLowest,
              borderRadius: BorderRadius.circular(8),
              border: Border.all(
                color: _periodeComplete ? _couleur : Couleurs.outlineVariant,
                width: _periodeComplete ? 2 : 1,
              ),
            ),
            child: Row(
              children: [
                Icon(Icons.date_range_outlined, color: _couleur),
                const SizedBox(width: Espace.md),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('Période de location', style: textes.labelSmall),
                      const SizedBox(height: Espace.xs),
                      Text(
                        _periodeComplete
                            ? '${Formats.dateCourte(_du)} → ${Formats.dateCourte(_au)}'
                            : 'Choisir les dates',
                        style: textes.bodyLarge?.copyWith(
                          fontWeight: FontWeight.w600,
                          color: _periodeComplete
                              ? Couleurs.onSurface
                              : Couleurs.outline,
                        ),
                      ),
                    ],
                  ),
                ),
                const Icon(Icons.chevron_right, color: Couleurs.outline),
              ],
            ),
          ),
        ),

        const SizedBox(height: Espace.md),
        Container(
          padding: const EdgeInsets.all(Espace.md),
          decoration: BoxDecoration(
            color: Couleurs.surfaceContainerLow,
            borderRadius: BorderRadius.circular(4),
          ),
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              const Icon(Icons.info_outline,
                  size: 20, color: Couleurs.onSurfaceVariant),
              const SizedBox(width: Espace.sm),
              Expanded(
                child: Text(
                  'Départ et retour sont fixés à 8 h. Une location de quelques '
                  'heures se facture une journée ; l\'agence ajuste les heures '
                  'à la confirmation.',
                  style: textes.bodyMedium
                      ?.copyWith(color: Couleurs.onSurfaceVariant),
                ),
              ),
            ],
          ),
        ),

        const SizedBox(height: Espace.lg),
        FilledButton(
          style: FilledButton.styleFrom(backgroundColor: _couleur),
          onPressed: _periodeComplete
              ? () => setState(() => _etape = _Etape.choixVehicule)
              : null,
          child: const Text('VOIR LES VÉHICULES LIBRES'),
        ),
      ],
    );
  }

  // -----------------------------------------------------------------
  // Étape 2 — les véhicules libres
  // -----------------------------------------------------------------

  Widget _etapeVehicules() {
    final criteres = _criteres;

    if (criteres == null) return _etapeDates();

    final disponibilites = ref.watch(vehiculesLibresProvider(criteres));
    final formules = ref.watch(formulesProvider('location'));

    return Column(
      children: [
        Container(
          width: double.infinity,
          color: Couleurs.surfaceContainerLow,
          padding: const EdgeInsets.symmetric(
              horizontal: Espace.bord, vertical: Espace.md),
          child: Row(
            children: [
              const Icon(Icons.date_range_outlined,
                  size: 18, color: Couleurs.onSurfaceVariant),
              const SizedBox(width: Espace.sm),
              Expanded(
                child: Text(
                  '${Formats.dateCourte(_du)} → ${Formats.dateCourte(_au)}',
                  style: Theme.of(context).textTheme.bodyMedium,
                ),
              ),
              TextButton(
                onPressed: () => setState(() => _etape = _Etape.dates),
                child: const Text('Modifier'),
              ),
            ],
          ),
        ),

        if (_erreur != null)
          Container(
            width: double.infinity,
            margin: const EdgeInsets.fromLTRB(
                Espace.bord, Espace.md, Espace.bord, 0),
            padding: const EdgeInsets.all(Espace.md),
            decoration: BoxDecoration(
              color: Couleurs.errorContainer,
              borderRadius: BorderRadius.circular(4),
            ),
            child: Text(_erreur!,
                style: const TextStyle(color: Couleurs.onErrorContainer)),
          ),

        Expanded(
          child: EtatAsynchrone(
            valeur: disponibilites,
            reessayer: () => ref.invalidate(vehiculesLibresProvider(criteres)),
            donnees: (resultat) {
              _joursFactures = resultat.nombreDeJours;

              if (resultat.estVide) {
                return _AucunVehicule(
                  onChangerLesDates: () => setState(() => _etape = _Etape.dates),
                );
              }

              return ListView(
                padding: const EdgeInsets.all(Espace.bord),
                children: [
                  Text(
                    '${resultat.vehicules.length} véhicule'
                    '${resultat.vehicules.length > 1 ? 's' : ''} libre'
                    '${resultat.vehicules.length > 1 ? 's' : ''} sur '
                    '${Formats.jours(resultat.nombreDeJours)}',
                    style: Theme.of(context).textTheme.labelLarge,
                  ),
                  const SizedBox(height: Espace.md),
                  for (final vehicule in resultat.vehicules)
                    Padding(
                      padding: const EdgeInsets.only(bottom: Espace.md),
                      child: _CarteVehicule(
                        vehicule: vehicule,
                        retenu: _vehicule?.id == vehicule.id,
                        onTap: () => setState(() => _vehicule = vehicule),
                      ),
                    ),

                  const SizedBox(height: Espace.sm),
                  SwitchListTile(
                    value: _avecChauffeur,
                    activeThumbColor: _couleur,
                    contentPadding: EdgeInsets.zero,
                    title: const Text('Avec chauffeur'),
                    subtitle: const Text(
                        'Un chauffeur de l\'agence conduit. Il est désigné '
                        'avant le départ.'),
                    onChanged: (valeur) =>
                        setState(() => _avecChauffeur = valeur),
                  ),
                  const SizedBox(height: Espace.md),

                  EtatAsynchrone(
                    valeur: formules,
                    reessayer: () =>
                        ref.invalidate(formulesProvider('location')),
                    donnees: (liste) {
                      _formule ??= liste.isNotEmpty ? liste.first : null;

                      return SelecteurFormule(
                        formules: liste,
                        choisie: _formule,
                        couleur: _couleur,
                        jours: resultat.nombreDeJours ?? 1,
                        onChange: (formule) =>
                            setState(() => _formule = formule),
                      );
                    },
                  ),

                  const SizedBox(height: Espace.lg),
                  FilledButton(
                    style: FilledButton.styleFrom(backgroundColor: _couleur),
                    onPressed: _vehicule == null || _formule == null
                        ? null
                        : () => setState(() {
                              _etape = _Etape.recapitulatif;
                              _erreur = null;
                            }),
                    child: Text(_vehicule == null
                        ? 'CHOISISSEZ UN VÉHICULE'
                        : 'VÉRIFIER MA RÉSERVATION'),
                  ),
                  const SizedBox(height: Espace.lg),
                ],
              );
            },
          ),
        ),
      ],
    );
  }

  // -----------------------------------------------------------------
  // Étape 3 — le récapitulatif
  // -----------------------------------------------------------------

  Widget _etapeRecapitulatif() {
    return Recapitulatif(
      titre: 'Récapitulatif',
      couleur: _couleur,
      libelleValidation: 'Envoyer ma demande',
      enCours: _enCours,
      erreur: _erreur,
      onValider: _envoyer,
      onModifier: () => setState(() => _etape = _Etape.choixVehicule),
      avertissement: 'Votre demande n\'immobilise pas encore le véhicule : '
          'c\'est la confirmation de l\'agence qui l\'engage. Une caution peut '
          'être demandée — elle est consignée, puis rendue au retour.',
      lignes: [
        LigneRecap('Véhicule', _vehicule?.designation ?? '—'),
        if (_vehicule?.categorieLibelle != null)
          LigneRecap('Catégorie', _vehicule!.categorieLibelle!),
        if (_vehicule?.nombrePlaces != null)
          LigneRecap('Places', '${_vehicule!.nombrePlaces} (conducteur compris)'),
        LigneRecap('Du', Formats.date(_du)),
        LigneRecap('Au', Formats.date(_au)),
        LigneRecap('Durée facturée', Formats.jours(_joursFactures),
            enEvidence: true),
        LigneRecap('Conduite',
            _avecChauffeur ? 'Avec chauffeur de l\'agence' : 'Sans chauffeur'),
        LigneRecap('Formule', _formule?.libelle ?? '—'),
        LigneRecap(
          'Montant estimé',
          Formats.montant(
              _formule?.estimationPour(jours: _joursFactures ?? 1)),
          enEvidence: true,
        ),
      ],
    );
  }
}

class _CarteVehicule extends StatelessWidget {
  const _CarteVehicule({
    required this.vehicule,
    required this.retenu,
    required this.onTap,
  });

  final Vehicule vehicule;
  final bool retenu;
  final VoidCallback onTap;

  static const _couleur = Couleurs.poleLocation;

  IconData get _icone => switch (vehicule.categorie) {
        'minibus' || 'bus' => Icons.airport_shuttle_outlined,
        'moto' => Icons.two_wheeler_outlined,
        'utilitaire' || 'pickup' => Icons.local_shipping_outlined,
        _ => Icons.directions_car_outlined,
      };

  @override
  Widget build(BuildContext context) {
    final textes = Theme.of(context).textTheme;

    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(8),
      child: Container(
        constraints: const BoxConstraints(minHeight: 72),
        padding: const EdgeInsets.all(Espace.md),
        decoration: BoxDecoration(
          color: retenu
              ? _couleur.withValues(alpha: 0.06)
              : Couleurs.surfaceContainerLowest,
          borderRadius: BorderRadius.circular(8),
          border: Border.all(
            color: retenu ? _couleur : Couleurs.outlineVariant,
            width: retenu ? 2 : 1,
          ),
        ),
        child: Row(
          children: [
            Container(
              height: 44,
              width: 44,
              decoration: BoxDecoration(
                color: _couleur.withValues(alpha: 0.10),
                borderRadius: BorderRadius.circular(8),
              ),
              child: Icon(_icone, color: _couleur),
            ),
            const SizedBox(width: Espace.md),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(vehicule.designation,
                      style: textes.bodyLarge
                          ?.copyWith(fontWeight: FontWeight.w700)),
                  const SizedBox(height: Espace.xs),
                  Text(
                    [
                      if (vehicule.categorieLibelle != null)
                        vehicule.categorieLibelle!,
                      if (vehicule.nombrePlaces != null)
                        '${vehicule.nombrePlaces} places',
                    ].join(' · '),
                    style: textes.labelSmall,
                  ),
                ],
              ),
            ),
            Icon(
              retenu ? Icons.check_circle : Icons.radio_button_unchecked,
              color: retenu ? _couleur : Couleurs.outline,
            ),
          ],
        ),
      ),
    );
  }
}

class _AucunVehicule extends StatelessWidget {
  const _AucunVehicule({required this.onChangerLesDates});

  final VoidCallback onChangerLesDates;

  @override
  Widget build(BuildContext context) {
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(Espace.lg),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            const Icon(Icons.event_busy_outlined,
                size: 44, color: Couleurs.outlineVariant),
            const SizedBox(height: Espace.md),
            Text(
              'Aucun véhicule n\'est libre sur toute cette période.',
              textAlign: TextAlign.center,
              style: Theme.of(context).textTheme.bodyMedium,
            ),
            const SizedBox(height: Espace.sm),
            Text(
              'Essayez des dates plus courtes, ou un autre créneau.',
              textAlign: TextAlign.center,
              style: Theme.of(context)
                  .textTheme
                  .labelSmall
                  ?.copyWith(color: Couleurs.onSurfaceVariant),
            ),
            const SizedBox(height: Espace.lg),
            OutlinedButton.icon(
              onPressed: onChangerLesDates,
              icon: const Icon(Icons.date_range_outlined),
              label: const Text('Changer les dates'),
            ),
          ],
        ),
      ),
    );
  }
}
