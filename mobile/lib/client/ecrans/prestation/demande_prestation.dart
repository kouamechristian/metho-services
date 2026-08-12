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

enum _Etape { saisie, recapitulatif, deposee }

/// Demande de prestation — un devis chiffré, pas une commande.
///
/// Le devis n'engage à rien : c'est une proposition. L'écran le dit, parce
/// qu'un montant affiché sans cette précision se lit comme une facture.
class EcranDemandePrestation extends ConsumerStatefulWidget {
  const EcranDemandePrestation({super.key});

  @override
  ConsumerState<EcranDemandePrestation> createState() =>
      _EcranDemandePrestationState();
}

class _EcranDemandePrestationState
    extends ConsumerState<EcranDemandePrestation> {
  static const _couleur = Couleurs.polePrestation;

  final _formulaire = GlobalKey<FormState>();
  final _lieu = TextEditingController();
  final _precisions = TextEditingController();

  _Etape _etape = _Etape.saisie;
  TypePrestation? _type;
  Formule? _formule;
  DateTime? _datePrevue;

  /// Durée en heures. L'API compte en secondes ; personne ne raisonne ainsi,
  /// la conversion se fait au dernier moment.
  double _heures = 1;

  bool _enCours = false;
  String? _erreur;
  Map<String, String> _violations = const {};
  Dossier? _deposee;

  int? get _dureeSecondes =>
      (_type?.factureeALaDuree ?? false) ? (_heures * 3600).round() : null;

  @override
  void dispose() {
    _lieu.dispose();
    _precisions.dispose();
    super.dispose();
  }

  Future<void> _choisirLaDate() async {
    final maintenant = DateTime.now();

    final jour = await showDatePicker(
      context: context,
      initialDate: _datePrevue ?? maintenant.add(const Duration(days: 2)),
      // Pas de date passée : une prestation ne se planifie pas hier.
      firstDate: maintenant,
      lastDate: maintenant.add(const Duration(days: 365)),
      helpText: 'Date souhaitée',
    );

    if (jour == null || !mounted) return;

    final heure = await showTimePicker(
      context: context,
      initialTime: TimeOfDay.fromDateTime(_datePrevue ?? maintenant),
      helpText: 'Heure souhaitée',
    );

    if (!mounted) return;

    setState(() {
      _datePrevue = DateTime(
        jour.year,
        jour.month,
        jour.day,
        heure?.hour ?? 9,
        heure?.minute ?? 0,
      );
    });
  }

  void _versLeRecapitulatif() {
    if (!_formulaire.currentState!.validate()) return;
    if (_type == null || _formule == null) return;

    FocusScope.of(context).unfocus();
    setState(() {
      _etape = _Etape.recapitulatif;
      _erreur = null;
    });
  }

  Future<void> _envoyer() async {
    setState(() {
      _enCours = true;
      _erreur = null;
    });

    try {
      final dossier =
          await ref.read(depotDemandesProvider).demanderUnePrestation(
                type: _type!.code,
                formuleId: _formule!.id,
                dureeSecondes: _dureeSecondes,
                lieu: _lieu.text,
                datePrevue: _datePrevue,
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
        _erreur = echec.message;
        _violations = echec.parChamp;
        if (echec.estInvalide) _etape = _Etape.saisie;
      });
    } finally {
      if (mounted) setState(() => _enCours = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final catalogue = ref.watch(cataloguePrestationsProvider);

    return Scaffold(
      appBar: AppBar(
        backgroundColor: _couleur,
        title: const Text('Demander un devis'),
        leading: _etape == _Etape.recapitulatif
            ? IconButton(
                icon: const Icon(Icons.arrow_back),
                onPressed: () => setState(() => _etape = _Etape.saisie),
              )
            : null,
        automaticallyImplyLeading: _etape != _Etape.deposee,
      ),
      body: switch (_etape) {
        _Etape.deposee => DemandeDeposee(
            titre: 'Votre devis est établi',
            reference: 'Devis n° ${_deposee?.id}',
            message: 'Nous vous rappelons pour en préciser les détails.',
            couleur: _couleur,
            rappel: 'Ce prix est figé : une évolution ultérieure de notre '
                'grille restera sans effet sur votre devis. Le devis n\'engage '
                'à rien tant que vous ne l\'avez pas accepté.',
            onTerminer: () => context.go(Chemins.mesDossiers),
          ),
        _Etape.recapitulatif => Recapitulatif(
            titre: 'Récapitulatif',
            couleur: _couleur,
            libelleValidation: 'Demander ce devis',
            enCours: _enCours,
            erreur: _erreur,
            onValider: _envoyer,
            onModifier: () => setState(() => _etape = _Etape.saisie),
            avertissement: 'Un devis est une proposition chiffrée, pas une '
                'commande. Il n\'engage l\'agence qu\'une fois que vous '
                'l\'avez accepté.',
            lignes: [
              LigneRecap('Prestation', _type?.libelle ?? '—'),
              LigneRecap(
                'Montant estimé',
                Formats.montant(_formule?.estimationPour(
                    valeur: _dureeSecondes)),
                enEvidence: true,
              ),
              LigneRecap('Formule', _formule?.libelle ?? '—'),
              if (_type?.factureeALaDuree ?? false)
                LigneRecap('Durée', Formats.duree(_dureeSecondes)),
              LigneRecap('Date souhaitée',
                  _datePrevue == null ? 'à convenir' : Formats.dateEtHeure(_datePrevue)),
              LigneRecap('Lieu',
                  _lieu.text.trim().isEmpty ? 'sans objet' : _lieu.text.trim()),
              if (_precisions.text.trim().isNotEmpty)
                LigneRecap('Précisions', _precisions.text.trim()),
            ],
          ),
        _Etape.saisie => EtatAsynchrone(
            valeur: catalogue,
            reessayer: () => ref.invalidate(cataloguePrestationsProvider),
            donnees: (contenu) {
              _type ??= contenu.types.isNotEmpty ? contenu.types.first : null;
              _formule ??=
                  contenu.formules.isNotEmpty ? contenu.formules.first : null;

              if (contenu.types.isEmpty || contenu.formules.isEmpty) {
                return const Center(
                  child: Padding(
                    padding: EdgeInsets.all(Espace.lg),
                    child: Text(
                      'Le catalogue des prestations n\'est pas encore publié.',
                      textAlign: TextAlign.center,
                    ),
                  ),
                );
              }

              return _saisie(contenu.types, contenu.formules);
            },
          ),
      },
    );
  }

  Widget _saisie(List<TypePrestation> types, List<Formule> formules) {
    final textes = Theme.of(context).textTheme;

    return Form(
      key: _formulaire,
      child: ListView(
        padding: const EdgeInsets.all(Espace.bord),
        children: [
          Text(
            'Décrivez votre besoin : nous le chiffrons immédiatement, et le '
            'prix ne bouge plus.',
            style: textes.bodyMedium?.copyWith(color: Couleurs.onSurfaceVariant),
          ),
          const SizedBox(height: Espace.lg),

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

          Text('Nature de la prestation', style: textes.labelLarge),
          const SizedBox(height: Espace.sm),
          Wrap(
            spacing: Espace.sm,
            runSpacing: Espace.sm,
            children: [
              for (final type in types)
                ChoiceChip(
                  label: Text(type.libelle),
                  selected: _type?.code == type.code,
                  selectedColor: _couleur.withValues(alpha: 0.14),
                  labelStyle: TextStyle(
                    color: _type?.code == type.code
                        ? _couleur
                        : Couleurs.onSurfaceVariant,
                    fontWeight: FontWeight.w600,
                    fontSize: 13,
                  ),
                  onSelected: (_) => setState(() => _type = type),
                ),
            ],
          ),
          const SizedBox(height: Espace.lg),

          // La durée ne s'affiche que si elle change quelque chose au prix.
          if (_type?.factureeALaDuree ?? false) ...[
            Text('Durée du rendu final', style: textes.labelLarge),
            Row(
              children: [
                Expanded(
                  child: Slider(
                    value: _heures,
                    min: 0.5,
                    max: 12,
                    divisions: 23,
                    activeColor: _couleur,
                    label: Formats.duree((_heures * 3600).round()),
                    onChanged: (valeur) => setState(() => _heures = valeur),
                  ),
                ),
                SizedBox(
                  width: 72,
                  child: Text(
                    Formats.duree((_heures * 3600).round()),
                    textAlign: TextAlign.end,
                    style: textes.bodyLarge?.copyWith(fontWeight: FontWeight.w700),
                  ),
                ),
              ],
            ),
            Text('C\'est elle qui détermine le palier tarifaire appliqué.',
                style: textes.labelSmall),
            const SizedBox(height: Espace.lg),
          ],

          // Le lieu n'a de sens que pour une prestation sur place.
          if (_type?.seDerouleSurPlace ?? false) ...[
            TextFormField(
              controller: _lieu,
              textCapitalization: TextCapitalization.words,
              decoration: InputDecoration(
                labelText: 'Lieu de l\'intervention',
                prefixIcon: const Icon(Icons.place_outlined),
                errorText: _violations['lieu'],
              ),
              validator: (valeur) => (valeur ?? '').trim().isEmpty
                  ? 'Cette prestation se déroule sur place : indiquez où.'
                  : null,
            ),
            const SizedBox(height: Espace.md),
          ],

          _ChampDate(
            date: _datePrevue,
            onTap: _choisirLaDate,
            onEffacer: () => setState(() => _datePrevue = null),
          ),
          const SizedBox(height: Espace.md),

          TextFormField(
            controller: _precisions,
            minLines: 3,
            maxLines: 6,
            maxLength: 1000,
            textCapitalization: TextCapitalization.sentences,
            decoration: const InputDecoration(
              labelText: 'Précisions (facultatif)',
              alignLabelWithHint: true,
              helperText: 'Contexte, contraintes, attentes particulières.',
            ),
          ),
          const SizedBox(height: Espace.md),

          SelecteurFormule(
            formules: formules,
            choisie: _formule,
            couleur: _couleur,
            onChange: (formule) => setState(() => _formule = formule),
          ),

          const SizedBox(height: Espace.lg),
          FilledButton(
            style: FilledButton.styleFrom(backgroundColor: _couleur),
            onPressed: _versLeRecapitulatif,
            child: const Text('VÉRIFIER MA DEMANDE'),
          ),
          const SizedBox(height: Espace.lg),
        ],
      ),
    );
  }
}

class _ChampDate extends StatelessWidget {
  const _ChampDate({
    required this.date,
    required this.onTap,
    required this.onEffacer,
  });

  final DateTime? date;
  final VoidCallback onTap;
  final VoidCallback onEffacer;

  @override
  Widget build(BuildContext context) {
    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(4),
      child: InputDecorator(
        decoration: InputDecoration(
          labelText: 'Date souhaitée (facultatif)',
          prefixIcon: const Icon(Icons.event_outlined),
          suffixIcon: date == null
              ? null
              : IconButton(
                  icon: const Icon(Icons.close),
                  tooltip: 'Effacer',
                  onPressed: onEffacer,
                ),
          helperText: 'À défaut, nous convenons ensemble d\'une date.',
        ),
        child: Text(
          date == null ? 'À convenir' : Formats.dateEtHeure(date),
          style: Theme.of(context).textTheme.bodyLarge?.copyWith(
                color: date == null ? Couleurs.outline : Couleurs.onSurface,
              ),
        ),
      ),
    );
  }
}
