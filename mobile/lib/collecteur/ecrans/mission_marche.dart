import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:image_picker/image_picker.dart';

import 'package:metho_services_mobile/collecteur/depots/depot_agent.dart';
import 'package:metho_services_mobile/noyau/api/erreur_api.dart';
import 'package:metho_services_mobile/noyau/modeles/commande.dart';
import 'package:metho_services_mobile/collecteur/modeles/mission.dart';
import 'package:metho_services_mobile/collecteur/ecrans/confirmation_action.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/formats.dart';
import 'package:metho_services_mobile/noyau/theme/profondeur.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';
import 'package:metho_services_mobile/noyau/widgets/carte_monnaie.dart';
import 'package:metho_services_mobile/noyau/widgets/etat_asynchrone.dart';
import 'package:metho_services_mobile/noyau/widgets/surfaces.dart';

/// Mission Marché, vue par le collecteur.
///
/// ═════════════════════════════════════════════════════════════════════════
///  UN ÉCRAN DE TERRAIN
///
///  Il est consulté debout, au marché, d'une main, souvent en plein soleil.
///  Trois conséquences sur sa conception :
///
///  • **la monnaie à rendre est en haut, en grand.** C'est le seul chiffre que
///    le collecteur doit avoir en tête à chaque instant : il ne peut pas
///    dépenser au-delà du budget sans avancer son propre argent ;
///  • **la saisie d'une dépense tient en deux champs** et reste accessible
///    sans défiler ;
///  • **chaque changement de statut demande confirmation.** Déclarer « livré »
///    par erreur clôt une commande que seul l'agent pouvait faire avancer.
/// ═════════════════════════════════════════════════════════════════════════
class EcranMissionMarche extends ConsumerStatefulWidget {
  const EcranMissionMarche({super.key, required this.id});

  final int id;

  @override
  ConsumerState<EcranMissionMarche> createState() => _EcranMissionMarcheState();
}

class _EcranMissionMarcheState extends ConsumerState<EcranMissionMarche> {
  static const _couleur = Couleurs.poleMarche;

  final _libelle = TextEditingController();
  final _montant = TextEditingController();

  /// Bilan financier faisant foi, tel que le serveur l'a recalculé au dernier
  /// appel. Jamais recalculé localement : deux calculs, ce sont deux
  /// résultats un jour — et sur de l'argent, cela ne pardonne pas.
  FinancesCommande? _finances;

  /// Dépenses connues, tenues à jour au fil des saisies pour éviter de
  /// recharger tout l'écran après chaque poste.
  List<DepenseCommande> _depenses = [];

  bool _enCours = false;
  String? _erreur;

  /// Dépense dont la photo est en cours d'envoi.
  int? _envoiEnCoursPour;

  @override
  void dispose() {
    _libelle.dispose();
    _montant.dispose();
    super.dispose();
  }

  int get _montantSaisi =>
      int.tryParse(_montant.text.replaceAll(RegExp(r'\D'), '')) ?? 0;

  /// Monnaie à rendre si la dépense en cours de saisie était validée.
  ///
  /// Affichée pendant la frappe : au marché, la question n'est pas « combien
  /// me reste-t-il ? » mais « me restera-t-il assez après cet achat ? ».
  int get _monnaieProjetee {
    final actuelle = _finances?.monnaieARendre ?? 0;

    return actuelle - _montantSaisi;
  }

  // -----------------------------------------------------------------
  // Actions
  // -----------------------------------------------------------------

  Future<void> _saisirLaDepense() async {
    final libelle = _libelle.text.trim();

    if (libelle.isEmpty || _montantSaisi <= 0) {
      setState(() => _erreur = 'Indiquez le poste et son montant.');

      return;
    }

    setState(() {
      _enCours = true;
      _erreur = null;
    });

    try {
      final resultat = await ref.read(depotAgentProvider).saisirDepense(
            commandeId: widget.id,
            libelle: libelle,
            montant: _montantSaisi,
          );

      if (!mounted) return;

      setState(() {
        _depenses = [..._depenses, resultat.depense];
        _finances = resultat.finances;
        _libelle.clear();
        _montant.clear();
      });

      // Le collecteur enchaîne les postes : lui rendre le clavier sur le
      // libellé évite un aller-retour par écran.
      FocusScope.of(context).requestFocus(_focusLibelle);
    } on ErreurApi catch (echec) {
      if (mounted) setState(() => _erreur = echec.message);
    } finally {
      if (mounted) setState(() => _enCours = false);
    }
  }

