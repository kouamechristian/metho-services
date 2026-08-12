import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'package:metho_services_mobile/noyau/auth/magasin_jetons.dart';
import 'package:metho_services_mobile/noyau/config/environnement.dart';
import 'package:metho_services_mobile/noyau/api/erreur_api.dart';
import 'package:metho_services_mobile/noyau/api/intercepteur_authentification.dart';

/// Signal de session perdue.
///
/// L'intercepteur ne connaît ni le routeur ni l'état applicatif — et c'est
/// bien ainsi : lui donner les deux le rendrait impossible à tester. Il se
/// contente de lever ce drapeau, que le contrôleur de session observe.
class SessionPerdue extends ChangeNotifier {
  void signaler() => notifyListeners();
}

final sessionPerdueProvider = Provider<SessionPerdue>((ref) {
  final signal = SessionPerdue();
  ref.onDispose(signal.dispose);

  return signal;
});

/// Options communes aux deux clients.
///
/// `validateStatus` est laissé au défaut de Dio — succès sur 2xx, exception
/// au-delà — et c'est délibéré : c'est la levée d'exception qui déclenche
/// `onError`, donc tout le renouvellement de jeton. L'élargir pour « pouvoir
/// lire le corps des 4xx » désarmerait l'intercepteur sans rien signaler.
///
/// Le corps du refus reste lisible : Dio renseigne `response` sur l'exception,
/// et c'est là que [ErreurApi] va le chercher.
BaseOptions _options() => BaseOptions(
      baseUrl: Environnement.urlApi,
      connectTimeout: Environnement.delaiConnexion,
      receiveTimeout: Environnement.delaiReception,
      headers: {
        'Accept': 'application/json',
        'Content-Type': 'application/json',
      },
    );

/// Client nu, sans intercepteur d'authentification.
///
/// Sert au renouvellement des jetons et au rejeu des requêtes : passer par le
/// client intercepté ferait boucler un renouvellement échoué sur lui-même.
final dioNuProvider = Provider<Dio>((ref) {
  final dio = Dio(_options());
  ref.onDispose(dio.close);

  return dio;
});

/// Le client de l'application. Tout appel authentifié passe par lui.
final dioProvider = Provider<Dio>((ref) {
  final dio = Dio(_options());

  dio.interceptors.add(
    IntercepteurAuthentification(
      magasin: ref.watch(magasinJetonsProvider),
      dioRenouvellement: ref.watch(dioNuProvider),
      surSessionPerdue: ref.watch(sessionPerdueProvider).signaler,
    ),
  );

  if (kDebugMode) {
    // Utile pour vérifier ce qui part vraiment sur le réseau. Le corps des
    // requêtes est volontairement exclu : il contient les mots de passe.
    dio.interceptors.add(LogInterceptor(
      request: false,
      requestBody: false,
      responseBody: false,
      requestHeader: false,
      responseHeader: false,
      logPrint: (ligne) => debugPrint('[api] $ligne'),
    ));
  }

  ref.onDispose(dio.close);

  return dio;
});

/// Passerelle d'appel : traduit une fois pour toutes les échecs en [ErreurApi].
///
/// Sans ce point unique, chaque dépôt referait le `try/catch`, et l'un d'eux
/// laisserait remonter une `DioException` brute jusqu'à l'écran — qui
/// l'afficherait telle quelle, pile d'appels comprise.
class Passerelle {
  const Passerelle(this._dio);

  final Dio _dio;

  Future<Map<String, dynamic>> obtenir(
    String chemin, {
    Map<String, dynamic>? parametres,
  }) =>
      _appeler(() => _dio.get<dynamic>(chemin, queryParameters: parametres));

  Future<Map<String, dynamic>> poster(String chemin, {Object? corps}) =>
      _appeler(() => _dio.post<dynamic>(chemin, data: corps));

  Future<Map<String, dynamic>> _appeler(
    Future<Response<dynamic>> Function() appel,
  ) async {
    final Response<dynamic> reponse;

    try {
      reponse = await appel();
    } on DioException catch (echec) {
      throw ErreurApi.depuisDio(echec);
    }

    final corps = reponse.data;

    if (corps is Map<String, dynamic>) return corps;

    // Une réponse vide est légitime (204) ; une réponse d'une autre forme ne
    // l'est pas, et il vaut mieux le dire ici qu'au premier `as` qui casse.
    if (corps == null || (corps is String && corps.isEmpty)) return const {};

    throw ErreurApi(
      codeHttp: reponse.statusCode,
      message: 'Réponse inattendue du serveur.',
    );
  }
}

final passerelleProvider = Provider<Passerelle>(
  (ref) => Passerelle(ref.watch(dioProvider)),
);
