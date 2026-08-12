import 'dart:async';
import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:metho_services_mobile/noyau/api/client_api.dart';
import 'package:metho_services_mobile/noyau/api/erreur_api.dart';
import 'package:metho_services_mobile/client/depots/depot_catalogue.dart';
import 'package:metho_services_mobile/client/depots/depot_demandes.dart';

/// Ce que l'application envoie réellement au serveur.
///
/// ─────────────────────────────────────────────────────────────────────────
///  LE POINT VÉRIFIÉ ICI
///
///  Aucune requête ne doit porter de montant ni de statut. Le tarif est figé
///  par le serveur à partir de la formule, et un dossier naît au premier
///  statut de son cycle. Si un champ « montant » se glissait un jour dans une
///  charge utile, il serait ignoré — mais sa présence signalerait que
///  quelqu'un a cru pouvoir en décider côté client.
/// ─────────────────────────────────────────────────────────────────────────
class _Espion implements HttpClientAdapter {
  _Espion(this.reponse);

  final Map<String, dynamic> reponse;

  RequestOptions? derniereRequete;
  Object? dernierCorps;

  @override
  Future<ResponseBody> fetch(
    RequestOptions options,
    Stream<Uint8List>? corps,
    Future<void>? annulation,
  ) async {
    derniereRequete = options;
    dernierCorps = options.data;

    return ResponseBody.fromString(
      jsonEncode(reponse),
      200,
      headers: {
        Headers.contentTypeHeader: [Headers.jsonContentType],
      },
    );
  }

  @override
  void close({bool force = false}) {}
}