  final FocusNode _focusLibelle = FocusNode();

  Future<void> _photographierLeRecu(DepenseCommande depense) async {
    final cliche = await ImagePicker().pickImage(
      source: ImageSource.camera,
      // Le serveur plafonne à 8 Mo et n'a pas besoin de plus : un reçu de
      // marché se lit largement à cette définition, et l'envoi passe sur une
      // connexion médiocre.
      maxWidth: 1600,
      imageQuality: 70,
    );

    if (cliche == null || !mounted) return;

    setState(() {
      _envoiEnCoursPour = depense.id;
      _erreur = null;
    });

    try {
      final misAJour = await ref.read(depotAgentProvider).envoyerJustificatif(
            depenseId: depense.id,
            photo: cliche,
          );

      if (!mounted) return;

      setState(() {
        _depenses = [
          for (final d in _depenses) d.id == misAJour.id ? misAJour : d,
        ];
      });
    } on ErreurApi catch (echec) {
      if (mounted) {
        setState(() => _erreur = 'Reçu refusé : ${echec.message}');
      }
    } finally {
      if (mounted) setState(() => _envoiEnCoursPour = null);
    }
  }

  Future<void> _avancer(String transition, CommandeDetail commande) async {
    final action = ActionMission.parCode(transition);

    final confirme = await confirmerLAction(
      context,
      titre: action?.libelle ?? transition,
      explication: action?.explication ?? 'Cette action fera avancer la commande.',
      avertissement: transition == 'terminer_achats' && _sansJustificatif > 0
          ? '$_sansJustificatif dépense(s) n\'ont pas encore de reçu. '
              'Photographiez-les tant que vous êtes au marché.'
          : null,
      couleur: _couleur,
    );

    if (confirme != true || !mounted) return;

    setState(() {
      _enCours = true;
      _erreur = null;
    });

    try {
      await ref.read(depotAgentProvider).avancerLaCommande(
            commandeId: widget.id,
            transition: transition,
          );

      if (!mounted) return;

      // Recharge le détail : les transitions ouvertes ont changé, et seul le
      // serveur sait lesquelles le sont désormais.
      ref.invalidate(missionMarcheProvider(widget.id));
      ref.invalidate(missionsProvider);
    } on ErreurApi catch (echec) {
      if (!mounted) return;

      setState(() {
        // 409 : le statut a bougé ailleurs. Recharger vaut mieux que d'insister.
        _erreur = echec.estConflit
            ? '${echec.message} L\'écran a été actualisé.'
            : echec.message;
      });

      if (echec.estConflit) ref.invalidate(missionMarcheProvider(widget.id));
    } finally {
      if (mounted) setState(() => _enCours = false);
    }
  }

  int get _sansJustificatif =>
      _depenses.where((d) => !d.justificatif).length;

  // -----------------------------------------------------------------
  // Rendu
  // -----------------------------------------------------------------

  @override
  Widget build(BuildContext context) {
    final mission = ref.watch(missionMarcheProvider(widget.id));

    return Scaffold(
      backgroundColor: Couleurs.surface,
      appBar: AppBar(
        title: Text('Mission n°${widget.id}'),
        foregroundColor: Couleurs.onPrimary,
        backgroundColor: Colors.transparent,
        flexibleSpace: const DecoratedBox(
            decoration: BoxDecoration(gradient: Degrades.primaire)),
      ),
      body: EtatAsynchrone(
        valeur: mission,
        reessayer: () => ref.invalidate(missionMarcheProvider(widget.id)),
        donnees: (donnees) {
          // Première lecture : on adopte l'état du serveur. Les saisies
          // suivantes le font évoluer sans recharger.
          _finances ??= donnees.commande.finances;
          if (_depenses.isEmpty && donnees.commande.depenses.isNotEmpty) {
            _depenses = donnees.commande.depenses;
          }

          return _contenu(donnees.commande, donnees.transitions);
        },
      ),
    );
  }

