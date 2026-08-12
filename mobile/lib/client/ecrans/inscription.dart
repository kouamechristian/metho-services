import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import 'package:metho_services_mobile/client/navigation/routeur.dart';
import 'package:metho_services_mobile/noyau/api/erreur_api.dart';
import 'package:metho_services_mobile/noyau/auth/connexion_google.dart';
import 'package:metho_services_mobile/noyau/auth/controleur_session.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';
import 'package:metho_services_mobile/noyau/widgets/bouton_google.dart';

/// Création d'un compte client.
///
/// L'inscription n'accorde que `ROLE_CLIENT` : les comptes du personnel se
/// créent depuis le back office, et de là seulement (voir docs/api.md). Rien
/// dans cet écran ne peut donc ouvrir un espace agent.
class EcranInscription extends ConsumerStatefulWidget {
  const EcranInscription({super.key});

  @override
  ConsumerState<EcranInscription> createState() => _EcranInscriptionState();
}

class _EcranInscriptionState extends ConsumerState<EcranInscription> {
  final _formulaire = GlobalKey<FormState>();
  final _champs = <String, TextEditingController>{
    'prenom': TextEditingController(),
    'nom': TextEditingController(),
    'email': TextEditingController(),
    'telephone': TextEditingController(),
    'lieuHabitation': TextEditingController(),
    'motDePasse': TextEditingController(),
  };

  bool _enCours = false;
  bool _enCoursGoogle = false;
  bool _masque = true;
  String? _erreur;
  Map<String, String> _violations = const {};

  /// Le raccourci Google est-il utilisable sur cette compilation ?
  bool get _googleEstProposable =>
      ref.read(connexionGoogleProvider).estDisponible;

  /// Longueur imposée par l'API. La rappeler ici évite un aller-retour pour
  /// se faire refuser sur un critère connu d'avance.
  static const _longueurMinimale = 10;

  @override
  void dispose() {
    for (final champ in _champs.values) {
      champ.dispose();
    }
    super.dispose();
  }

  String _valeur(String cle) => _champs[cle]!.text;

  Future<void> _soumettre() async {
    if (!_formulaire.currentState!.validate()) return;

    setState(() {
      _enCours = true;
      _erreur = null;
      _violations = const {};
    });

    try {
      await ref.read(sessionProvider.notifier).inscrire(
            email: _valeur('email'),
            motDePasse: _valeur('motDePasse'),
            nom: _valeur('nom'),
            prenom: _valeur('prenom'),
            telephone: _valeur('telephone'),
            lieuHabitation: _valeur('lieuHabitation'),
          );
    } on ErreurApi catch (echec) {
      if (!mounted) return;

      setState(() {
        // 409 : l'adresse est déjà inscrite. Le dire clairement vaut mieux
        // qu'un « données refusées » qui laisse chercher.
        _erreur = echec.estConflit
            ? 'Un compte existe déjà avec cette adresse e-mail.'
            : echec.message;
        _violations = echec.parChamp;
      });
    } finally {
      if (mounted) setState(() => _enCours = false);
    }
  }