void main() {
  ({DepotDemandes depot, _Espion espion}) monterDemandes(
    Map<String, dynamic> reponse,
  ) {
    final espion = _Espion(reponse);
    final dio = Dio(BaseOptions(baseUrl: 'http://test.local'))
      ..httpClientAdapter = espion;

    return (depot: DepotDemandes(Passerelle(dio)), espion: espion);
  }

  Map<String, dynamic> corpsDe(_Espion espion) =>
      espion.dernierCorps as Map<String, dynamic>;

  group('Commande de marché', () {
    test('la charge utile porte les cinq champs attendus, et rien de plus', () async {
      final monte = monterDemandes({
        'commande': {
          'id': 12,
          'statut': 'nouvelle',
          'statutLibelle': 'Nouvelle',
          'lieuLivraison': 'Cocody',
          'budgetConfie': 25000,
        },
      });

      await monte.depot.deposerUneCommande(
        listeCourses: 'Riz 25 kg',
        budgetConfie: 25000,
        lieuLivraison: 'Cocody Angré',
        telephone: '0700000000',
        formuleId: 3,
      );

      final corps = corpsDe(monte.espion);

      expect(corps.keys.toSet(), {
        'listeCourses',
        'budgetConfie',
        'lieuLivraison',
        'telephone',
        'formuleId',
      });
      expect(corps['formuleId'], 3);
    });

    test('aucun montant ni statut ne part avec la requête', () async {
      final monte = monterDemandes({
        'commande': {'id': 1, 'statut': 'nouvelle', 'statutLibelle': 'Nouvelle'},
      });

      await monte.depot.deposerUneCommande(
        listeCourses: 'Riz',
        budgetConfie: 10000,
        lieuLivraison: 'Yopougon',
        telephone: '0700000000',
        formuleId: 1,
      );

      final corps = corpsDe(monte.espion);

      // Le budget confié est bien transmis — c'est l'argent du client, pas un
      // prix. En revanche, rien qui prétende fixer ce que l'agence facture.
      expect(corps.containsKey('fraisService'), isFalse);
      expect(corps.containsKey('montant'), isFalse);
      expect(corps.containsKey('statut'), isFalse);
    });

    test('les blancs de saisie sont retirés avant envoi', () async {
      final monte = monterDemandes({
        'commande': {'id': 1, 'statut': 'nouvelle', 'statutLibelle': 'Nouvelle'},
      });

      await monte.depot.deposerUneCommande(
        listeCourses: '  Riz 25 kg  ',
        budgetConfie: 10000,
        lieuLivraison: '  Cocody  ',
        telephone: ' 0700000000 ',
        formuleId: 1,
      );

      final corps = corpsDe(monte.espion);

      expect(corps['listeCourses'], 'Riz 25 kg');
      expect(corps['lieuLivraison'], 'Cocody');
      expect(corps['telephone'], '0700000000');
    });

    test('le dossier rendu est projeté depuis la réponse', () async {
      final monte = monterDemandes({
        'commande': {
          'id': 42,
          'statut': 'nouvelle',
          'statutLibelle': 'Nouvelle',
          'budgetConfie': 25000,
          'lieuLivraison': 'Cocody',
          'dateCommande': '2026-08-02T10:00:00+00:00',
        },
      });

      final dossier = await monte.depot.deposerUneCommande(
        listeCourses: 'Riz',
        budgetConfie: 25000,
        lieuLivraison: 'Cocody',
        telephone: '0700000000',
        formuleId: 1,
      );

      expect(dossier.id, 42);
      expect(dossier.pole, 'marche');
      expect(dossier.montantEstConsigne, isTrue,
          reason: 'Le budget confié est l\'argent du client, pas un prix.');
    });
  });

  group('Demande de prestation', () {
    test('les champs facultatifs absents ne sont pas envoyés', () async {
      final monte = monterDemandes({
        'prestation': {'id': 5, 'statut': 'devis', 'statutLibelle': 'Devis'},
      });

      await monte.depot.demanderUnePrestation(type: 'infographie', formuleId: 2);

      final corps = corpsDe(monte.espion);

      // Envoyer `"lieu": null` ferait écrire une chaîne vide côté serveur là
      // où l'absence de clé laisse le champ à null.
      expect(corps.keys.toSet(), {'type', 'formuleId'});
    });

    test('une durée nulle ou négative n\'est pas transmise', () async {
      final monte = monterDemandes({
        'prestation': {'id': 5, 'statut': 'devis', 'statutLibelle': 'Devis'},
      });

      await monte.depot.demanderUnePrestation(
        type: 'audiovisuel',
        formuleId: 2,
        dureeSecondes: 0,
      );

      expect(corpsDe(monte.espion).containsKey('dureeSecondes'), isFalse);
    });

    test('un lieu vide n\'est pas transmis', () async {
      final monte = monterDemandes({
        'prestation': {'id': 5, 'statut': 'devis', 'statutLibelle': 'Devis'},
      });

      await monte.depot.demanderUnePrestation(
        type: 'infographie',
        formuleId: 2,
        lieu: '   ',
      );

      expect(corpsDe(monte.espion).containsKey('lieu'), isFalse);
    });

    test('la date part en UTC, au format ISO 8601', () async {
      final monte = monterDemandes({
        'prestation': {'id': 5, 'statut': 'devis', 'statutLibelle': 'Devis'},
      });

      await monte.depot.demanderUnePrestation(
        type: 'reportage_photo',
        formuleId: 2,
        datePrevue: DateTime.utc(2026, 12, 1, 9),
      );

      // Sans UTC, un serveur dans un autre fuseau lirait une autre heure —
      // et le photographe se présenterait au mauvais moment.
      expect(corpsDe(monte.espion)['datePrevue'], '2026-12-01T09:00:00.000Z');
    });
  });

  group('Réservation de véhicule', () {
    test('les bornes et le véhicule sont transmis, pas le montant', () async {
      final monte = monterDemandes({
        'reservation': {
          'id': 9,
          'statut': 'demande',
          'statutLibelle': 'Demande',
          'nombreDeJours': 3,
        },
      });

      await monte.depot.reserverUnVehicule(
        vehiculeId: 4,
        du: DateTime.utc(2026, 9, 1, 8),
        au: DateTime.utc(2026, 9, 4, 8),
        formuleId: 6,
        avecChauffeur: true,
      );

      final corps = corpsDe(monte.espion);

      expect(corps.keys.toSet(),
          {'vehiculeId', 'du', 'au', 'formuleId', 'avecChauffeur'});
      expect(corps['avecChauffeur'], isTrue);
      expect(corps.containsKey('montant'), isFalse);
      expect(corps.containsKey('caution'), isFalse,
          reason: 'La caution est décidée par l\'agence, pas par le client.');
    });

    test('sans chauffeur, le drapeau part quand même à false', () async {
      final monte = monterDemandes({
        'reservation': {'id': 9, 'statut': 'demande', 'statutLibelle': 'Demande'},
      });

      await monte.depot.reserverUnVehicule(
        vehiculeId: 4,
        du: DateTime.utc(2026, 9, 1, 8),
        au: DateTime.utc(2026, 9, 4, 8),
        formuleId: 6,
      );

      // Explicite plutôt qu'absent : le serveur applique son propre défaut si
      // la clé manque, et les deux pourraient diverger un jour.
      expect(corpsDe(monte.espion)['avecChauffeur'], isFalse);
    });
  });

  group('Recherche de disponibilité', () {
    test('les bornes partent en paramètres de requête', () async {
      final espion = _Espion({'periode': null, 'vehicules': []});
      final dio = Dio(BaseOptions(baseUrl: 'http://test.local'))
        ..httpClientAdapter = espion;

      await DepotCatalogue(Passerelle(dio)).vehiculesLibres(
        du: DateTime.utc(2026, 9, 1, 8),
        au: DateTime.utc(2026, 9, 4, 8),
      );

      final parametres = espion.derniereRequete!.queryParameters;

      expect(parametres['du'], '2026-09-01T08:00:00.000Z');
      expect(parametres['au'], '2026-09-04T08:00:00.000Z');
      expect(parametres.containsKey('categorie'), isFalse);
      expect(parametres.containsKey('places'), isFalse);
    });

    test('la durée facturée vient du serveur, jamais d\'un calcul local', () async {
      final espion = _Espion({
        // Trois jours de calendrier, mais le serveur en facture quatre : c'est
        // lui qui connaît la règle, et c'est sa valeur qu'on affiche.
        'periode': {'nombreDeJours': 4},
        'vehicules': [
          {'id': 1, 'immatriculation': '1234 AB 01', 'designation': 'Toyota Hilux'},
        ],
      });
      final dio = Dio(BaseOptions(baseUrl: 'http://test.local'))
        ..httpClientAdapter = espion;

      final resultat = await DepotCatalogue(Passerelle(dio)).vehiculesLibres(
        du: DateTime.utc(2026, 9, 1, 8),
        au: DateTime.utc(2026, 9, 4, 8),
      );

      expect(resultat.nombreDeJours, 4);
      expect(resultat.vehicules, hasLength(1));
      expect(resultat.estVide, isFalse);
    });

    test('aucun véhicule libre se distingue d\'une erreur', () async {
      final espion = _Espion({'periode': {'nombreDeJours': 2}, 'vehicules': []});
      final dio = Dio(BaseOptions(baseUrl: 'http://test.local'))
        ..httpClientAdapter = espion;

      final resultat = await DepotCatalogue(Passerelle(dio)).vehiculesLibres(
        du: DateTime.utc(2026, 9, 1, 8),
        au: DateTime.utc(2026, 9, 3, 8),
      );

      expect(resultat.estVide, isTrue);
      expect(resultat.nombreDeJours, 2);
    });
  });

  group('Créneau pris entre la recherche et l\'envoi', () {
    test('le 409 remonte comme un conflit, distinct d\'une donnée invalide', () async {
      final dio = Dio(BaseOptions(baseUrl: 'http://test.local'))
        ..httpClientAdapter = _Refus(409, {
          'erreur': 'Le véhicule 1234 AB 01 est déjà réservé sur cette période.',
        });

      try {
        await DepotDemandes(Passerelle(dio)).reserverUnVehicule(
          vehiculeId: 1,
          du: DateTime.utc(2026, 9, 1, 8),
          au: DateTime.utc(2026, 9, 4, 8),
          formuleId: 1,
        );
        fail('Un créneau pris devait être refusé.');
      } on ErreurApi catch (echec) {
        // La distinction commande l'interface : un conflit relance la
        // recherche, une donnée invalide ramène au formulaire.
        expect(echec.estConflit, isTrue);
        expect(echec.estInvalide, isFalse);
        expect(echec.message, contains('déjà réservé'));
      }
    });
  });
}

class _Refus implements HttpClientAdapter {
  _Refus(this.code, this.corps);

  final int code;
  final Map<String, dynamic> corps;

  @override
  Future<ResponseBody> fetch(
    RequestOptions options,
    Stream<Uint8List>? donnees,
    Future<void>? annulation,
  ) async =>
      ResponseBody.fromString(
        jsonEncode(corps),
        code,
        headers: {
          Headers.contentTypeHeader: [Headers.jsonContentType],
        },
      );

  @override
  void close({bool force = false}) {}
}