  Widget _contenu(CommandeDetail commande, List<String> transitions) {
    final textes = Theme.of(context).textTheme;
    final saisieOuverte = commande.etape == EtapeCommande.enCourse;

    return RefreshIndicator(
      onRefresh: () async => ref.invalidate(missionMarcheProvider(widget.id)),
      child: ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.all(Espace.bord),
        children: [
          // --- Le chiffre qui compte ---------------------------------
          CarteMonnaie(
            finances: _finances ?? const FinancesCommande(),
            projection: _montantSaisi > 0 ? _monnaieProjetee : null,
          ),
          const SizedBox(height: 14),

          if (_erreur != null) ...[
            _Bandeau(message: _erreur!),
            const SizedBox(height: Espace.md),
          ],

          // --- Statut et actions -------------------------------------
          _Bloc(
            titre: 'Statut : ${commande.statutLibelle}',
            enfant: transitions.isEmpty
                ? Text('Aucune action ne vous est ouverte pour le moment.',
                    style: textes.bodyMedium
                        ?.copyWith(color: Couleurs.onSurfaceVariant))
                : Column(
                    children: [
                      for (final transition in transitions)
                        Padding(
                          padding: const EdgeInsets.only(bottom: Espace.sm),
                          child: BoutonDegrade(
                            libelle: ActionMission.libelleDe(transition)
                                .toUpperCase(),
                            degrade: Degrades.primaire,
                            icone: Icons.arrow_forward,
                            surPression: _enCours
                                ? null
                                : () => _avancer(transition, commande),
                          ),
                        ),
                    ],
                  ),
          ),
          const SizedBox(height: Espace.md),

          // --- La liste de courses ------------------------------------
          _Bloc(
            titre: 'Liste de courses',
            enfant: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                SelectableText(commande.listeCourses, style: textes.bodyLarge),
                const Divider(height: Espace.lg * 1.5),
                _Ligne('Client', commande.collecteur == null
                    ? '—'
                    : commande.collecteur!),
                _Ligne('Livraison', commande.lieuLivraison ?? '—'),
                _Ligne('Téléphone', commande.telephone ?? '—'),
              ],
            ),
          ),
          const SizedBox(height: Espace.md),

          // --- Saisie d'une dépense -----------------------------------
          if (saisieOuverte) ...[
            _Bloc(
              titre: 'Saisir une dépense',
              enfant: Column(
                children: [
                  TextField(
                    controller: _libelle,
                    focusNode: _focusLibelle,
                    textCapitalization: TextCapitalization.sentences,
                    textInputAction: TextInputAction.next,
                    decoration: const InputDecoration(
                      labelText: "Poste d'achat",
                      hintText: 'Riz 25 kg',
                      prefixIcon: Icon(Icons.shopping_basket_outlined),
                    ),
                  ),
                  const SizedBox(height: Espace.sm),
                  TextField(
                    controller: _montant,
                    keyboardType: TextInputType.number,
                    inputFormatters: [FilteringTextInputFormatter.digitsOnly],
                    textInputAction: TextInputAction.done,
                    onChanged: (_) => setState(() {}),
                    onSubmitted: (_) => _saisirLaDepense(),
                    decoration: const InputDecoration(
                      labelText: 'Montant payé',
                      suffixText: 'FCFA',
                      prefixIcon: Icon(Icons.payments_outlined),
                    ),
                  ),
                  const SizedBox(height: Espace.md),
                  BoutonDegrade(
                    libelle: 'AJOUTER LA DÉPENSE',
                    degrade: Degrades.primaire,
                    icone: Icons.add,
                    surPression: _enCours ? null : _saisirLaDepense,
                  ),
                ],
              ),
            ),
            const SizedBox(height: Espace.md),
          ],

          // --- Les dépenses saisies ------------------------------------
          _Bloc(
            titre: 'Dépenses saisies (${_depenses.length})',
            enfant: _depenses.isEmpty
                ? Text(
                    saisieOuverte
                        ? 'Aucune dépense pour l\'instant. Saisissez chaque '
                            'poste au fil des achats.'
                        : 'Aucune dépense saisie.',
                    style: textes.bodyMedium
                        ?.copyWith(color: Couleurs.onSurfaceVariant),
                  )
                : Column(
                    children: [
                      for (final depense in _depenses)
                        _LigneDepense(
                          depense: depense,
                          envoiEnCours: _envoiEnCoursPour == depense.id,
                          onPhotographier: saisieOuverte
                              ? () => _photographierLeRecu(depense)
                              : null,
                        ),
                      // Terracotta : la seule alerte de l'écran, et la seule
                      // chose que le collecteur ne pourra plus corriger une
                      // fois parti du marché.
                      if (_sansJustificatif > 0)
                        Container(
                          margin: const EdgeInsets.only(top: 10),
                          padding: const EdgeInsets.symmetric(
                              horizontal: 12, vertical: 10),
                          decoration: BoxDecoration(
                            color: Couleurs.secondary.withValues(alpha: 0.1),
                            borderRadius:
                                BorderRadius.circular(Rayons.controle - 2),
                          ),
                          child: Row(
                            children: [
                              const Icon(Icons.warning_amber_rounded,
                                  size: 16, color: Couleurs.secondary),
                              const SizedBox(width: Espace.sm),
                              Expanded(
                                child: Text(
                                  '$_sansJustificatif dépense(s) sans reçu. '
                                  'Photographiez-les tant que vous êtes sur '
                                  'place.',
                                  style: textes.labelSmall?.copyWith(
                                    fontSize: 11,
                                    fontWeight: FontWeight.w600,
                                    color: Couleurs.secondary,
                                  ),
                                ),
                              ),
                            ],
                          ),
                        ),
                    ],
                  ),
          ),

          const SizedBox(height: Espace.lg),
        ],
      ),
    );
  }
}

