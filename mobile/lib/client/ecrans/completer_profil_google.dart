import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'package:metho_services_mobile/noyau/api/erreur_api.dart';
import 'package:metho_services_mobile/noyau/auth/connexion_google.dart';
import 'package:metho_services_mobile/noyau/auth/controleur_session.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/profondeur.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';
import 'package:metho_services_mobile/noyau/widgets/bouton_google.dart';
import 'package:metho_services_mobile/noyau/widgets/surfaces.dart';

/// Les deux renseignements que Google ne transmet pas.
///
/// ═════════════════════════════════════════════════════════════════════════
///  POURQUOI CET ÉCRAN EXISTE
///
///  Google atteste d'une adresse et d'un état civil. Il n'atteste ni du
///  numéro de téléphone, ni du lieu de livraison — que la fiche client exige
///  tous les deux, parce que c'est par eux que passe une livraison.
///
///  Trois issues étaient possibles : inventer ces valeurs, créer un compte
///  sans fiche, ou les demander. Les deux premières se paient plus tard — une
///  fiche inutilisable, ou un compte qui ouvre un espace où il ne peut rien
///  commander. La troisième coûte deux champs, une fois.
/// ═════════════════════════════════════════════════════════════════════════
///
/// L'identité est **affichée et non modifiable** : ce n'est pas une commodité
/// de mise en page, c'est ce qui interdit de s'inscrire sous l'adresse
/// d'autrui. Le serveur la relit du jeton signé et ignore ce que le corps de
/// la requête pourrait en dire — l'écran suit la même règle.
class EcranCompleterProfilGoogle extends ConsumerStatefulWidget {
  const EcranCompleterProfilGoogle({super.key, required this.enAttente});

  final InscriptionGoogleEnAttente enAttente;

  @override
  ConsumerState<EcranCompleterProfilGoogle> createState() =>
      _EcranCompleterProfilGoogleState();
}