  /// Inscription par compte Google.
  ///
  /// Deux issues seulement ici : soit le compte Google est déjà rattaché à un
  /// compte Metho Services — c'est alors une connexion, et le routeur
  /// redirige —, soit il reste à recueillir le téléphone et le lieu, sur
  /// l'écran suivant.
  Future<void> _sInscrireAvecGoogle() async {
    setState(() {
      _enCoursGoogle = true;
      _erreur = null;
      _violations = const {};
    });

    try {
      final jeton = await ref.read(connexionGoogleProvider).obtenirJeton();

      // Sélecteur de compte fermé : renoncer n'est pas une erreur.
      if (jeton == null) return;

      final identite = await ref
          .read(sessionProvider.notifier)
          .connecterAvecGoogle(jetonGoogle: jeton);

      if (identite == null || !mounted) return;

      context.push(
        Chemins.completionGoogle,
        extra: InscriptionGoogleEnAttente(jeton: jeton, identite: identite),
      );
    } on ConnexionGoogleIndisponible catch (echec) {
      if (mounted) setState(() => _erreur = echec.message);
    } on ErreurApi catch (echec) {
      if (mounted) {
        setState(() => _erreur = echec.estConflit
            ? 'Un compte existe déjà pour cette adresse. Connectez-vous.'
            : echec.message);
      }
    } finally {
      if (mounted) setState(() => _enCoursGoogle = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Créer un compte')),
      body: SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(Espace.bord),
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 420),
            child: Form(
              key: _formulaire,
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Text(
                    'Un compte vous permet de suivre vos commandes, vos devis '
                    'et vos réservations. Vous pouvez commander sans, mais vous '
                    'ne verrez pas leur avancement.',
                    style: Theme.of(context)
                        .textTheme
                        .bodyMedium
                        ?.copyWith(color: Couleurs.onSurfaceVariant),
                  ),
                  const SizedBox(height: Espace.lg),

                  // Deux champs au lieu de six : le raccourci passe devant le
                  // formulaire, à l'inverse de l'écran de connexion où le
                  // visiteur revient et a son mot de passe sous les yeux.
                  if (_googleEstProposable) ...[
                    BoutonGoogle(
                      libelle: 'S\'inscrire avec Google',
                      enChargement: _enCoursGoogle,
                      surPression: _enCours ? null : _sInscrireAvecGoogle,
                    ),
                    const SizedBox(height: Espace.md),
                    const _SeparateurOu(),
                    const SizedBox(height: Espace.md),
                  ],

                  if (_erreur != null) ...[
                    Container(
                      padding: const EdgeInsets.all(Espace.md),
                      decoration: BoxDecoration(
                        color: Couleurs.errorContainer,
                        borderRadius: BorderRadius.circular(4),
                      ),
                      child: Text(
                        _erreur!,
                        style: const TextStyle(color: Couleurs.onErrorContainer),
                      ),
                    ),
                    const SizedBox(height: Espace.md),
                  ],

                  _champ('prenom', 'Prénom', Icons.badge_outlined),
                  _champ('nom', 'Nom', Icons.badge_outlined),
                  _champ(
                    'email',
                    'Adresse e-mail',
                    Icons.alternate_email,
                    clavier: TextInputType.emailAddress,
                    validation: (saisie) =>
                        saisie.contains('@') ? null : 'Adresse invalide.',
                  ),
                  _champ(
                    'telephone',
                    'Téléphone',
                    Icons.call_outlined,
                    clavier: TextInputType.phone,
                    validation: (saisie) => saisie.replaceAll(RegExp(r'\D'), '').length < 8
                        ? 'Numéro trop court.'
                        : null,
                  ),
                  _champ(
                    'lieuHabitation',
                    'Quartier / lieu de livraison',
                    Icons.place_outlined,
                  ),
                  _champ(
                    'motDePasse',
                    'Mot de passe',
                    Icons.lock_outline,
                    masque: true,
                    aide: 'Au moins $_longueurMinimale caractères.',
                    validation: (saisie) => saisie.length < _longueurMinimale
                        ? '$_longueurMinimale caractères minimum.'
                        : null,
                  ),

                  const SizedBox(height: Espace.lg),
                  FilledButton(
                    onPressed: _enCours ? null : _soumettre,
                    child: _enCours
                        ? const SizedBox(
                            height: 20,
                            width: 20,
                            child: CircularProgressIndicator(
                                strokeWidth: 2, color: Couleurs.onPrimary),
                          )
                        : const Text('CRÉER MON COMPTE'),
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }

  Widget _champ(
    String cle,
    String libelle,
    IconData icone, {
    TextInputType? clavier,
    bool masque = false,
    String? aide,
    String? Function(String saisie)? validation,
  }) {
    return Padding(
      padding: const EdgeInsets.only(bottom: Espace.md),
      child: TextFormField(
        controller: _champs[cle],
        keyboardType: clavier,
        obscureText: masque && _masque,
        autocorrect: false,
        textInputAction:
            cle == 'motDePasse' ? TextInputAction.done : TextInputAction.next,
        decoration: InputDecoration(
          labelText: libelle,
          helperText: aide,
          prefixIcon: Icon(icone),
          // La violation renvoyée par le serveur prime sur la nôtre : c'est
          // lui qui fait autorité, et son message est plus précis.
          errorText: _violations[cle],
          suffixIcon: masque
              ? IconButton(
                  icon: Icon(_masque
                      ? Icons.visibility_outlined
                      : Icons.visibility_off_outlined),
                  onPressed: () => setState(() => _masque = !_masque),
                )
              : null,
        ),
        validator: (valeur) {
          final saisie = (valeur ?? '').trim();

          if (saisie.isEmpty) return 'Ce champ est requis.';

          return validation?.call(masque ? (valeur ?? '') : saisie);
        },
      ),
    );
  }
}

/// Le « ou » entre le raccourci Google et le formulaire.
class _SeparateurOu extends StatelessWidget {
  const _SeparateurOu();

  @override
  Widget build(BuildContext context) {
    return ExcludeSemantics(
      child: Row(
        children: [
          const Expanded(child: Divider(color: Couleurs.outlineVariant)),
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: Espace.md),
            child: Text(
              'OU',
              style: Theme.of(context).textTheme.labelSmall?.copyWith(
                    color: Couleurs.outline,
                    fontWeight: FontWeight.w700,
                    letterSpacing: 1,
                  ),
            ),
          ),
          const Expanded(child: Divider(color: Couleurs.outlineVariant)),
        ],
      ),
    );
  }
}
