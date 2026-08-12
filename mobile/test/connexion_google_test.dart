import 'dart:async';
import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:metho_services_mobile/noyau/api/client_api.dart';
import 'package:metho_services_mobile/noyau/api/erreur_api.dart';
import 'package:metho_services_mobile/noyau/auth/depot_authentification.dart';

/// Ce que l'application fait de la réponse à un jeton Google.
///
/// ═════════════════════════════════════════════════════════════════════════
///  LE POINT VÉRIFIÉ ICI
///
///  `POST /api/auth/google` rend un 422 dans deux situations qui n'ont rien à
///  voir : les données sont refusées, ou bien il manque simplement le
///  téléphone et le lieu de livraison — que Google ne transmet pas.
///
///  La seconde n'est **pas un échec** : c'est la première moitié d'une
///  inscription. Les confondre afficherait une alerte rouge là où il faut
///  poser deux questions. C'est le drapeau `completerLeProfil` qui les
///  départage, et c'est cette lecture-là qu'on éprouve.
/// ═════════════════════════════════════════════════════════════════════════
class _Serveur implements HttpClientAdapter {
  _Serveur({required this.statut, required this.corps});

  final int statut;
  final Map<String, dynamic> corps;

  Object? dernierCorpsEnvoye;

  @override
  Future<ResponseBody> fetch(
    RequestOptions options,
    Stream<Uint8List>? corpsRequete,
    Future<void>? annulation,
  ) async {
    dernierCorpsEnvoye = options.data;

    return ResponseBody.fromString(
      jsonEncode(corps),
      statut,
      headers: {
        Headers.contentTypeHeader: [Headers.jsonContentType],
      },
    );
  }

  /// Le corps envoyé, en Map.
  ///
  /// Dio remet à l'adaptateur la charge utile telle que l'appelant l'a
  /// fournie — une Map ici, puisque c'est ce que passe la passerelle. Elle
  /// n'est sérialisée que plus bas. Le test accepte les deux formes plutôt
  /// que de dépendre de cet ordre interne.
  Map<String, dynamic> get corpsEnvoye => switch (dernierCorpsEnvoye) {
        final String brut => jsonDecode(brut) as Map<String, dynamic>,
        final Map<String, dynamic> carte => carte,
        final Map carte => carte.cast<String, dynamic>(),
        _ => throw StateError('Aucun corps envoyé.'),
      };

  @override
  void close({bool force = false}) {}
}

void main() {
  ({DepotAuthentification depot, _Serveur serveur}) monter({
    required int statut,
    required Map<String, dynamic> corps,
  }) {
    final serveur = _Serveur(statut: statut, corps: corps);
    final dio = Dio(BaseOptions(baseUrl: 'http://exemple.test'))
      ..httpClientAdapter = serveur;

    return (depot: DepotAuthentification(Passerelle(dio)), serveur: serveur);
  }

  group('Présentation d\'un jeton Google', () {
    test('un compte reconnu rend les jetons de session', () async {
      final (:depot, :serveur) = monter(
        statut: 200,
        corps: {'token': 'jeton-acces', 'refresh_token': 'jeton-renouvellement'},
      );

      final resultat = await depot.presenterLeJetonGoogle(jetonGoogle: 'id-token');

      expect(resultat, isA<SessionGoogleOuverte>());
      expect((resultat as SessionGoogleOuverte).jetons.acces, 'jeton-acces');
    });

    test('un compte inconnu demande de compléter, sans lever d\'erreur', () async {
      final (:depot, :serveur) = monter(
        statut: 422,
        corps: {
          'erreur': 'Ce compte Google n\'est pas encore inscrit.',
          'completerLeProfil': true,
          'identite': {
            'email': 'awa.kouassi@gmail.com',
            'prenom': 'Awa',
            'nom': 'Kouassi',
          },
        },
      );

      final resultat = await depot.presenterLeJetonGoogle(jetonGoogle: 'id-token');

      expect(resultat, isA<ProfilGoogleACompleter>());

      final identite = (resultat as ProfilGoogleACompleter).identite;
      expect(identite.email, 'awa.kouassi@gmail.com');
      expect(identite.nomComplet, 'Awa Kouassi');
    });

    test('un 422 sans le drapeau reste une erreur', () async {
      final (:depot, :serveur) = monter(
        statut: 422,
        corps: {
          'erreur': 'Ce numéro de téléphone ne paraît pas valide.',
          'details': [
            {'champ': 'telephone', 'message': 'Numéro invalide.'},
          ],
        },
      );

      await expectLater(
        depot.presenterLeJetonGoogle(
          jetonGoogle: 'id-token',
          telephone: 'pas-un-numero',
          lieuHabitation: 'Abidjan',
        ),
        throwsA(
          isA<ErreurApi>()
              .having((e) => e.estInvalide, 'estInvalide', isTrue)
              .having((e) => e.parChamp['telephone'], 'champ', 'Numéro invalide.'),
        ),
      );
    });

    test('un conflit reste un conflit', () async {
      final (:depot, :serveur) = monter(
        statut: 409,
        corps: {'erreur': 'Cette adresse est déjà reliée à un autre compte Google.'},
      );

      await expectLater(
        depot.presenterLeJetonGoogle(jetonGoogle: 'id-token'),
        throwsA(isA<ErreurApi>().having((e) => e.estConflit, 'estConflit', isTrue)),
      );
    });
  });

  group('Ce qui part sur le réseau', () {
    test('le jeton est transmis, et rien de superflu au premier appel', () async {
      final (:depot, :serveur) = monter(
        statut: 422,
        corps: {'completerLeProfil': true, 'identite': const <String, dynamic>{}},
      );

      await depot.presenterLeJetonGoogle(jetonGoogle: 'id-token');

      final envoye = serveur.corpsEnvoye;

      expect(envoye['jeton'], 'id-token');
      expect(
        envoye.keys,
        ['jeton'],
        reason: 'Le premier appel ne connaît ni téléphone ni lieu : '
            'il ne doit pas envoyer de champs vides.',
      );
    });

    test('le complément accompagne le second appel, espaces retirés', () async {
      final (:depot, :serveur) = monter(
        statut: 201,
        corps: {'token': 'a', 'refresh_token': 'b'},
      );

      await depot.presenterLeJetonGoogle(
        jetonGoogle: 'id-token',
        telephone: '  +225 07 00 00 00 00  ',
        lieuHabitation: '  Cocody Angré  ',
        nomClient: '   ',
      );

      final envoye = serveur.corpsEnvoye;

      expect(envoye['telephone'], '+225 07 00 00 00 00');
      expect(envoye['lieuHabitation'], 'Cocody Angré');
      expect(
        envoye.containsKey('nomClient'),
        isFalse,
        reason: 'Une raison sociale vide n\'est pas une raison sociale.',
      );
    });

    test('l\'identité n\'est jamais renvoyée au serveur', () async {
      final (:depot, :serveur) = monter(
        statut: 201,
        corps: {'token': 'a', 'refresh_token': 'b'},
      );

      await depot.presenterLeJetonGoogle(
        jetonGoogle: 'id-token',
        telephone: '+225 07 00 00 00 00',
        lieuHabitation: 'Abidjan',
      );

      final envoye = serveur.corpsEnvoye;

      // Le serveur relit l'identité du jeton signé. La lui renvoyer serait au
      // mieux inutile, au pire une invitation à la croire.
      for (final champ in ['email', 'prenom', 'nom']) {
        expect(envoye.containsKey(champ), isFalse, reason: 'Champ « $champ » envoyé.');
      }
    });
  });
}
