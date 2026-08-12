import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:metho_services_mobile/noyau/api/client_api.dart';
import 'package:metho_services_mobile/noyau/api/erreur_api.dart';
import 'package:metho_services_mobile/client/modeles/paiement.dart';
import 'package:metho_services_mobile/client/depots/depot_paiements.dart';

/// Initiation et suivi d'un règlement mobile money.
///
/// ─────────────────────────────────────────────────────────────────────────
///  LA PROPRIÉTÉ QUI COMPTE
///
///  L'application ne doit **jamais** présenter un paiement comme abouti avant
///  que l'opérateur ne l'ait confirmé au serveur. Un « merci, c'est payé »
///  affiché sur une transaction qui échoue ensuite est pire que pas de message
///  du tout : le client croit avoir réglé, et découvre le contraire à la
///  livraison.
/// ─────────────────────────────────────────────────────────────────────────
class _Reponse implements HttpClientAdapter {
  _Reponse(this.corps, {this.code = 200});

  final Map<String, dynamic> corps;
  final int code;

  RequestOptions? derniereRequete;

  @override
  Future<ResponseBody> fetch(
    RequestOptions options,
    Stream<Uint8List>? donnees,
    Future<void>? annulation,
  ) async {
    derniereRequete = options;

    return ResponseBody.fromString(
      jsonEncode(corps),
      code,
      headers: {
        Headers.contentTypeHeader: [Headers.jsonContentType],
      },
    );
  }

  @override
  void close({bool force = false}) {}
}