class _LigneDepense extends StatelessWidget {
  const _LigneDepense({
    required this.depense,
    required this.envoiEnCours,
    this.onPhotographier,
  });

  final DepenseCommande depense;
  final bool envoiEnCours;
  final VoidCallback? onPhotographier;

  @override
  Widget build(BuildContext context) {
    final textes = Theme.of(context).textTheme;

    return Container(
      constraints: const BoxConstraints(minHeight: 56),
      padding: const EdgeInsets.symmetric(vertical: Espace.sm),
      decoration: const BoxDecoration(
        border: Border(bottom: BorderSide(color: Couleurs.outlineVariant)),
      ),
      child: Row(
        children: [
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(depense.libelle, style: textes.bodyLarge),
                Text(Formats.montant(depense.montant),
                    style: textes.labelSmall),
              ],
            ),
          ),
          if (envoiEnCours)
            const SizedBox(
              height: 24,
              width: 24,
              child: CircularProgressIndicator(strokeWidth: 2),
            )
          else if (depense.justificatif)
            const Row(
              children: [
                Icon(Icons.check_circle, size: 18, color: Couleurs.poleMarche),
                SizedBox(width: Espace.xs),
                Text('Reçu', style: TextStyle(fontSize: 12)),
              ],
            )
          else if (onPhotographier != null)
            // Cible large : on photographie d'une main, parfois en marchant.
            IconButton.filledTonal(
              onPressed: onPhotographier,
              tooltip: 'Photographier le reçu',
              iconSize: 22,
              constraints: const BoxConstraints(
                minWidth: ThemeMetho.cibleTactileMin,
                minHeight: ThemeMetho.cibleTactileMin,
              ),
              icon: const Icon(Icons.photo_camera_outlined),
            )
          else
            Text('sans reçu', style: textes.labelSmall),
        ],
      ),
    );
  }
}

class _Bloc extends StatelessWidget {
  const _Bloc({required this.titre, required this.enfant});

  final String titre;
  final Widget enfant;

  @override
  Widget build(BuildContext context) {
    return CarteFlottante(
      enfant: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            titre,
            style: Theme.of(context).textTheme.labelLarge?.copyWith(
                  fontSize: 13,
                  color: Couleurs.onSurfaceVariant,
                ),
          ),
          const SizedBox(height: 12),
          enfant,
        ],
      ),
    );
  }
}

class _Ligne extends StatelessWidget {
  const _Ligne(this.libelle, this.valeur);

  final String libelle;
  final String valeur;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 4),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Expanded(
            flex: 2,
            child:
                Text(libelle, style: Theme.of(context).textTheme.labelSmall),
          ),
          Expanded(
            flex: 3,
            child: Text(valeur,
                textAlign: TextAlign.right,
                style: Theme.of(context).textTheme.bodyMedium),
          ),
        ],
      ),
    );
  }
}

class _Bandeau extends StatelessWidget {
  const _Bandeau({required this.message});

  final String message;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(Espace.md),
      decoration: BoxDecoration(
        color: Couleurs.errorContainer,
        borderRadius: BorderRadius.circular(Rayons.controle),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Icon(Icons.error_outline,
              size: 20, color: Couleurs.onErrorContainer),
          const SizedBox(width: Espace.sm),
          Expanded(
            child: Text(message,
                style: const TextStyle(color: Couleurs.onErrorContainer)),
          ),
        ],
      ),
    );
  }
}
