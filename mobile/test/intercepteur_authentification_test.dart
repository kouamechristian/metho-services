import 'dart:async';
import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:metho_services_mobile/noyau/api/intercepteur_authentification.dart';
import 'package:metho_services_mobile/noyau/auth/jetons.dart';
import 'package:metho_services_mobile/noyau/auth/magasin_jetons.dart';
import 'package:mocktail/mocktail.dart';

/// Le renouvellement automatique des jetons.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI CE FICHIER EST LE PLUS IMPORTANT DES TROIS
///
///  Le défaut qu'il traque ne se voit pas en développement : il faut trois
///  appels simultanés **et** un jeton expiré pour le déclencher. En
///  production, cela arrive plusieurs fois par jour et par utilisateur — un
///  écran qui charge trois listes de front, un quart d'heure après la
///  connexion — et se manifeste par une déconnexion inexplicable.
/// ─────────────────────────────────────────────────────────────────────────
class _CoffreFictif extends Mock implements FlutterSecureStorage {}

/// Adaptateur HTTP scriptable : chaque chemin rend ce qu'on lui dit, et
/// compte combien de fois il a été appelé.
class _AdaptateurScripte implements HttpClientAdapter {
  _AdaptateurScripte(this.reponses);

  /// chemin → fabrique de réponse. Reçoit le numéro d'appel pour ce chemin.
  final Map<String, ResponseBody Function(int appel)> reponses;

  final Map<String, int> appels = {};

  /// Retarde chaque réponse d'un tour de boucle, pour que plusieurs requêtes
  /// soient réellement en vol en même temps. Sans cela, la première se
  /// terminerait avant que la deuxième ne parte, et le test ne prouverait rien.
  @override
  Future<ResponseBody> fetch(
    RequestOptions options,
    Stream<Uint8List>? corps,
    Future<void>? annulation,
  ) async {
    await Future<void>.delayed(const Duration(milliseconds: 10));

    final chemin = options.path;
    final numero = (appels[chemin] = (appels[chemin] ?? 0) + 1);
    final fabrique = reponses[chemin];

    if (fabrique == null) {
      return ResponseBody.fromString('{}', 404);
    }

    return fabrique(numero);
  }

  @override
  void close({bool force = false}) {}
}

ResponseBody _json(Map<String, dynamic> corps, int code) => ResponseBody.fromString(
      jsonEncode(corps),
      code,
      headers: {
        Headers.contentTypeHeader: [Headers.jsonContentType],
      },
    );

/// JWT non signé, avec l'expiration demandée.
String _jwt({required Duration dans}) {
  final exp =
      DateTime.now().toUtc().add(dans).millisecondsSinceEpoch ~/ 1000;

  String encoder(Map<String, dynamic> partie) =>
      base64Url.encode(utf8.encode(jsonEncode(partie))).replaceAll('=', '');

  return '${encoder({'alg': 'RS256'})}.'
      '${encoder({'exp': exp, 'scopes': ['client']})}.sig';
}

