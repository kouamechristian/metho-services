import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import 'package:metho_services_mobile/noyau/api/erreur_api.dart';
import 'package:metho_services_mobile/noyau/auth/controleur_session.dart';
import 'package:metho_services_mobile/client/depots/depot_catalogue.dart';
import 'package:metho_services_mobile/client/depots/depot_demandes.dart';
import 'package:metho_services_mobile/client/depots/depot_dossiers.dart';
import 'package:metho_services_mobile/client/modeles/dossier.dart';
import 'package:metho_services_mobile/client/modeles/formule.dart';
import 'package:metho_services_mobile/client/navigation/routeur.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/formats.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';
import 'package:metho_services_mobile/noyau/widgets/etat_asynchrone.dart';
import 'package:metho_services_mobile/client/widgets/recapitulatif.dart';
import 'package:metho_services_mobile/client/widgets/selecteur_formule.dart';

/// Commande de courses : saisie, récapitulatif, confirmation.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI TROIS ÉTAPES DANS UN SEUL ÉCRAN
///
///  Trois routes distinctes obligeraient à faire voyager le brouillon par le
///  routeur, et un retour arrière le perdrait. Ici l'état vit dans le widget :
///  revenir du récapitulatif retrouve la saisie intacte, ce qui est
///  précisément l'intérêt d'un récapitulatif.
/// ─────────────────────────────────────────────────────────────────────────
enum _Etape { saisie, recapitulatif, deposee }

class EcranCommandeMarche extends ConsumerStatefulWidget {
  const EcranCommandeMarche({super.key});

  @override
  ConsumerState<EcranCommandeMarche> createState() => _EcranCommandeMarcheState();
}

class _EcranCommandeMarcheState extends ConsumerState<EcranCommandeMarche> {
  static const _couleur = Couleurs.poleMarche;

  final _formulaire = GlobalKey<FormState>();
  final _listeCourses = TextEditingController();
  final _budget = TextEditingController();
  final _lieu = TextEditingController();
  final _telephone = TextEditingController();

  _Etape _etape = _Etape.saisie;
  Formule? _formule;
  bool _enCours = false;
  String? _erreur;
  Map<String, String> _violations = const {};
  Dossier? _deposee;

  /// Garde-fou de saisie : au-delà, c'est presque sûrement une faute de frappe
  /// — un zéro de trop sur un budget de courses.
  static const _budgetMaximal = 5000000;

  bool _prerempli = false;

  @override
  void dispose() {
    _listeCourses.dispose();
    _budget.dispose();
    _lieu.dispose();
    _telephone.dispose();
    super.dispose();
  }

  /// Pré-remplit lieu et téléphone depuis la fiche client.
  ///
  /// Ces deux champs ne changent presque jamais d'une commande à l'autre. Les
  /// redemander à chaque fois, sur un clavier de téléphone, c'est trois
  /// occasions de se tromper pour aucune information nouvelle.
  void _preremplir() {
    if (_prerempli) return;

    final client = ref.read(profilProvider)?.client;

    if (client != null) {
      _lieu.text = client.lieuHabitation ?? '';
      _telephone.text = client.telephone ?? '';
    }

    _prerempli = true;
  }

  int get _budgetSaisi => int.tryParse(_budget.text.replaceAll(RegExp(r'\D'), '')) ?? 0;

