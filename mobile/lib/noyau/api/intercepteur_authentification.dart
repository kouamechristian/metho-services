import 'dart:async';

import 'package:dio/dio.dart';

import 'package:metho_services_mobile/noyau/auth/jetons.dart';
import 'package:metho_services_mobile/noyau/auth/magasin_jetons.dart';

/// Pose le jeton sur chaque requête, et le renouvelle quand il expire.
///
/// ─────────────────────────────────────────────────────────────────────────
///  LE PROBLÈME QUE RÉSOUT CE FICHIER
///
///  Le jeton d'accès vit quinze minutes. Sans renouvellement automatique,
///  l'utilisateur se ferait déconnecter quatre fois par heure — ce qui, sur
///  une application de terrain, revient à la rendre inutilisable.
///
///  Le renouvellement lui-même pose un piège : un écran qui lance trois
///  appels de front verra **trois** 401 simultanés. Trois renouvellements
///  partiraient alors en parallèle, et comme le serveur invalide le jeton
///  présenté à chaque fois (`single_use: true`), les deux derniers seraient
///  refusés — l'utilisateur serait déconnecté précisément parce que
///  l'application a bien fait son travail.
///
///  D'où [_renouvellementEnCours] : le premier 401 lance le renouvellement,
///  les suivants **attendent le même Future**. Un seul aller-retour, un seul
///  jeton consommé.
/// ─────────────────────────────────────────────────────────────────────────
class IntercepteurAuthentification extends Interceptor {
  IntercepteurAuthentification({
    required MagasinJetons magasin,
    required Dio dioRenouvellement,
    required void Function() surSessionPerdue,
  })  : _magasin = magasin,
        _dioRenouvellement = dioRenouvellement,
        _surSessionPerdue = surSessionPerdue;

  final MagasinJetons _magasin;

  /// Dio **distinct**, sans cet intercepteur : renouveler avec le client
  /// intercepté ferait boucler un échec de renouvellement sur lui-même.
  final Dio _dioRenouvellement;

  /// Appelé quand le renouvellement échoue : il n'y a plus de session, et
  /// c'est au routeur de ramener sur l'écran de connexion.
  final void Function() _surSessionPerdue;

  Future<Jetons?>? _renouvellementEnCours;

  /// Chemins qui ne doivent **jamais** porter de jeton : ils servent
  /// justement à en obtenir un. Y joindre un jeton expiré ferait échouer une
  /// connexion parfaitement valable.
  static const _cheminsPublics = [
    '/api/auth/connexion',
    '/api/auth/inscription',
    '/api/token/refresh',
    '/api/catalogue',
  ];

  static bool _estPublic(String chemin) =>
      _cheminsPublics.any((public) => chemin.contains(public));

  @override
  Future<void> onRequest(
    RequestOptions options,
    RequestInterceptorHandler handler,
  ) async {
    if (_estPublic(options.path)) {
      return handler.next(options);
    }

    var jetons = await _magasin.lire();

    // Renouvellement préventif : si le jeton expire dans moins de trente
    // secondes, autant le remplacer maintenant plutôt que de dépenser un
    // aller-retour pour se faire refuser.
    if (jetons != null && jetons.expireDans(const Duration(seconds: 30))) {
      jetons = await _renouveler(jetons);
    }

    if (jetons != null) {
      options.headers['Authorization'] = 'Bearer ${jetons.acces}';
    }

    handler.next(options);
  }

  @override
  Future<void> onError(
    DioException err,
    ErrorInterceptorHandler handler,
  ) async {
    final requete = err.requestOptions;
    final estRejetDeJeton = err.response?.statusCode == 401;

    // Un 401 sur la connexion elle-même est un mot de passe faux, pas un
    // jeton périmé : le renouveler n'aurait aucun sens.
    if (!estRejetDeJeton || _estPublic(requete.path) || _dejaRejouee(requete)) {
      return handler.next(err);
    }

    final anciens = await _magasin.lire();

    if (anciens == null) {
      _surSessionPerdue();

      return handler.next(err);
    }

    final nouveaux = await _renouveler(anciens);

    if (nouveaux == null) {
      return handler.next(err);
    }

    try {
      handler.resolve(await _rejouer(requete, nouveaux));
    } on DioException catch (rejet) {
      handler.next(rejet);
    }
  }

  /// Une requête déjà rejouée ne l'est pas deux fois.
  ///
  /// Sans ce garde-fou, un serveur qui rendrait 401 pour une autre raison que
  /// le jeton — une habilitation mal configurée, par exemple — ferait tourner
  /// l'application en boucle jusqu'à épuiser la batterie.
  static const _marqueurRejeu = 'x-rejouee-apres-renouvellement';

  bool _dejaRejouee(RequestOptions requete) =>
      requete.extra[_marqueurRejeu] == true;

  Future<Response<dynamic>> _rejouer(RequestOptions requete, Jetons jetons) {
    return _dioRenouvellement.fetch(
      requete.copyWith(
        headers: {...requete.headers, 'Authorization': 'Bearer ${jetons.acces}'},
        extra: {...requete.extra, _marqueurRejeu: true},
      ),
    );
  }

  /// Renouvelle le couple de jetons — **une fois**, quel que soit le nombre
  /// d'appelants simultanés.
  Future<Jetons?> _renouveler(Jetons anciens) {
    return _renouvellementEnCours ??= _demanderLeRenouvellement(anciens)
        .whenComplete(() => _renouvellementEnCours = null);
  }

  Future<Jetons?> _demanderLeRenouvellement(Jetons anciens) async {
    try {
      final reponse = await _dioRenouvellement.post<Map<String, dynamic>>(
        '/api/token/refresh',
        data: {'refresh_token': anciens.renouvellement},
      );

      final nouveaux = Jetons.depuisJson(reponse.data!);
      await _magasin.ecrire(nouveaux);

      return nouveaux;
    } on DioException {
      // Le jeton de renouvellement est mort : expiré, révoqué, ou déjà
      // consommé par un autre appareil. Rien à sauver — on efface plutôt que
      // de garder un jeton qui ne servira qu'à échouer au prochain lancement.
      await _magasin.effacer();
      _surSessionPerdue();

      return null;
    }
  }
}
