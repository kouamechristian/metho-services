import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:metho_services_mobile/noyau/auth/jetons.dart';

/// Lecture de la charge utile du JWT.
///
/// Elle sert à décider quel écran ouvrir avant d'avoir fait le moindre appel,
/// et à renouveler le jeton avant qu'il n'expire. Deux fonctions dont la
/// défaillance est silencieuse : l'application se contenterait d'ouvrir le
/// mauvais écran, ou d'essuyer des 401 évitables.
void main() {
  /// Fabrique un JWT **non signé** — suffisant ici : rien dans l'application
  /// ne vérifie la signature, et rien ne le doit. C'est le serveur qui le fait.
  String jwt(Map<String, dynamic> charge) {
    String encoder(Map<String, dynamic> partie) =>
        base64Url.encode(utf8.encode(jsonEncode(partie))).replaceAll('=', '');

    return '${encoder({'alg': 'RS256'})}.${encoder(charge)}.signature';
  }

  Jetons avec(Map<String, dynamic> charge) =>
      Jetons(acces: jwt(charge), renouvellement: 'renouvellement');

  int horodatage(Duration decalage) =>
      DateTime.now().toUtc().add(decalage).millisecondsSinceEpoch ~/ 1000;

  group('Périmètres', () {
    test('les scopes sont lus dans la charge utile', () {
      expect(avec({'scopes': ['client', 'agent']}).scopes, ['client', 'agent']);
    });

    test('un jeton sans scope ne donne pas accès aux deux espaces', () {
      // Le défaut doit être la liste vide, jamais « tout » : un jeton
      // anormal ne doit pas ouvrir plus de portes qu'un jeton normal.
      expect(avec({'nomComplet': 'Konan'}).scopes, isEmpty);
    });

    test('les valeurs non textuelles sont écartées', () {
      expect(avec({'scopes': ['client', 42, null]}).scopes, ['client']);
    });
  });

  group('Expiration', () {
    test('un jeton encore valable ne demande pas de renouvellement', () {
      final jetons = avec({'exp': horodatage(const Duration(minutes: 10))});

      expect(jetons.expireDans(const Duration(seconds: 30)), isFalse);
    });

    test('un jeton sur le point d\'expirer est renouvelé d\'avance', () {
      // C'est tout l'intérêt de la marge : renouveler une seconde trop tôt
      // coûte un aller-retour, se faire refuser en coûte deux.
      final jetons = avec({'exp': horodatage(const Duration(seconds: 10))});

      expect(jetons.expireDans(const Duration(seconds: 30)), isTrue);
    });

    test('un jeton déjà expiré est signalé comme tel', () {
      final jetons = avec({'exp': horodatage(const Duration(minutes: -1))});

      expect(jetons.expireDans(Duration.zero), isTrue);
    });

    test('sans revendication « exp », on ne présume pas l\'expiration', () {
      // Renouveler à chaque requête sur la foi d'une absence coûterait un
      // aller-retour supplémentaire à chaque appel.
      expect(avec({'scopes': ['client']}).expireDans(const Duration(hours: 1)),
          isFalse);
    });
  });

  group('Robustesse', () {
    test('un jeton illisible ne fait pas tomber l\'application', () {
      const jetons = Jetons(acces: 'pas-un-jwt', renouvellement: 'r');

      expect(jetons.chargeUtile, isEmpty);
      expect(jetons.scopes, isEmpty);
      expect(jetons.expireLe, isNull);
    });

    test('un base64 corrompu est absorbé', () {
      const jetons = Jetons(acces: 'a.!!!invalide!!!.c', renouvellement: 'r');

      expect(jetons.chargeUtile, isEmpty);
    });

    test('un jeton vide est absorbé', () {
      const jetons = Jetons(acces: '', renouvellement: '');

      expect(jetons.scopes, isEmpty);
    });
  });

  test('le couple se lit depuis la réponse de l\'API', () {
    final jetons = Jetons.depuisJson({
      'token': jwt({'nomComplet': 'Aya K.'}),
      'refresh_token': 'jeton-de-renouvellement',
    });

    expect(jetons.nomComplet, 'Aya K.');
    expect(jetons.renouvellement, 'jeton-de-renouvellement');
  });
}