void main() {
  late _CoffreFictif coffre;
  late MagasinJetons magasin;
  late Map<String, String?> contenu;

  setUp(() {
    coffre = _CoffreFictif();
    magasin = MagasinJetons(coffre);
    contenu = {};

    // Le coffre fictif se comporte comme une Map : lire ce qu'on a écrit.
    when(() => coffre.read(key: any(named: 'key')))
        .thenAnswer((appel) async => contenu[appel.namedArguments[#key]]);
    when(() => coffre.write(
        key: any(named: 'key'),
        value: any(named: 'value'))).thenAnswer((appel) async {
      contenu[appel.namedArguments[#key] as String] =
          appel.namedArguments[#value] as String?;
    });
    when(() => coffre.delete(key: any(named: 'key')))
        .thenAnswer((appel) async => contenu.remove(appel.namedArguments[#key]));
  });

  /// Joue un appel dont on attend l'echec : depuis que `validateStatus` est
  /// au defaut de Dio, un 4xx leve. Ce qui est verifie ici est l'effet de
  /// bord — jetons effaces, session signalee, nombre de tentatives —, pas la
  /// valeur rendue.
  Future<void> appelerSansAttendreDeSucces(Future<void> Function() appel) async {
    try {
      await appel();
    } on DioException {
      // Attendu.
    }
  }

  /// Monte les deux Dio comme le fait `client_api.dart`.
  ({Dio client, _AdaptateurScripte reseau, List<String> pertes}) monter(
    Map<String, ResponseBody Function(int appel)> reponses,
  ) {
    final reseau = _AdaptateurScripte(reponses);
    final pertes = <String>[];

    // Meme configuration que `client_api.dart` : `validateStatus` au defaut
    // de Dio. C'est la levee d'exception sur 4xx qui declenche `onError`,
    // donc tout le renouvellement.
    BaseOptions options() => BaseOptions(baseUrl: 'http://test.local');

    final dioNu = Dio(options())..httpClientAdapter = reseau;
    final client = Dio(options())..httpClientAdapter = reseau;

    client.interceptors.add(IntercepteurAuthentification(
      magasin: magasin,
      dioRenouvellement: dioNu,
      surSessionPerdue: () => pertes.add('perdue'),
    ));

    return (client: client, reseau: reseau, pertes: pertes);
  }

  group('Pose du jeton', () {
    test("le jeton est ajouté aux requêtes qui l'exigent", () async {
      final valide = _jwt(dans: const Duration(minutes: 10));
      await magasin.ecrire(Jetons(acces: valide, renouvellement: 'r'));

      String? entete;
      final monte = monter({
        '/api/moi': (_) => _json({'ok': true}, 200),
      });
      monte.client.interceptors.add(InterceptorsWrapper(onRequest: (o, h) {
        entete = o.headers['Authorization'] as String?;
        h.next(o);
      }));

      await monte.client.get<dynamic>('/api/moi');

      expect(entete, 'Bearer $valide');
    });

    test('la connexion ne porte jamais de jeton', () async {
      await magasin.ecrire(
        Jetons(acces: _jwt(dans: const Duration(minutes: 10)), renouvellement: 'r'),
      );

      String? entete = 'sentinelle';
      final monte = monter({
        '/api/auth/connexion': (_) => _json({'token': 'x'}, 200),
      });
      monte.client.interceptors.add(InterceptorsWrapper(onRequest: (o, h) {
        entete = o.headers['Authorization'] as String?;
        h.next(o);
      }));

      await monte.client.post<dynamic>('/api/auth/connexion');

      // Un jeton expiré posé sur la connexion la ferait échouer alors que le
      // mot de passe est bon — panne particulièrement déroutante.
      expect(entete, isNull);
    });
  });

  group('Renouvellement concurrent', () {
    test('trois 401 simultanés ne consomment qu\'un seul renouvellement',
        () async {
      await magasin.ecrire(
        Jetons(acces: _jwt(dans: const Duration(minutes: 10)), renouvellement: 'r0'),
      );

      final monte = monter({
        // Refuse au premier passage, accepte au rejeu.
        '/api/moi/dossiers': (appel) =>
            appel <= 1 ? _json({'erreur': 'Expiré.'}, 401) : _json({'ok': true}, 200),
        '/api/prestations': (appel) =>
            appel <= 1 ? _json({'erreur': 'Expiré.'}, 401) : _json({'ok': true}, 200),
        '/api/location/reservations': (appel) =>
            appel <= 1 ? _json({'erreur': 'Expiré.'}, 401) : _json({'ok': true}, 200),
        '/api/token/refresh': (_) => _json({
              'token': _jwt(dans: const Duration(minutes: 15)),
              'refresh_token': 'r1',
            }, 200),
      });

      await Future.wait([
        monte.client.get<dynamic>('/api/moi/dossiers'),
        monte.client.get<dynamic>('/api/prestations'),
        monte.client.get<dynamic>('/api/location/reservations'),
      ]);

      expect(
        monte.reseau.appels['/api/token/refresh'],
        1,
        reason: 'Le serveur invalide le jeton présenté (single_use) : un '
            'deuxième renouvellement serait refusé et déconnecterait '
            "l'utilisateur.",
      );
      expect(monte.pertes, isEmpty);
    });

    test('le nouveau couple de jetons est conservé', () async {
      await magasin.ecrire(
        Jetons(acces: _jwt(dans: const Duration(minutes: 10)), renouvellement: 'r0'),
      );

      final nouveau = _jwt(dans: const Duration(minutes: 15));
      final monte = monter({
        '/api/moi': (appel) =>
            appel == 1 ? _json({}, 401) : _json({'ok': true}, 200),
        '/api/token/refresh': (_) =>
            _json({'token': nouveau, 'refresh_token': 'r1'}, 200),
      });

      await monte.client.get<dynamic>('/api/moi');
      final conserves = await magasin.lire();

      expect(conserves!.acces, nouveau);
      expect(conserves.renouvellement, 'r1');
    });

    test('un jeton bientôt expiré est renouvelé sans essuyer de 401', () async {
      // Expire dans 5 s, soit sous la marge de 30 s de l'intercepteur.
      await magasin.ecrire(
        Jetons(acces: _jwt(dans: const Duration(seconds: 5)), renouvellement: 'r0'),
      );

      final monte = monter({
        '/api/moi': (_) => _json({'ok': true}, 200),
        '/api/token/refresh': (_) => _json({
              'token': _jwt(dans: const Duration(minutes: 15)),
              'refresh_token': 'r1',
            }, 200),
      });

      await monte.client.get<dynamic>('/api/moi');

      expect(monte.reseau.appels['/api/token/refresh'], 1);
      expect(monte.reseau.appels['/api/moi'], 1,
          reason: 'Renouveler d\'avance évite l\'aller-retour du refus.');
    });
  });

  group('Quand le renouvellement échoue', () {
    test('les jetons sont effacés et la session signalée perdue', () async {
      await magasin.ecrire(
        Jetons(acces: _jwt(dans: const Duration(minutes: 10)), renouvellement: 'mort'),
      );

      final monte = monter({
        '/api/moi': (_) => _json({}, 401),
        '/api/token/refresh': (_) => _json({'erreur': 'Jeton invalide.'}, 401),
      });

      await appelerSansAttendreDeSucces(
        () => monte.client.get<dynamic>('/api/moi'),
      );

      expect(await magasin.lire(), isNull,
          reason: 'Garder un jeton mort ne sert qu\'à échouer au lancement '
              'suivant.');
      expect(monte.pertes, isNotEmpty);
    });
  });

  group('Garde-fous', () {
    test('une requête déjà rejouée ne repart pas en boucle', () async {
      await magasin.ecrire(
        Jetons(acces: _jwt(dans: const Duration(minutes: 10)), renouvellement: 'r0'),
      );

      // Le serveur rend 401 quoi qu'il arrive : une habilitation mal
      // configurée, par exemple. Sans garde-fou, l'application tournerait
      // jusqu'à vider la batterie.
      final monte = monter({
        '/api/moi': (_) => _json({}, 401),
        '/api/token/refresh': (_) => _json({
              'token': _jwt(dans: const Duration(minutes: 15)),
              'refresh_token': 'r1',
            }, 200),
      });

      await appelerSansAttendreDeSucces(
        () => monte.client.get<dynamic>('/api/moi'),
      );

      expect(monte.reseau.appels['/api/moi'], 2,
          reason: "L'appel initial, puis un unique rejeu.");
      expect(monte.reseau.appels['/api/token/refresh'], 1);
    });

    test('sans jeton en coffre, rien n\'est renouvelé', () async {
      final monte = monter({'/api/moi': (_) => _json({}, 401)});

      await appelerSansAttendreDeSucces(
        () => monte.client.get<dynamic>('/api/moi'),
      );

      expect(monte.reseau.appels['/api/token/refresh'], isNull);
      expect(monte.pertes, isNotEmpty);
    });

    test('un 403 ne déclenche pas de renouvellement', () async {
      await magasin.ecrire(
        Jetons(acces: _jwt(dans: const Duration(minutes: 10)), renouvellement: 'r0'),
      );

      final monte = monter({'/api/moi': (_) => _json({}, 403)});

      await appelerSansAttendreDeSucces(
        () => monte.client.get<dynamic>('/api/moi'),
      );

      // Le jeton est bon ; c'est le droit qui manque. Le renouveler ne
      // changerait rien et masquerait la vraie cause.
      expect(monte.reseau.appels['/api/token/refresh'], isNull);
      expect(monte.pertes, isEmpty);
    });
  });
}
