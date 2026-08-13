import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import 'package:metho_services_mobile/noyau/api/erreur_api.dart';
import 'package:metho_services_mobile/noyau/auth/connexion_google.dart';
import 'package:metho_services_mobile/noyau/auth/controleur_session.dart';
import 'package:metho_services_mobile/noyau/config/environnement.dart';
import 'package:metho_services_mobile/noyau/navigation/espace.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/profondeur.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';
import 'package:metho_services_mobile/noyau/widgets/bouton_google.dart';
import 'package:metho_services_mobile/noyau/widgets/surfaces.dart';

/// Écran de connexion, commun aux deux applications.
///
/// ═════════════════════════════════════════════════════════════════════════
///  UN SEUL ÉCRAN, DEUX IDENTITÉS
///
///  Il ne connaît aucun routeur : tout ce qui varie d'une application à
///  l'autre — dégradé, surtitre, accroche, existence d'une inscription — lui
///  arrive par son [EspaceApplication]. Le faire importer les chemins d'un
///  camp le rendrait inutilisable dans l'autre, et c'est précisément l'écran
///  qu'il ne faut pas dupliquer : c'est le seul que **tous** les utilisateurs
///  voient, et une divergence entre les deux copies s'y verrait tout de suite.
///
///  La maquette le construit en deux temps : un en-tête dégradé de 280 px,
///  puis une feuille blanche qui remonte de 40 px par-dessus. Ce recouvrement
///  est ce qui donne la profondeur — sans lui, les deux blocs se touchent et
///  l'écran redevient plat.
/// ═════════════════════════════════════════════════════════════════════════
class EcranConnexion extends ConsumerStatefulWidget {
  const EcranConnexion({super.key, required this.espace});

  final EspaceApplication espace;

  @override
  ConsumerState<EcranConnexion> createState() => _EcranConnexionState();
}

class _EcranConnexionState extends ConsumerState<EcranConnexion> {
  final _formulaire = GlobalKey<FormState>();
  final _email = TextEditingController();
  final _motDePasse = TextEditingController();

  bool _enCours = false;
  bool _enCoursGoogle = false;
  bool _motDePasseMasque = true;

  /// Message global — identifiants refusés, serveur injoignable.
  String? _erreur;

  /// Violations rendues par l'API, champ par champ.
  Map<String, String> _violations = const {};