void main() {
  ({DepotPaiements depot, _Reponse reseau}) monter(
    Map<String, dynamic> corps, {
    int code = 200,
  }) {
    final reseau = _Reponse(corps, code: code);
    final dio = Dio(BaseOptions(baseUrl: 'http://test.local'))
      ..httpClientAdapter = reseau;

    return (depot: DepotPaiements(Passerelle(dio)), reseau: reseau);
  }

  group('Les trois opérateurs', () {
    test('les codes sont ceux de l\'API', () {
      expect(MoyenPaiement.wave.code, 'wave');
      expect(MoyenPaiement.orangeMoney.code, 'orange_money');
      expect(MoyenPaiement.mtnMomo.code, 'mtn_momo');
    });

    test('seuls les trois moyens mobiles sont proposés au client', () {
      // Les espèces se remettent au collecteur : c'est l'agence qui les
      // enregistre, pas l'application.
      expect(MoyenPaiement.mobiles, hasLength(3));
      expect(MoyenPaiement.mobiles, isNot(contains(MoyenPaiement.especes)));
    });

    test('un code inconnu ne fait pas tomber la lecture', () {
      expect(MoyenPaiement.parCode('bitcoin'), isNull);
      expect(MoyenPaiement.parCode(null), isNull);
    });
  });

  group('Initiation', () {
    test('la charge utile porte ce que le serveur attend', () async {
      final monte = monter({
        'paiement': {
          'id': 7,
          'montant': 27000,
          'moyen': 'wave',
          'statut': 'en_attente',
          'urlPaiement': 'https://pay.wave.com/abc',
        },
      });

      await monte.depot.initier(
        pole: 'marche',
        dossierId: 42,
        montant: 27000,
        moyen: MoyenPaiement.wave,
        telephone: ' 0700000000 ',
      );

      final corps = monte.reseau.derniereRequete!.data as Map<String, dynamic>;

      expect(corps['pole'], 'marche');
      expect(corps['dossierId'], 42);
      expect(corps['montant'], 27000);
      expect(corps['moyen'], 'wave');
      expect(corps['telephone'], '0700000000');
      expect(corps['type'], 'acompte');
    });

    test('le règlement rendu est en attente, avec son URL de confirmation',
        () async {
      final monte = monter({
        'paiement': {
          'id': 7,
          'montant': 27000,
          'moyen': 'wave',
          'statut': 'en_attente',
          'statutLibelle': 'En attente',
          'urlPaiement': 'https://pay.wave.com/abc',
          'reference': 'WV-2026-0007',
        },
      });

      final paiement = await monte.depot.initier(
        pole: 'marche',
        dossierId: 42,
        montant: 27000,
        moyen: MoyenPaiement.wave,
        telephone: '0700000000',
      );

      expect(paiement.estEnAttente, isTrue);
      expect(paiement.estConfirme, isFalse,
          reason: "Rien n'est encaissé tant que l'opérateur n'a pas confirmé.");
      expect(paiement.estResolu, isFalse);
      expect(paiement.urlPaiement, 'https://pay.wave.com/abc');
      expect(paiement.operateur, MoyenPaiement.wave);
    });
  });

  group("Les trois issues d'un règlement", () {
    Paiement lire(String statut) => Paiement.depuisJson({
          'id': 7,
          'montant': 27000,
          'statut': statut,
        });

    test('en attente : ni abouti, ni échoué', () {
      final paiement = lire('en_attente');

      expect(paiement.estEnAttente, isTrue);
      expect(paiement.estResolu, isFalse,
          reason: "Tant que l'issue est inconnue, il faut continuer à "
              'interroger.');
    });

    test('confirmé : abouti et résolu', () {
      final paiement = lire('confirme');

      expect(paiement.estConfirme, isTrue);
      expect(paiement.estResolu, isTrue);
    });

    test('échoué : résolu, mais pas abouti', () {
      final paiement = lire('echoue');

      expect(paiement.aEchoue, isTrue);
      expect(paiement.estResolu, isTrue);
      expect(paiement.estConfirme, isFalse);
    });

    test('un statut inconnu n\'est jamais tenu pour confirmé', () {
      // Le défaut prudent : en cas de doute, on n'annonce pas que c'est payé.
      final paiement = lire('etat_inattendu');

      expect(paiement.estConfirme, isFalse);
      expect(paiement.estResolu, isFalse);
    });
  });

  group('Interrogation du statut', () {
    test('sans rafraîchissement, aucun paramètre n\'est envoyé', () async {
      final monte = monter({
        'paiement': {'id': 7, 'montant': 100, 'statut': 'en_attente'},
      });

      await monte.depot.statut(7);

      expect(monte.reseau.derniereRequete!.queryParameters, isEmpty);
    });

    test('avec rafraîchissement, le serveur va interroger l\'opérateur',
        () async {
      final monte = monter({
        'paiement': {'id': 7, 'montant': 100, 'statut': 'confirme'},
      });

      await monte.depot.statut(7, rafraichir: true);

      expect(monte.reseau.derniereRequete!.queryParameters['rafraichir'],
          'true');
    });
  });

  group('Situation de règlement du dossier', () {
    test('le solde restant et la part consignée sont lus', () async {
      final monte = monter({
        'bilan': {
          'totalDu': 27000,
          'totalPaye': 0,
          'totalEnAttente': 0,
          'soldeRestant': 27000,
          'partConsignee': 25000,
          'estSolde': false,
          'tauxDeReglement': 0,
        },
        'reglements': [],
      });

      final situation = await monte.depot
          .situationDuDossier(pole: 'marche', dossierId: 42);

      expect(situation.bilan.soldeRestant, 27000);
      // Sur 27 000 dus, 25 000 sont le budget confié : l'argent du client, pas
      // le revenu de l'agence.
      expect(situation.bilan.partConsignee, 25000);
      expect(situation.bilan.estSolde, isFalse);
    });

    test('un règlement en attente ne réduit pas le solde', () async {
      final monte = monter({
        'bilan': {
          'totalDu': 27000,
          'totalPaye': 0,
          'totalEnAttente': 27000,
          'soldeRestant': 27000,
          'estSolde': false,
        },
        'reglements': [
          {'id': 7, 'montant': 27000, 'statut': 'en_attente'},
        ],
      });

      final situation = await monte.depot
          .situationDuDossier(pole: 'marche', dossierId: 42);

      expect(situation.bilan.soldeRestant, 27000,
          reason: 'Un paiement annoncé mais non confirmé ne réduit rien.');
      expect(situation.bilan.aDesReglementsEnAttente, isTrue);
      expect(situation.reglements, hasLength(1));
    });

    test('un bilan absent donne des zéros, pas une exception', () async {
      final monte = monter({'reglements': []});

      final situation = await monte.depot
          .situationDuDossier(pole: 'marche', dossierId: 42);

      expect(situation.bilan.totalDu, 0);
      expect(situation.reglements, isEmpty);
    });
  });

  group('Opérateur indisponible', () {
    test('503 se distingue d\'un refus de paiement', () async {
      final monte = monter(
        {'erreur': "La passerelle Wave n'est pas configurée."},
        code: 503,
      );

      try {
        await monte.depot.initier(
          pole: 'marche',
          dossierId: 42,
          montant: 27000,
          moyen: MoyenPaiement.wave,
          telephone: '0700000000',
        );
        fail('Une passerelle absente devait être signalée.');
      } on ErreurApi catch (echec) {
        // Le client peut se rabattre sur un autre opérateur ou sur les
        // espèces : lui dire « paiement refusé » l'enverrait sur une fausse
        // piste.
        expect(echec.estOperateurIndisponible, isTrue);
        expect(echec.estInvalide, isFalse);
      }
    });

    test('502 — opérateur injoignable — est traité de même', () async {
      final monte = monter({'erreur': 'Opérateur injoignable.'}, code: 502);

      try {
        await monte.depot.statut(7, rafraichir: true);
        fail('Un opérateur injoignable devait être signalé.');
      } on ErreurApi catch (echec) {
        expect(echec.estOperateurIndisponible, isTrue);
      }
    });
  });
}
