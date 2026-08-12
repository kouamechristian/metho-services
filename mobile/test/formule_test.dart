import 'package:flutter_test/flutter_test.dart';
import 'package:metho_services_mobile/client/modeles/formule.dart';

/// L'estimation de prix affichée avant validation.
///
/// ─────────────────────────────────────────────────────────────────────────
///  CE QU'ELLE EST, ET CE QU'ELLE N'EST PAS
///
///  C'est une **estimation**, calculée pour que l'utilisateur sache à quoi
///  s'attendre avant d'envoyer. Le montant qui fait foi est celui que le
///  serveur fige à partir de la formule (voir docs/tarification.md).
///
///  Les deux doivent néanmoins concorder : une estimation fausse, c'est un
///  client qui découvre un autre prix sur son devis. D'où ces tests.
/// ─────────────────────────────────────────────────────────────────────────
void main() {
  Formule forfait(int montant) => Formule(
        id: 1,
        libelle: 'Forfait',
        pole: 'marche',
        montant: montant,
        typeTarif: 'forfait',
      );

  Formule parJour(int montant) => Formule(
        id: 2,
        libelle: 'Location journalière',
        pole: 'location',
        montant: montant,
        typeTarif: 'par_jour',
      );

  Formule aPaliers(List<Palier> paliers) => Formule(
        id: 3,
        libelle: 'Montage vidéo',
        pole: 'prestation',
        montant: 50000,
        typeTarif: 'par_palier',
        paliers: paliers,
      );

  group('Forfait', () {
    test('le montant ne dépend pas de la durée', () {
      final formule = forfait(2000);

      expect(formule.estimationPour(), 2000);
      expect(formule.estimationPour(jours: 7), 2000);
    });
  });

  group('Tarif journalier', () {
    test('le montant se multiplie par le nombre de jours', () {
      expect(parJour(30000).estimationPour(jours: 3), 90000);
    });

    test('une durée nulle ou négative compte pour une journée', () {
      // La borne de fin étant exclue, une location de quelques heures peut
      // donner zéro jour au calcul naïf. Elle se facture pourtant une journée.
      expect(parJour(30000).estimationPour(jours: 0), 30000);
      expect(parJour(30000).estimationPour(jours: -1), 30000);
    });

    test('le type de tarif est reconnu', () {
      expect(parJour(30000).estParJour, isTrue);
      expect(forfait(2000).estParJour, isFalse);
    });
  });

  group('Paliers', () {
    final grille = aPaliers(const [
      Palier(id: 1, libelle: 'Jusqu\'à 1 h', montant: 75000, valeurMax: 3600),
      Palier(
          id: 2,
          libelle: 'De 1 h à 3 h',
          montant: 120000,
          valeurMin: 3601,
          valeurMax: 10800),
      Palier(id: 3, libelle: 'Au-delà de 3 h', montant: 200000, valeurMin: 10801),
    ]);

    test('la valeur détermine le palier appliqué', () {
      expect(grille.estimationPour(valeur: 1800), 75000);
      expect(grille.estimationPour(valeur: 7200), 120000);
      expect(grille.estimationPour(valeur: 36000), 200000);
    });

    test('les bornes sont inclusives des deux côtés', () {
      expect(grille.estimationPour(valeur: 3600), 75000);
      expect(grille.estimationPour(valeur: 3601), 120000);
      expect(grille.estimationPour(valeur: 10800), 120000);
    });

    test('une borne absente signifie « sans limite de ce côté »', () {
      // C'est ainsi que se termine une grille : sans plafond arbitraire.
      expect(grille.estimationPour(valeur: 999999), 200000);
    });

    test('sans valeur mesurée, le montant de base s\'applique', () {
      expect(grille.estimationPour(), 50000);
    });

    test('une valeur que nul palier ne couvre retombe sur le montant de base', () {
      final trouee = aPaliers(const [
        Palier(id: 1, libelle: 'Court', montant: 10000, valeurMax: 100),
        Palier(id: 2, libelle: 'Long', montant: 30000, valeurMin: 500),
      ]);

      // Mieux vaut annoncer le montant de base qu'un zéro : un prix nul
      // affiché avant validation se lit comme « gratuit ».
      expect(trouee.estimationPour(valeur: 300), 50000);
    });
  });

  group('Lecture du catalogue', () {
    test('une formule se projette depuis la réponse de l\'API', () {
      final formule = Formule.depuisJson(const {
        'id': 7,
        'libelle': 'Frais de service standard',
        'pole': 'marche',
        'typeTarif': 'forfait',
        'typeTarifLibelle': 'Forfait',
        'montant': 2000,
        'devise': 'XOF',
        'description': 'Course simple',
        'paliers': [],
      });

      expect(formule.id, 7);
      expect(formule.montant, 2000);
      expect(formule.aDesPaliers, isFalse);
    });

    test('les paliers sont lus et restent ordonnés', () {
      final formule = Formule.depuisJson(const {
        'id': 8,
        'libelle': 'À paliers',
        'montant': 1000,
        'paliers': [
          {'id': 1, 'libelle': 'A', 'montant': 500, 'valeurMax': 10},
          {'id': 2, 'libelle': 'B', 'montant': 900, 'valeurMin': 11},
        ],
      });

      expect(formule.paliers, hasLength(2));
      expect(formule.paliers.first.libelle, 'A');
    });

    test('un champ manquant ne fait pas tomber la lecture', () {
      final formule = Formule.depuisJson(const {'id': 9});

      expect(formule.libelle, '');
      expect(formule.montant, 0);
      expect(formule.paliers, isEmpty);
    });

    test('une liste absente donne une liste vide, jamais null', () {
      expect(Formule.listeDepuis(null), isEmpty);
      expect(Formule.listeDepuis('pas une liste'), isEmpty);
    });
  });
}
