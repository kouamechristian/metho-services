/// Une formule du catalogue — c'est elle qui fixe le prix.
///
/// L'API impose un `formuleId` sur toute demande : le montant n'est jamais
/// transmis par l'application, il est **figé côté serveur** à partir de la
/// formule choisie. Un montant envoyé dans la requête ne serait même pas lu
/// (voir docs/api.md).
class Formule {
  const Formule({
    required this.id,
    required this.libelle,
    required this.pole,
    required this.montant,
    this.typeTarif,
    this.typeTarifLibelle,
    this.description,
    this.paliers = const [],
  });

  final int id;
  final String libelle;
  final String? pole;

  /// Montant de base, en francs CFA.
  final int montant;

  /// `forfait`, `par_jour`, `par_palier`… — décide de la façon dont le
  /// montant se combine à la durée.
  final String? typeTarif;
  final String? typeTarifLibelle;

  final String? description;

  /// Paliers actifs, pour les formules facturées à la valeur.
  final List<Palier> paliers;

  bool get aDesPaliers => paliers.isNotEmpty;

  /// Le tarif se multiplie-t-il par le nombre de jours ?
  ///
  /// Sert à annoncer un ordre de grandeur avant validation. Le montant qui
  /// fait foi reste celui que le serveur calcule.
  bool get estParJour => typeTarif == 'par_jour';

  /// Estimation affichable pour une durée donnée.
  ///
  /// **Une estimation, pas un prix.** Le récapitulatif le dit explicitement :
  /// recalculer côté client ce que le serveur figera de son côté, c'est
  /// accepter que les deux divergent un jour. Autant l'annoncer.
  int estimationPour({int jours = 1, int? valeur}) {
    if (valeur != null && aDesPaliers) {
      for (final palier in paliers) {
        if (palier.couvre(valeur)) return palier.montant;
      }
    }

    return estParJour ? montant * (jours < 1 ? 1 : jours) : montant;
  }

  factory Formule.depuisJson(Map<String, dynamic> json) => Formule(
        id: json['id'] as int,
        libelle: json['libelle'] as String? ?? '',
        pole: json['pole'] as String?,
        montant: json['montant'] as int? ?? 0,
        typeTarif: json['typeTarif'] as String?,
        typeTarifLibelle: json['typeTarifLibelle'] as String?,
        description: json['description'] as String?,
        paliers: json['paliers'] is List
            ? (json['paliers'] as List)
                .whereType<Map<String, dynamic>>()
                .map(Palier.depuisJson)
                .toList()
            : const [],
      );

  static List<Formule> listeDepuis(Object? brut) => brut is List
      ? brut.whereType<Map<String, dynamic>>().map(Formule.depuisJson).toList()
      : const [];
}

class Palier {
  const Palier({
    required this.id,
    required this.libelle,
    required this.montant,
    this.valeurMin,
    this.valeurMax,
  });

  final int id;
  final String libelle;
  final int montant;
  final int? valeurMin;
  final int? valeurMax;

  /// Une borne absente signifie « sans limite de ce côté » : c'est ainsi que
  /// se termine une grille, sans plafond arbitraire.
  bool couvre(int valeur) =>
      (valeurMin == null || valeur >= valeurMin!) &&
      (valeurMax == null || valeur <= valeurMax!);

  factory Palier.depuisJson(Map<String, dynamic> json) => Palier(
        id: json['id'] as int,
        libelle: json['libelle'] as String? ?? '',
        montant: json['montant'] as int? ?? 0,
        valeurMin: json['valeurMin'] as int?,
        valeurMax: json['valeurMax'] as int?,
      );
}