  @override
  void dispose() {
    _email.dispose();
    _motDePasse.dispose();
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
      await ref.read(sessionProvider.notifier).connecter(
            email: _email.text,
            motDePasse: _motDePasse.text,
          );
      // Pas de navigation ici : le routeur observe la session et redirige.
      // Naviguer en plus produirait deux transitions pour un seul événement.
    } on ErreurApi catch (echec) {
      if (!mounted) return;

      setState(() {
        // Un 401 sur la connexion, c'est un couple e-mail / mot de passe
        // refusé. On ne dit pas lequel des deux est faux : le distinguer
        // permettrait de vérifier si une adresse est inscrite.
        _erreur = echec.estNonAuthentifie
            ? 'Adresse e-mail ou mot de passe incorrect.'
            : echec.message;
        _violations = echec.parChamp;
      });
    } finally {
      if (mounted) setState(() => _enCours = false);
    }
  }

  /// Connexion — ou inscription — par compte Google.
  ///
  /// ─────────────────────────────────────────────────────────────────────
  ///  TROIS ISSUES, ET UNE SEULE EST UNE ERREUR
  ///
  ///   • jeton refusé par la personne (sélecteur fermé) → on ne dit rien,
  ///     renoncer n'est pas un incident ;
  ///   • compte reconnu → la session s'ouvre, le routeur redirige ;
  ///   • compte inconnu → il manque le téléphone et le lieu, on les demande
  ///     sur l'écran suivant en lui passant le jeton.
  /// ─────────────────────────────────────────────────────────────────────
  Future<void> _continuerAvecGoogle() async {
    final completion = widget.espace.completionGoogle;

    if (completion == null) return;

    setState(() {
      _enCoursGoogle = true;
      _erreur = null;
      _violations = const {};
    });

    try {
      final jeton = await ref.read(connexionGoogleProvider).obtenirJeton();

      // Sélecteur de compte fermé : rien à signaler.
      if (jeton == null) return;

      final identite = await ref
          .read(sessionProvider.notifier)
          .connecterAvecGoogle(jetonGoogle: jeton);

      if (identite == null || !mounted) return;

      // Compte inconnu : l'inscription s'achève sur l'écran suivant.
      context.push(
        completion,
        extra: InscriptionGoogleEnAttente(jeton: jeton, identite: identite),
      );
    } on ConnexionGoogleIndisponible catch (echec) {
      if (mounted) setState(() => _erreur = echec.message);
    } on ErreurApi catch (echec) {
      if (mounted) setState(() => _erreur = echec.message);
    } finally {
      if (mounted) setState(() => _enCoursGoogle = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final espace = widget.espace;

    return Scaffold(
      backgroundColor: Couleurs.surface,
      // `resizeToAvoidBottomInset` laissé à sa valeur par défaut : le clavier
      // rétrécit la zone, et la feuille défile. La désactiver ferait passer
      // le bouton sous le clavier sur les petits écrans.
      body: Column(
        children: [
          _EnTete(espace: espace),
          Expanded(
            child: Transform.translate(
              // La feuille chevauche l'en-tête. `Transform` plutôt qu'une
              // marge négative : celle-ci décalerait aussi la zone tactile.
              offset: const Offset(0, -40),
              child: _Feuille(
                child: SingleChildScrollView(
                  padding: const EdgeInsets.fromLTRB(26, 32, 26, 32),
                  child: ConstrainedBox(
                    constraints: const BoxConstraints(maxWidth: 420),
                    child: _formulaireDeConnexion(espace),
                  ),
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }

  Widget _formulaireDeConnexion(EspaceApplication espace) {
    return Form(
      key: _formulaire,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (_erreur != null) ...[
            _Alerte(message: _erreur!),
            const SizedBox(height: Espace.md),
          ],

          TextFormField(
            controller: _email,
            keyboardType: TextInputType.emailAddress,
            textInputAction: TextInputAction.next,
            autocorrect: false,
            autofillHints: const [AutofillHints.email],
            decoration: InputDecoration(
              labelText: 'Adresse e-mail',
              prefixIcon: const Icon(Icons.alternate_email),
              errorText: _violations['email'],
              focusedBorder: _bordureActive(espace.accent),
            ),
            validator: (valeur) {
              final saisie = valeur?.trim() ?? '';

              if (saisie.isEmpty) return 'Votre adresse est requise.';
              if (!saisie.contains('@')) return 'Adresse invalide.';

              return null;
            },
          ),
          const SizedBox(height: 14),

          TextFormField(
            controller: _motDePasse,
            obscureText: _motDePasseMasque,
            textInputAction: TextInputAction.done,
            autofillHints: const [AutofillHints.password],
            onFieldSubmitted: (_) => _soumettre(),
            decoration: InputDecoration(
              labelText: 'Mot de passe',
              prefixIcon: const Icon(Icons.lock_outline),
              errorText: _violations['motDePasse'],
              focusedBorder: _bordureActive(espace.accent),
              suffixIcon: IconButton(
                icon: Icon(_motDePasseMasque
                    ? Icons.visibility_outlined
                    : Icons.visibility_off_outlined),
                tooltip: _motDePasseMasque ? 'Afficher' : 'Masquer',
                onPressed: () =>
                    setState(() => _motDePasseMasque = !_motDePasseMasque),
              ),
            ),
            validator: (valeur) => (valeur ?? '').isEmpty
                ? 'Votre mot de passe est requis.'
                : null,
          ),
          const SizedBox(height: Espace.lg),

          BoutonDegrade(
            libelle: 'SE CONNECTER',
            degrade: espace.degrade,
            enChargement: _enCours,
            surPression: _enCoursGoogle ? null : _soumettre,
          ),

          // Le raccourci vient après le formulaire, et non avant : sur cet
          // écran, la majorité des visiteurs revient — ils ont un mot de
          // passe et le champ est déjà sous leurs yeux. Sur l'inscription,
          // où tout est à saisir, l'ordre est inversé.
          if (espace.completionGoogle != null &&
              ref.read(connexionGoogleProvider).estDisponible) ...[
            const SizedBox(height: Espace.md),
            const _Separateur(),
            const SizedBox(height: Espace.md),
            BoutonGoogle(
              libelle: 'Continuer avec Google',
              enChargement: _enCoursGoogle,
              surPression: _enCours ? null : _continuerAvecGoogle,
            ),
          ],
          const SizedBox(height: Espace.md),

          // Pas d'inscription côté collecteur : une fiche agent est créée par
          // l'administration. La mention prend alors la place du bouton, pour
          // que l'absence de celui-ci ne passe pas pour un oubli.
          if (espace.inscription case final chemin?)
            TextButton(
              onPressed: _enCours ? null : () => context.push(chemin),
              style: TextButton.styleFrom(foregroundColor: espace.accent),
              child: const Text('Créer un compte client'),
            )
          else if (espace.mention case final mention?)
            Text(
              mention,
              textAlign: TextAlign.center,
              style: Theme.of(context).textTheme.labelSmall?.copyWith(
                    color: Couleurs.outline,
                    height: 1.5,
                  ),
            ),

          // Uniquement en développement. L'adresse du serveur et le fait
          // qu'elle soit en clair intéressent celui qui compile ; l'affichage
          // sur un APK distribué inquiéterait l'utilisateur sans lui donner
          // le moindre moyen d'agir. Le passage en HTTPS se règle côté
          // serveur — voir docs/deploiement.md.
          if (kDebugMode && Environnement.estEnClair) ...[
            const SizedBox(height: Espace.lg),
            _MentionDeveloppement(url: Environnement.urlApi),
          ],
        ],
      ),
    );
  }

  /// Le champ actif se cerne de la couleur de l'espace — vert chez le client,
  /// ardoise chez le collecteur. Le thème ne peut pas le savoir : il est
  /// unique pour les deux applications.
  OutlineInputBorder _bordureActive(Color couleur) => OutlineInputBorder(
        borderRadius: BorderRadius.circular(Rayons.controle),
        borderSide: BorderSide(color: couleur, width: 2),
      );
}

/// Le « ou » entre les deux façons d'entrer.
class _Separateur extends StatelessWidget {
  const _Separateur();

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

/// L'en-tête dégradé : surtitre en lettres capitales, puis le grand titre.
class _EnTete extends StatelessWidget {
  const _EnTete({required this.espace});

  final EspaceApplication espace;

  @override
  Widget build(BuildContext context) {
    return EnTeteDegrade(
      hauteur: 280,
      degrade: espace.degrade,
      lueur: espace.lueur,
      remplissage: const EdgeInsets.fromLTRB(28, 0, 28, 40),
      enfant: SafeArea(
        bottom: false,
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              espace.intitule.toUpperCase(),
              style: TextStyle(
                fontSize: 11,
                fontWeight: FontWeight.w700,
                letterSpacing: 0.1 * 11,
                color: espace.lueur,
              ),
            ),
            const SizedBox(height: Espace.sm),
            Text(
              espace.accroche,
              style: const TextStyle(
                fontSize: 27,
                fontWeight: FontWeight.w800,
                height: 1.15,
                color: Couleurs.onPrimary,
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// La feuille blanche à coins supérieurs arrondis.
class _Feuille extends StatelessWidget {
  const _Feuille({required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context) {
    return Container(
      decoration: const BoxDecoration(
        color: Couleurs.surfaceContainerLowest,
        borderRadius: BorderRadius.vertical(
          top: Radius.circular(Rayons.feuille),
        ),
        boxShadow: Ombres.feuille,
      ),
      child: child,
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

/// Rappel visible que l'application parle à un serveur de développement,
/// en clair. Mieux vaut l'afficher que laisser croire à une configuration
/// de production.
class _MentionDeveloppement extends StatelessWidget {
  const _MentionDeveloppement({required this.url});

  final String url;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(Espace.sm + 2),
      decoration: BoxDecoration(
        color: Couleurs.surfaceContainerHigh,
        borderRadius: BorderRadius.circular(Rayons.controle),
      ),
      child: Row(
        children: [
          const Icon(Icons.wifi_tethering,
              size: 16, color: Couleurs.onSurfaceVariant),
          const SizedBox(width: Espace.sm),
          Expanded(
            child: Text(
              'Serveur de développement (HTTP) : $url',
              style: Theme.of(context).textTheme.labelSmall,
            ),
          ),
        ],
      ),
    );
  }
}