class _EcranCompleterProfilGoogleState
    extends ConsumerState<EcranCompleterProfilGoogle> {
  final _formulaire = GlobalKey<FormState>();
  final _telephone = TextEditingController();
  final _lieuHabitation = TextEditingController();
  final _nomClient = TextEditingController();

  bool _enCours = false;
  String? _erreur;
  Map<String, String> _violations = const {};

  @override
  void dispose() {
    _telephone.dispose();
    _lieuHabitation.dispose();
    _nomClient.dispose();
    super.dispose();
  }

  Future<void> _soumettre() async {
    if (!_formulaire.currentState!.validate()) return;

    setState(() {
      _enCours = true;
      _erreur = null;
      _violations = const {};
    });

    try {
      final reste = await ref.read(sessionProvider.notifier).connecterAvecGoogle(
            jetonGoogle: widget.enAttente.jeton,
            telephone: _telephone.text,
            lieuHabitation: _lieuHabitation.text,
            nomClient: _nomClient.text,
          );

      if (!mounted) return;

      if (reste != null) {
        // Le serveur redemande le complément alors qu'on vient de l'envoyer :
        // c'est qu'il l'a refusé sans le dire. Ne pas boucler en silence.
        setState(() => _erreur =
            'Vos renseignements n\'ont pas été acceptés. Vérifiez-les et réessayez.');

        return;
      }
      // Pas de navigation ici : le routeur observe la session et redirige.
    } on ErreurApi catch (echec) {
      if (!mounted) return;

      setState(() {
        // 409 : l'adresse — ou le compte Google — a été prise entre-temps.
        _erreur = echec.estConflit
            ? 'Un compte existe déjà pour cette adresse. Connectez-vous.'
            : echec.message;
        _violations = echec.parChamp;
      });
    } finally {
      if (mounted) setState(() => _enCours = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Finaliser mon compte')),
      body: SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.fromLTRB(26, 24, 26, 32),
          child: Center(
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 420),
              child: Form(
                key: _formulaire,
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    _CarteIdentite(identite: widget.enAttente.identite),
                    const SizedBox(height: Espace.lg),

                    Text(
                      'Il nous manque deux renseignements que Google ne transmet '
                      'pas : de quoi vous joindre, et où vous livrer.',
                      style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                            color: Couleurs.onSurfaceVariant,
                            height: 1.5,
                          ),
                    ),
                    const SizedBox(height: Espace.lg),

                    if (_erreur != null) ...[
                      _Alerte(message: _erreur!),
                      const SizedBox(height: Espace.md),
                    ],

                    TextFormField(
                      controller: _telephone,
                      keyboardType: TextInputType.phone,
                      textInputAction: TextInputAction.next,
                      autofocus: true,
                      autofillHints: const [AutofillHints.telephoneNumber],
                      decoration: InputDecoration(
                        labelText: 'Téléphone',
                        hintText: '+225 07 00 00 00 00',
                        prefixIcon: const Icon(Icons.call_outlined),
                        errorText: _violations['telephone'],
                        helperText: 'Le numéro sur lequel nous vous joignons.',
                      ),
                      validator: (valeur) => (valeur ?? '').trim().isEmpty
                          ? 'Votre numéro est requis.'
                          : null,
                    ),
                    const SizedBox(height: 14),

                    TextFormField(
                      controller: _lieuHabitation,
                      textInputAction: TextInputAction.next,
                      decoration: InputDecoration(
                        labelText: 'Lieu d\'habitation',
                        hintText: 'Ex. : Cocody Angré, Abidjan',
                        prefixIcon: const Icon(Icons.home_outlined),
                        errorText: _violations['lieuHabitation'],
                        helperText: 'Adresse de livraison par défaut.',
                      ),
                      validator: (valeur) => (valeur ?? '').trim().isEmpty
                          ? 'Votre lieu d\'habitation est requis.'
                          : null,
                    ),
                    const SizedBox(height: 14),

                    TextFormField(
                      controller: _nomClient,
                      textInputAction: TextInputAction.done,
                      onFieldSubmitted: (_) => _soumettre(),
                      decoration: InputDecoration(
                        labelText: 'Raison sociale (facultatif)',
                        prefixIcon: const Icon(Icons.business_outlined),
                        errorText: _violations['nomClient'],
                        helperText: 'Si vous commandez au nom d\'une entreprise.',
                      ),
                    ),
                    const SizedBox(height: Espace.lg),

                    BoutonDegrade(
                      libelle: 'CRÉER MON COMPTE',
                      degrade: Degrades.primaire,
                      enChargement: _enCours,
                      surPression: _soumettre,
                    ),
                  ],
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// Ce que Google atteste — affiché, jamais modifiable.
class _CarteIdentite extends StatelessWidget {
  const _CarteIdentite({required this.identite});

  final IdentiteGoogle identite;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(Espace.md),
      decoration: BoxDecoration(
        color: Couleurs.surfaceContainerLow,
        borderRadius: BorderRadius.circular(Rayons.controle),
        border: Border.all(color: Couleurs.outlineVariant),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const LogoGoogle(taille: 22),
          const SizedBox(width: Espace.md),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  identite.nomComplet,
                  style: const TextStyle(fontWeight: FontWeight.w700),
                ),
                Text(
                  identite.email,
                  overflow: TextOverflow.ellipsis,
                  style: Theme.of(context).textTheme.bodySmall?.copyWith(
                        color: Couleurs.onSurfaceVariant,
                      ),
                ),
                const SizedBox(height: Espace.sm),
                Text(
                  'Ces informations viennent de votre compte Google et ne '
                  'peuvent pas être modifiées ici.',
                  style: Theme.of(context).textTheme.labelSmall?.copyWith(
                        color: Couleurs.outline,
                        height: 1.4,
                      ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _Alerte extends StatelessWidget {
  const _Alerte({required this.message});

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
            child: Text(
              message,
              style: Theme.of(context)
                  .textTheme
                  .bodyMedium
                  ?.copyWith(color: Couleurs.onErrorContainer),
            ),
          ),
        ],
      ),
    );
  }
}
