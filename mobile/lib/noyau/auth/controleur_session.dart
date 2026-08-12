import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'package:metho_services_mobile/noyau/api/client_api.dart';
import 'package:metho_services_mobile/noyau/api/erreur_api.dart';
import 'package:metho_services_mobile/noyau/modeles/profil.dart';
import 'package:metho_services_mobile/noyau/auth/connexion_google.dart';
import 'package:metho_services_mobile/noyau/auth/depot_authentification.dart';
import 'package:metho_services_mobile/noyau/auth/magasin_jetons.dart';

/// Où en est la session.
///
/// Trois états et pas deux : « on ne sait pas encore » n'est pas « déconnecté ».
/// Les confondre ferait clignoter l'écran de connexion à chaque lancement,
/// le temps de lire le coffre — ce qui donne l'impression d'être déconnecté
/// alors qu'on ne l'est pas.
enum EtatSession { indetermine, connecte, deconnecte }

@immutable
class Session {
  const Session({required this.etat, this.profil});

  const Session.indeterminee() : this(etat: EtatSession.indetermine);
  const Session.deconnectee() : this(etat: EtatSession.deconnecte);

  final EtatSession etat;
  final Profil? profil;

  bool get estConnecte => etat == EtatSession.connecte && profil != null;
  bool get estIndeterminee => etat == EtatSession.indetermine;
}

/// Pilote la session : restauration au lancement, connexion, déconnexion.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI RIVERPOD PLUTÔT QUE PROVIDER
///
///  Trois raisons, dans l'ordre où elles se font sentir :
///
///  1. **L'intercepteur HTTP n'a pas de `BuildContext`.** Avec `provider`, y
///     accéder demande soit un `GlobalKey`, soit de faire remonter le contexte
///     jusqu'à la couche réseau. Riverpod se lit depuis n'importe où.
///  2. **Les dépendances sont vérifiées à la compilation.** Un provider
///     manquant est une erreur de type, pas un `ProviderNotFoundException` au
///     premier lancement sur le téléphone du client.
///  3. **`AsyncValue` porte les trois états** — chargement, données, erreur —
///     sans qu'on réinvente un `bool enChargement` par écran.
/// ─────────────────────────────────────────────────────────────────────────
class ControleurSession extends StateNotifier<Session> {
  ControleurSession(this._ref) : super(const Session.indeterminee()) {
    // Le renouvellement de jeton peut échouer à tout moment, loin de tout
    // écran. L'intercepteur lève alors ce drapeau, et c'est ici qu'on en tire
    // la conséquence.
    _ref.read(sessionPerdueProvider).addListener(_surSessionPerdue);
    restaurer();
  }

  final Ref _ref;

  MagasinJetons get _magasin => _ref.read(magasinJetonsProvider);
  DepotAuthentification get _depot => _ref.read(depotAuthentificationProvider);

  /// Reprend la session du lancement précédent, s'il en reste une.
  ///
  /// Le profil est **redemandé au serveur** plutôt que relu d'un cache : entre
  /// deux lancements, un compte a pu être désactivé ou une habilitation
  /// retirée. Repartir du cache ouvrirait des écrans que le serveur refusera.
  Future<void> restaurer() async {
    final jetons = await _magasin.lire();

    if (jetons == null) {
      state = const Session.deconnectee();

      return;
    }

    try {
      state = Session(etat: EtatSession.connecte, profil: await _depot.profil());
    } on ErreurApi catch (echec) {
      // Une coupure réseau n'est pas une déconnexion : les jetons restent
      // valables, et l'utilisateur retrouvera sa session en retrouvant du
      // réseau. Les effacer le punirait d'être passé sous un tunnel.
      if (echec.estReseau) {
        state = const Session.deconnectee();

        return;
      }

      await _magasin.effacer();
      state = const Session.deconnectee();
    }
  }

  /// Connexion. Lève [ErreurApi] — l'écran affiche, le contrôleur n'avale pas.
  Future<void> connecter({
    required String email,
    required String motDePasse,
  }) async {
    final jetons = await _depot.connecter(email: email, motDePasse: motDePasse);
    await _magasin.ecrire(jetons);

    state = Session(etat: EtatSession.connecte, profil: await _depot.profil());
  }

  Future<void> inscrire({
    required String email,
    required String motDePasse,
    required String nom,
    required String prenom,
    required String telephone,
    required String lieuHabitation,
  }) async {
    final jetons = await _depot.inscrire(
      email: email,
      motDePasse: motDePasse,
      nom: nom,
      prenom: prenom,
      telephone: telephone,
      lieuHabitation: lieuHabitation,
    );
    await _magasin.ecrire(jetons);

    state = Session(etat: EtatSession.connecte, profil: await _depot.profil());
  }

  /// Connexion — ou inscription — par compte Google.
  ///
  /// Rend `null` quand la session est ouverte : il n'y a plus rien à faire, le
  /// routeur observe la session et redirige.
  ///
  /// Rend l'identité attestée par Google quand le compte n'existe pas encore :
  /// il manque alors le téléphone et le lieu de livraison, que Google ne
  /// transmet pas. L'écran appelant les demande et rappelle cette méthode avec
  /// le **même** jeton, complété.
  ///
  /// Lève [ErreurApi] comme les autres : l'écran affiche, le contrôleur
  /// n'avale pas.
  Future<IdentiteGoogle?> connecterAvecGoogle({
    required String jetonGoogle,
    String? telephone,
    String? lieuHabitation,
    String? nomClient,
  }) async {
    final resultat = await _depot.presenterLeJetonGoogle(
      jetonGoogle: jetonGoogle,
      telephone: telephone,
      lieuHabitation: lieuHabitation,
      nomClient: nomClient,
    );

    switch (resultat) {
      case ProfilGoogleACompleter(:final identite):
        return identite;

      case SessionGoogleOuverte(:final jetons):
        await _magasin.ecrire(jetons);
        state = Session(etat: EtatSession.connecte, profil: await _depot.profil());

        return null;
    }
  }

  /// Déconnexion.
  ///
  /// Efface les jetons de l'appareil. Le jeton de renouvellement reste en base
  /// côté serveur jusqu'à sa purge (`gesdinet:jwt:clear`) — il ne sert plus à
  /// personne, puisque plus personne ne l'a.
  ///
  /// La session Google locale est refermée en même temps. Sans cela, le
  /// sélecteur de compte réenchaînerait silencieusement sur le dernier compte
  /// utilisé, et reconnecterait la mauvaise personne sur un téléphone partagé.
  Future<void> deconnecter() async {
    await _magasin.effacer();
    await _ref.read(connexionGoogleProvider).oublierLeCompte();
    state = const Session.deconnectee();
  }

  void _surSessionPerdue() {
    if (mounted) state = const Session.deconnectee();
  }

  @override
  void dispose() {
    _ref.read(sessionPerdueProvider).removeListener(_surSessionPerdue);
    super.dispose();
  }
}

final sessionProvider =
    StateNotifierProvider<ControleurSession, Session>(ControleurSession.new);

/// Le profil connecté, ou null. Raccourci de lecture pour les écrans.
final profilProvider = Provider<Profil?>(
  (ref) => ref.watch(sessionProvider).profil,
);
