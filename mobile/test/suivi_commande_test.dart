import 'package:flutter_test/flutter_test.dart';
import 'package:metho_services_mobile/noyau/modeles/commande.dart';
import 'package:metho_services_mobile/client/notifications/service_notifications.dart';

/// Le cycle de vie d'une commande, et ce que l'application en déduit.
void main() {
  group('Lecture des étapes', () {
    test('les sept étapes du parcours sont reconnues', () {
      const codes = [
        'nouvelle',
        'payee',
        'affectee',
        'en_course',
        'achats_termines',
        'en_livraison',
        'livree',
      ];

      for (final code in codes) {
        expect(EtapeCommande.parCode(code).code, code);
      }
    });

    test("l'annulation est reconnue mais reste hors du parcours", () {
      expect(EtapeCommande.parCode('annulee'), EtapeCommande.annulee);
      expect(EtapeCommande.parcours, isNot(contains(EtapeCommande.annulee)));
    });

    test('un statut inconnu retombe sur « nouvelle » sans lever', () {
      // Un statut ajouté côté serveur ne doit pas faire tomber l'écran de
      // suivi d'un client dont l'application n'est pas à jour.
      expect(EtapeCommande.parCode('etape_inventee'), EtapeCommande.nouvelle);
      expect(EtapeCommande.parCode(null), EtapeCommande.nouvelle);
    });

    test('chaque étape porte une explication en langage de client', () {
      for (final etape in EtapeCommande.values) {
        // « Affectée » ne veut rien dire pour qui n'a pas le vocabulaire de
        // l'agence : la frise affiche l'explication sous le libellé.
        expect(etape.explication, isNotEmpty, reason: etape.code);
        expect(etape.explication, isNot(equals(etape.libelle)));
      }
    });
  });

  group('Avancement', () {
    test('les étapes déjà franchies sont marquées comme telles', () {
      const courante = EtapeCommande.enCourse;

      expect(EtapeCommande.nouvelle.estAtteinteDepuis(courante), isTrue);
      expect(EtapeCommande.payee.estAtteinteDepuis(courante), isTrue);
      expect(EtapeCommande.affectee.estAtteinteDepuis(courante), isTrue);
      expect(EtapeCommande.enCourse.estAtteinteDepuis(courante), isTrue);
    });

    test('les étapes à venir ne le sont pas', () {
      const courante = EtapeCommande.enCourse;

      expect(EtapeCommande.achatsTermines.estAtteinteDepuis(courante), isFalse);
      expect(EtapeCommande.enLivraison.estAtteinteDepuis(courante), isFalse);
      expect(EtapeCommande.livree.estAtteinteDepuis(courante), isFalse);
    });

    test('une commande annulée ne franchit plus rien', () {
      // La frise cède la place à un bandeau d'annulation : marquer des étapes
      // comme franchies laisserait croire que la course a eu lieu.
      for (final etape in EtapeCommande.parcours) {
        expect(etape.estAtteinteDepuis(EtapeCommande.annulee), isFalse);
      }
    });

    test('seules « livrée » et « annulée » sont finales', () {
      // C'est ce qui arrête le sondage : une commande finale ne bougera plus.
      expect(EtapeCommande.livree.estFinale, isTrue);
      expect(EtapeCommande.annulee.estFinale, isTrue);
      expect(EtapeCommande.enLivraison.estFinale, isFalse);
      expect(EtapeCommande.nouvelle.estFinale, isFalse);
    });
  });

  group('Projection du détail', () {
    Map<String, dynamic> reponse({
      String statut = 'en_course',
      Map<String, dynamic>? finances,
      Object? collecteur,
      List<Object>? depenses,
    }) =>
        {
          'id': 42,
          'pole': 'marche',
          'statut': statut,
          'statutLibelle': 'En course',
          'listeCourses': 'Riz 25 kg',
          'budgetConfie': 25000,
          'fraisService': 2000,
          'lieuLivraison': 'Cocody',
          'telephone': '0700000000',
          'dateCommande': '2026-08-02T10:00:00+00:00',
          'collecteur': collecteur,
          'finances': ?finances,
          'depenses': ?depenses,
        };

    test('les champs essentiels sont lus', () {
      final commande = CommandeDetail.depuisJson(reponse());

      expect(commande.id, 42);
      expect(commande.etape, EtapeCommande.enCourse);
      expect(commande.budgetConfie, 25000);
      expect(commande.fraisService, 2000);
      expect(commande.dateCommande, isNotNull);
    });

    test('le collecteur est extrait de son objet imbriqué', () {
      final commande = CommandeDetail.depuisJson(
        reponse(collecteur: const {'id': 3, 'nomComplet': 'Koffi N.'}),
      );

      expect(commande.collecteur, 'Koffi N.');
    });

    test('un collecteur absent ne fait pas tomber la lecture', () {
      expect(CommandeDetail.depuisJson(reponse()).collecteur, isNull);
    });

    test('le bilan financier est lu quand il est présent', () {
      final commande = CommandeDetail.depuisJson(reponse(finances: const {
        'budgetConfie': 25000,
        'totalDepenses': 19000,
        'monnaieARendre': 6000,
        'depassement': 0,
        'fraisService': 2000,
        'coutTotalPourClient': 21000,
      }));

      expect(commande.finances!.monnaieARendre, 6000);
      expect(commande.finances!.budgetDepasse, isFalse);
    });

    test('un dépassement de budget est signalé', () {
      final commande = CommandeDetail.depuisJson(reponse(finances: const {
        'budgetConfie': 25000,
        'totalDepenses': 28000,
        'monnaieARendre': 0,
        'depassement': 3000,
        'fraisService': 2000,
      }));

      expect(commande.finances!.budgetDepasse, isTrue);
      expect(commande.finances!.depassement, 3000);
    });

    test('les dépenses distinguent celles qui portent un reçu', () {
      final commande = CommandeDetail.depuisJson(reponse(depenses: const [
        {'id': 1, 'libelle': 'Riz', 'montant': 12000, 'justificatif': true},
        {'id': 2, 'libelle': 'Huile', 'montant': 7000, 'justificatif': false},
      ]));

      expect(commande.depenses, hasLength(2));
      expect(commande.depenses.first.justificatif, isTrue);
      expect(commande.depenses.last.justificatif, isFalse);
    });

    test('une commande nouvelle attend un règlement, pas une commande avancée',
        () {
      expect(
        CommandeDetail.depuisJson(reponse(statut: 'nouvelle')).attendUnReglement,
        isTrue,
      );
      expect(
        CommandeDetail.depuisJson(reponse(statut: 'en_course')).attendUnReglement,
        isFalse,
      );
      expect(
        CommandeDetail.depuisJson(reponse(statut: 'annulee')).attendUnReglement,
        isFalse,
      );
    });
  });

  group('Mémoire des étapes annoncées', () {
    late MemoireDesEtapes memoire;

    setUp(() => memoire = MemoireDesEtapes());

    test("la première lecture d'une commande n'annonce rien", () {
      // À l'ouverture de l'écran, l'étape courante n'est pas une nouvelle :
      // annoncer « en livraison » au moment où l'écran le montre n'apprend rien.
      expect(memoire.signaler(42, EtapeCommande.enCourse), isFalse);
    });

    test('un changement est annoncé', () {
      memoire.signaler(42, EtapeCommande.affectee);

      expect(memoire.signaler(42, EtapeCommande.enCourse), isTrue);
    });

    test('la même étape relue n\'est pas réannoncée', () {
      memoire.signaler(42, EtapeCommande.enCourse);

      // Le suivi réinterroge toutes les vingt secondes et rend la même étape :
      // sans mémoire, l'utilisateur recevrait trois notifications par minute.
      expect(memoire.signaler(42, EtapeCommande.enCourse), isFalse);
      expect(memoire.signaler(42, EtapeCommande.enCourse), isFalse);
    });

    test('deux commandes sont suivies indépendamment', () {
      memoire.signaler(1, EtapeCommande.affectee);
      memoire.signaler(2, EtapeCommande.nouvelle);

      expect(memoire.signaler(1, EtapeCommande.enCourse), isTrue);
      expect(memoire.signaler(2, EtapeCommande.nouvelle), isFalse);
    });

    test('un retour en arrière est également annoncé', () {
      // Un statut qui recule est anormal, mais s'il arrive, mieux vaut le
      // montrer que le taire : l'utilisateur verra que quelque chose cloche.
      memoire.signaler(42, EtapeCommande.enLivraison);

      expect(memoire.signaler(42, EtapeCommande.enCourse), isTrue);
    });
  });
}