  void _versLeRecapitulatif() {
    if (!_formulaire.currentState!.validate()) return;
    if (_formule == null) return;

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
      final dossier = await ref.read(depotDemandesProvider).deposerUneCommande(
            listeCourses: _listeCourses.text,
            budgetConfie: _budgetSaisi,
            lieuLivraison: _lieu.text,
            telephone: _telephone.text,
            formuleId: _formule!.id,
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

        // Une donnée refusée se corrige dans le formulaire, pas ici : on y
        // ramène plutôt que d'afficher une erreur sur un écran sans champs.
        if (echec.estInvalide) _etape = _Etape.saisie;
      });
    } finally {
      if (mounted) setState(() => _enCours = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final formules = ref.watch(formulesProvider('marche'));

    return Scaffold(
      appBar: AppBar(
        backgroundColor: _couleur,
        title: const Text('Commander mes courses'),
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
            titre: 'Votre commande est enregistrée',
            reference: 'Commande n° ${_deposee?.id}',
            message: 'Un collecteur vous appellera au ${_telephone.text} '
                'pour confirmer la liste et convenir du passage.',
            couleur: _couleur,
            rappel: 'Le budget confié reste votre argent : il est dépensé sur '
                'justificatifs, et le reliquat vous est rendu à la livraison.',
            onTerminer: () => context.go(Chemins.mesDossiers),
          ),
        _Etape.recapitulatif => Recapitulatif(
            titre: 'Récapitulatif',
            couleur: _couleur,
            libelleValidation: 'Envoyer ma commande',
            enCours: _enCours,
            erreur: _erreur,
            onValider: _envoyer,
            onModifier: () => setState(() => _etape = _Etape.saisie),
            avertissement:
                'Le budget confié n\'est pas notre revenu : il est dépensé sur '
                'justificatifs et le reliquat vous est rendu. Seuls les frais '
                'de service nous rémunèrent.',
            lignes: [
              LigneRecap('Liste de courses', _listeCourses.text.trim()),
              LigneRecap('Budget confié', Formats.montant(_budgetSaisi),
                  enEvidence: true),
              LigneRecap('Frais de service',
                  Formats.montant(_formule?.estimationPour())),
              LigneRecap('Formule', _formule?.libelle ?? '—'),
              LigneRecap('Livraison', _lieu.text.trim()),
              LigneRecap('Téléphone', _telephone.text.trim()),
            ],
          ),
        _Etape.saisie => EtatAsynchrone(
            valeur: formules,
            reessayer: () => ref.invalidate(formulesProvider('marche')),
            messageVide: 'Aucune formule n\'est publiée pour le pôle Marché.\n'
                'Contactez l\'agence pour passer commande.',
            donnees: (liste) {
              _preremplir();
              _formule ??= liste.isNotEmpty ? liste.first : null;

              return _saisie(liste);
            },
          ),
      },
    );
  }

  Widget _saisie(List<Formule> formules) {
    return Form(
      key: _formulaire,
      child: ListView(
        padding: const EdgeInsets.all(Espace.bord),
        children: [
          Text(
            'Dictez votre liste et fixez un budget. Un collecteur achète au '
            'marché, rapporte les justificatifs et vous rend la monnaie.',
            style: Theme.of(context)
                .textTheme
                .bodyMedium
                ?.copyWith(color: Couleurs.onSurfaceVariant),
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

          TextFormField(
            controller: _listeCourses,
            minLines: 5,
            maxLines: 10,
            maxLength: 5000,
            textCapitalization: TextCapitalization.sentences,
            decoration: InputDecoration(
              labelText: 'Liste de courses',
              alignLabelWithHint: true,
              hintText: 'Riz 25 kg\nHuile 5 L\nTomates fraîches 2 kg',
              errorText: _violations['listeCourses'],
            ),
            validator: (valeur) {
              final saisie = (valeur ?? '').trim();

              if (saisie.isEmpty) return 'Indiquez ce que vous voulez acheter.';
              if (saisie.length < 10) {
                return 'Détaillez un peu : le collecteur doit pouvoir acheter.';
              }

              return null;
            },
          ),
          const SizedBox(height: Espace.md),

          TextFormField(
            controller: _budget,
            keyboardType: TextInputType.number,
            inputFormatters: [FilteringTextInputFormatter.digitsOnly],
            decoration: InputDecoration(
              labelText: 'Budget confié',
              suffixText: 'FCFA',
              helperText: 'La somme que vous remettez pour les achats.',
              prefixIcon: const Icon(Icons.account_balance_wallet_outlined),
              errorText: _violations['budgetConfie'],
            ),
            onChanged: (_) => setState(() {}),
            validator: (_) {
              final montant = _budgetSaisi;

              if (montant <= 0) return 'Indiquez le budget confié.';
              if (montant > _budgetMaximal) {
                return 'Montant inhabituel. Vérifiez le nombre de zéros.';
              }

              return null;
            },
          ),
          const SizedBox(height: Espace.md),

          TextFormField(
            controller: _lieu,
            textCapitalization: TextCapitalization.words,
            decoration: InputDecoration(
              labelText: 'Lieu de livraison',
              prefixIcon: const Icon(Icons.place_outlined),
              errorText: _violations['lieuLivraison'],
            ),
            validator: (valeur) => (valeur ?? '').trim().isEmpty
                ? 'Où le collecteur doit-il livrer ?'
                : null,
          ),
          const SizedBox(height: Espace.md),

          TextFormField(
            controller: _telephone,
            keyboardType: TextInputType.phone,
            decoration: InputDecoration(
              labelText: 'Téléphone',
              helperText: 'Le collecteur vous appellera à ce numéro.',
              prefixIcon: const Icon(Icons.call_outlined),
              errorText: _violations['telephone'],
            ),
            validator: (valeur) =>
                (valeur ?? '').replaceAll(RegExp(r'\D'), '').length < 8
                    ? 'Numéro trop court.'
                    : null,
          ),
          const SizedBox(height: Espace.lg),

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
            child: const Text('VÉRIFIER MA COMMANDE'),
          ),
          const SizedBox(height: Espace.lg),
        ],
      ),
    );
  }
}
