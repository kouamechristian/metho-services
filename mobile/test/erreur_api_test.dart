import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:metho_services_mobile/noyau/api/erreur_api.dart';

/// La traduction des refus de l'API.
///
/// Ce qui est vérifié ici n'est pas cosmétique : un refus mal traduit
/// s'affiche à l'utilisateur sous forme de « null », ou pire, se confond avec
/// une panne réseau et se voit proposer un bouton « Réessayer » qui ne peut
/// que réessuyer le même refus.
void main() {
  RequestOptions requete([String chemin = '/api/moi']) =>
      RequestOptions(path: chemin);

  DioException refus(int code, Object? corps) => DioException(
        requestOptions: requete(),
        response: Response<dynamic>(
          requestOptions: requete(),
          statusCode: code,
          data: corps,
        ),
      );

  group("L'enveloppe d'erreur de l'API", () {
    test('le message du serveur est repris tel quel', () {
      final erreur = ErreurApi.depuisDio(
        refus(422, {'erreur': 'Les données transmises ont été refusées.'}),
      );

      expect(erreur.message, 'Les données transmises ont été refusées.');
      expect(erreur.estInvalide, isTrue);
    });

    test('les violations sont indexées par champ, prêtes à surligner', () {
      final erreur = ErreurApi.depuisDio(refus(422, {
        'erreur': 'Refus.',
        'details': [
          {'champ': 'lieuLivraison', 'message': 'Le lieu est obligatoire.'},
          {'champ': 'budgetConfie', 'message': 'Le budget est obligatoire.'},
        ],
      }));

      expect(erreur.parChamp['lieuLivraison'], 'Le lieu est obligatoire.');
      expect(erreur.parChamp['budgetConfie'], 'Le budget est obligatoire.');
    });

    test('un champ porteur de plusieurs messages n\'en garde qu\'un', () {
      final erreur = ErreurApi.depuisDio(refus(422, {
        'details': [
          {'champ': 'email', 'message': 'Adresse invalide.'},
          {'champ': 'email', 'message': 'Adresse déjà prise.'},
        ],
      }));

      expect(erreur.parChamp['email'], 'Adresse invalide.',
          reason: 'Trois lignes sous un même champ n\'aident personne.');
    });

    test('des détails malformés ne font pas tomber la traduction', () {
      final erreur = ErreurApi.depuisDio(refus(422, {
        'erreur': 'Refus.',
        'details': ['une chaîne', 42, null],
      }));

      expect(erreur.parChamp, isEmpty);
      expect(erreur.message, 'Refus.');
    });
  });

  group('Les replis quand le serveur ne dit rien', () {
    test('un corps vide donne quand même un message lisible', () {
      final erreur = ErreurApi.depuisDio(refus(403, <String, dynamic>{}));

      expect(erreur.message, isNotEmpty);
      expect(erreur.message, isNot(contains('null')));
      expect(erreur.estInterdit, isTrue);
    });

    test('un corps qui n\'est pas un objet JSON est toléré', () {
      final erreur = ErreurApi.depuisDio(refus(500, '<html>Erreur 500</html>'));

      expect(erreur.message, isNotEmpty);
      expect(erreur.codeHttp, 500);
    });

    test('toute la famille des 5xx est couverte', () {
      for (final code in [500, 502, 503, 504]) {
        final erreur = ErreurApi.depuisDio(refus(code, <String, dynamic>{}));

        expect(erreur.message, contains('serveur'), reason: 'code $code');
      }
    });
  });

  group('Panne réseau contre refus applicatif', () {
    test('sans réponse, c\'est une panne réseau', () {
      final erreur = ErreurApi.depuisDio(DioException(
        requestOptions: requete(),
        type: DioExceptionType.connectionError,
      ));

      expect(erreur.estReseau, isTrue);
      expect(erreur.codeHttp, isNull);
      // Le message doit orienter : sur appareil physique, la cause est neuf
      // fois sur dix un mauvais réseau ou une mauvaise adresse.
      expect(erreur.message.toLowerCase(), contains('réseau'));
    });

    test('un délai dépassé est une panne, pas un refus', () {
      final erreur = ErreurApi.depuisDio(DioException(
        requestOptions: requete(),
        type: DioExceptionType.receiveTimeout,
      ));

      expect(erreur.estReseau, isTrue);
      expect(erreur.estNonAuthentifie, isFalse);
    });

    test('un 401 est un refus, jamais une panne', () {
      final erreur = ErreurApi.depuisDio(refus(401, <String, dynamic>{}));

      expect(erreur.estReseau, isFalse);
      expect(erreur.estNonAuthentifie, isTrue);
    });
  });

  test('403 ne se confond pas avec 401', () {
    // La distinction commande l'interface : un 401 propose de se reconnecter,
    // un 403 ne le doit surtout pas — se reconnecter n'y changerait rien.
    final interdit = ErreurApi.depuisDio(refus(403, <String, dynamic>{}));

    expect(interdit.estInterdit, isTrue);
    expect(interdit.estNonAuthentifie, isFalse);
  });
}
