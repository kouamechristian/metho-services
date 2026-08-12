import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:metho_services_mobile/collecteur/depots/depot_agent.dart';
import 'package:metho_services_mobile/noyau/api/client_api.dart';
import 'package:metho_services_mobile/noyau/api/erreur_api.dart';
import 'package:metho_services_mobile/collecteur/modeles/mission.dart';

/// L'espace agent : missions affectées, saisie de dépenses, transitions.
class _Serveur implements HttpClientAdapter {
  _Serveur(this.reponses);

  /// chemin → (code, corps).
  final Map<String, (int, Map<String, dynamic>)> reponses;

  RequestOptions? derniereRequete;

  @override
  Future<ResponseBody> fetch(
    RequestOptions options,
    Stream<Uint8List>? donnees,
    Future<void>? annulation,
  ) async {
    derniereRequete = options;

    final (code, corps) = reponses[options.path] ?? (404, <String, dynamic>{});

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
  ({DepotAgent depot, _Serveur serveur}) monter(
    Map<String, (int, Map<String, dynamic>)> reponses,
  ) {
    final serveur = _Serveur(reponses);
    final dio = Dio(BaseOptions(baseUrl: 'http://test.local'))
      ..httpClientAdapter = serveur;

    return (depot: DepotAgent(Passerelle(dio), dio), serveur: serveur);
  }

  group('Liste des missions', () {
    test('les trois natures sont réunies dans une seule liste', () {
      final missions = Mission.toutesDe(const {
        'agent': {'id': 1, 'nomComplet': 'Koffi N.', 'type': 'collecteur'},
        'commandes': [
          {
            'id': 10,
            'statut': 'affectee',
            'statutLibelle': 'Affectée',
            'budgetConfie': 25000,
            'lieuLivraison': 'Cocody',
            'dateCommande': '2026-08-01T08:00:00+00:00',
            'client': {'id': 5, 'nom': 'Aya K.'},
          },
        ],
        'prestations': [
          {
            'id': 20,
            'statut': 'planifiee',
            'statutLibelle': 'Planifiée',
            'typeLibelle': 'Reportage photo',
            'datePrevue': '2026-08-03T09:00:00+00:00',
          },
        ],
        'courses': [
          {
            'id': 30,
            'statut': 'confirmee',
            'statutLibelle': 'Confirmée',
            'dateDebut': '2026-08-02T08:00:00+00:00',
            'vehicule': {'id': 2, 'designation': 'Toyota Hilux', 'immatriculation': '1234 AB 01'},
          },
        ],
      });

      expect(missions, hasLength(3));
      expect(missions.map((m) => m.nature).toSet(),
          {'marche', 'prestation', 'location'});
    });

    test('les missions sont triées de la plus ancienne à la plus récente', () {
      // Inverse de l'espace client : sur le terrain, on traite dans l'ordre
      // d'arrivée, pas en commençant par la dernière demande déposée.
      final missions = Mission.toutesDe(const {
        'commandes': [
          {
            'id': 10,
            'statut': 'affectee',
            'statutLibelle': 'Affectée',
            'dateCommande': '2026-08-05T08:00:00+00:00',
          },
        ],
        'courses': [
          {
            'id': 30,
            'statut': 'confirmee',
            'statutLibelle': 'Confirmée',
            'dateDebut': '2026-08-01T08:00:00+00:00',
          },
        ],
      });

      expect(missions.first.id, 30);
      expect(missions.last.id, 10);
    });

    test('une liste absente ne fait pas tomber la lecture', () {
      expect(Mission.toutesDe(const {'agent': null}), isEmpty);
    });

    test('les missions closes sont reconnues, par nature', () {
      Mission commande(String statut) => Mission.depuisCommande({
            'id': 1,
            'statut': statut,
            'statutLibelle': statut,
          });

      Mission course(String statut) => Mission.depuisCourse({
            'id': 2,
            'statut': statut,
            'statutLibelle': statut,
          });

      expect(commande('livree').estClose, isTrue);
      expect(commande('annulee').estClose, isTrue);
      expect(commande('en_course').estClose, isFalse);

      expect(course('terminee').estClose, isTrue);
      expect(course('en_cours').estClose, isFalse);
    });
  });

  group('Saisie des dépenses', () {
    test('le poste et le montant partent, rien d\'autre', () async {
      final monte = monter({
        '/api/agent/commandes/10/depenses': (
          201,
          {
            'depense': {
              'id': 7,
              'libelle': 'Riz 25 kg',
              'montant': 12000,
              'justificatif': false,
            },
            'finances': {
              'budgetConfie': 25000,
              'totalDepenses': 12000,
              'monnaieARendre': 13000,
              'depassement': 0,
              'fraisService': 2000,
            },
          }
        ),
      });

      await monte.depot.saisirDepense(
        commandeId: 10,
        libelle: '  Riz 25 kg  ',
        montant: 12000,
      );

      final corps = monte.serveur.derniereRequete!.data as Map<String, dynamic>;

      expect(corps.keys.toSet(), {'libelle', 'montant'});
      expect(corps['libelle'], 'Riz 25 kg');
      expect(corps['montant'], 12000);
    });

    test('le bilan recalculé revient avec la dépense', () async {
      // C'est ce qui permet à la monnaie à rendre de se mettre à jour sans
      // second appel — et sans que l'application ne la recalcule elle-même.
      final monte = monter({
        '/api/agent/commandes/10/depenses': (
          201,
          {
            'depense': {'id': 7, 'libelle': 'Riz', 'montant': 12000},
            'finances': {
              'budgetConfie': 25000,
              'totalDepenses': 12000,
              'monnaieARendre': 13000,
              'depassement': 0,
              'fraisService': 2000,
            },
          }
        ),
      });

      final resultat = await monte.depot
          .saisirDepense(commandeId: 10, libelle: 'Riz', montant: 12000);

      expect(resultat.depense.id, 7);
      expect(resultat.finances.monnaieARendre, 13000);
      expect(resultat.finances.budgetDepasse, isFalse);
    });

    test('un dépassement de budget est rendu tel quel', () async {
      final monte = monter({
        '/api/agent/commandes/10/depenses': (
          201,
          {
            'depense': {'id': 8, 'libelle': 'Huile', 'montant': 15000},
            'finances': {
              'budgetConfie': 25000,
              'totalDepenses': 28000,
              'monnaieARendre': 0,
              'depassement': 3000,
              'fraisService': 2000,
            },
          }
        ),
      });

      final resultat = await monte.depot
          .saisirDepense(commandeId: 10, libelle: 'Huile', montant: 15000);

      expect(resultat.finances.budgetDepasse, isTrue);
      expect(resultat.finances.depassement, 3000);
    });

    test('un bilan absent donne des zéros plutôt qu\'une exception', () async {
      final monte = monter({
        '/api/agent/commandes/10/depenses': (
          201,
          {
            'depense': {'id': 9, 'libelle': 'Tomates', 'montant': 3000},
          }
        ),
      });

      final resultat = await monte.depot
          .saisirDepense(commandeId: 10, libelle: 'Tomates', montant: 3000);

      expect(resultat.finances.budgetConfie, 0);
    });
  });

  group('Détail de la mission Marché', () {
    test('les transitions ouvertes sont lues', () async {
      final monte = monter({
        '/api/agent/commandes/10': (
          200,
          {
            'commande': {
              'id': 10,
              'statut': 'en_course',
              'statutLibelle': 'En course',
              'listeCourses': 'Riz 25 kg',
              'budgetConfie': 25000,
              'fraisService': 2000,
            },
            'transitions': ['terminer_achats'],
          }
        ),
      });

      final donnees = await monte.depot.commande(10);

      expect(donnees.commande.id, 10);
      expect(donnees.transitions, ['terminer_achats']);
    });

    test('des transitions absentes donnent une liste vide', () async {
      final monte = monter({
        '/api/agent/commandes/10': (
          200,
          {
            'commande': {
              'id': 10,
              'statut': 'livree',
              'statutLibelle': 'Livrée',
              'listeCourses': '',
              'budgetConfie': 0,
              'fraisService': 0,
            },
          }
        ),
      });

      expect((await monte.depot.commande(10)).transitions, isEmpty);
    });
  });

  group('Changement de statut', () {
    test('la commande mise à jour revient du serveur', () async {
      final monte = monter({
        '/api/agent/commandes/10/transitions/terminer_achats': (
          200,
          {
            'commande': {
              'id': 10,
              'statut': 'achats_termines',
              'statutLibelle': 'Achats terminés',
              'listeCourses': 'Riz',
              'budgetConfie': 25000,
              'fraisService': 2000,
            },
          }
        ),
      });

      final commande = await monte.depot.avancerLaCommande(
        commandeId: 10,
        transition: 'terminer_achats',
      );

      expect(commande.statutLibelle, 'Achats terminés');
    });

    test('une transition impossible remonte comme un conflit', () async {
      final monte = monter({
        '/api/agent/commandes/10/transitions/livrer': (
          409,
          {'erreur': 'Opération impossible depuis le statut « En course ».'}
        ),
      });

      try {
        await monte.depot
            .avancerLaCommande(commandeId: 10, transition: 'livrer');
        fail('Une transition impossible devait être refusée.');
      } on ErreurApi catch (echec) {
        // Le statut a bougé ailleurs, ou l'écran est resté ouvert trop
        // longtemps : recharger vaut mieux qu'insister.
        expect(echec.estConflit, isTrue);
        expect(echec.message, contains('impossible'));
      }
    });

    test('une mission non affectée est refusée', () async {
      final monte = monter({
        '/api/agent/commandes/99/transitions/livrer': (
          403,
          {'erreur': 'Cette mission ne vous est pas affectée.'}
        ),
      });

      try {
        await monte.depot
            .avancerLaCommande(commandeId: 99, transition: 'livrer');
        fail('Une mission étrangère devait être refusée.');
      } on ErreurApi catch (echec) {
        // Se reconnecter n'y changerait rien : c'est l'affectation qui
        // manque, pas le jeton.
        expect(echec.estInterdit, isTrue);
        expect(echec.estNonAuthentifie, isFalse);
      }
    });

    test('la course mise à jour revient du serveur', () async {
      final monte = monter({
        '/api/agent/courses/30/transitions/demarrer': (
          200,
          {
            'reservation': {
              'id': 30,
              'statut': 'en_cours',
              'statutLibelle': 'En cours',
              'nombreDeJours': 3,
            }
          }
        ),
      });

      final course = await monte.depot
          .avancerLaCourse(courseId: 30, transition: 'demarrer');

      expect(course.statut, 'en_cours');
      expect(course.nombreDeJours, 3);
    });
  });

  group('Actions de terrain', () {
    test('les six transitions connues portent un libellé et une explication', () {
      for (final action in ActionMission.values) {
        expect(action.libelle, isNotEmpty, reason: action.code);
        expect(action.explication, isNotEmpty, reason: action.code);
      }
    });

    test('les quatre étapes du collecteur sont couvertes', () {
      for (final code in const [
        'demarrer_course',
        'terminer_achats',
        'partir_en_livraison',
        'livrer',
      ]) {
        expect(ActionMission.parCode(code), isNotNull, reason: code);
      }
    });

    test('les deux étapes du chauffeur sont couvertes', () {
      expect(ActionMission.parCode('demarrer'), ActionMission.demarrer);
      expect(ActionMission.parCode('terminer'), ActionMission.terminer);
    });

    test('les transitions réservées à l\'agence ne sont pas proposées', () {
      // Le serveur les refuserait ; les afficher inviterait l'agent à essayer
      // pour rien.
      for (final code in const [
        'affecter_collecteur',
        'enregistrer_paiement',
        'annuler',
        'confirmer',
      ]) {
        expect(ActionMission.parCode(code), isNull, reason: code);
      }
    });

    test('une transition inconnue garde son code plutôt que de disparaître', () {
      // Mieux vaut un bouton mal nommé qu'une action introuvable pour un
      // agent dont l'application n'est pas à jour.
      expect(ActionMission.libelleDe('transition_ajoutee'), 'transition_ajoutee');
    });
  });
}
