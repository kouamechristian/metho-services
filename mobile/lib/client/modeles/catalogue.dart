/// Nature d'une prestation, telle que la publie le catalogue.
class TypePrestation {
  const TypePrestation({
    required this.code,
    required this.libelle,
    this.seDerouleSurPlace = false,
    this.factureeALaDuree = false,
  });

  final String code;
  final String libelle;

  /// La prestation a lieu chez le client : le champ « lieu » devient utile.
  final bool seDerouleSurPlace;

  /// Le tarif dépend de la durée : c'est elle qui déterminera le palier.
  final bool factureeALaDuree;

  factory TypePrestation.depuisJson(Map<String, dynamic> json) => TypePrestation(
        code: json['code'] as String? ?? '',
        libelle: json['libelle'] as String? ?? '',
        seDerouleSurPlace: json['seDerouleSurPlace'] as bool? ?? false,
        factureeALaDuree: json['factureeALaDuree'] as bool? ?? false,
      );

  static List<TypePrestation> listeDepuis(Object? brut) => brut is List
      ? brut
          .whereType<Map<String, dynamic>>()
          .map(TypePrestation.depuisJson)
          .toList()
      : const [];
}

/// Un véhicule du parc, vu par un client.
///
/// Ni photo interne, ni état d'exploitation : le catalogue public ne rend que
/// ce qui aide à choisir.
class Vehicule {
  const Vehicule({
    required this.id,
    required this.immatriculation,
    required this.designation,
    this.categorie,
    this.categorieLibelle,
    this.nombrePlaces,
    this.disponible = true,
  });

  final int id;
  final String immatriculation;

  /// Marque et modèle réunis — « Toyota Hilux ».
  final String designation;

  final String? categorie;
  final String? categorieLibelle;
  final int? nombrePlaces;

  /// État instantané du véhicule. **Ne dit rien de la période demandée** :
  /// c'est la recherche par dates qui répond à cette question.
  final bool disponible;

  factory Vehicule.depuisJson(Map<String, dynamic> json) => Vehicule(
        id: json['id'] as int,
        immatriculation: json['immatriculation'] as String? ?? '',
        designation: json['designation'] as String? ?? '',
        categorie: json['categorie'] as String?,
        categorieLibelle: json['categorieLibelle'] as String?,
        nombrePlaces: json['nombrePlaces'] as int?,
        disponible: json['disponible'] as bool? ?? true,
      );

  static List<Vehicule> listeDepuis(Object? brut) => brut is List
      ? brut.whereType<Map<String, dynamic>>().map(Vehicule.depuisJson).toList()
      : const [];
}

/// Résultat d'une recherche de disponibilité.
///
/// Le nombre de jours vient **du serveur**, pas d'une soustraction locale :
/// la borne de fin est exclue et une location de quelques heures se facture
/// une journée. Le recalculer côté client, c'est accepter que les deux
/// versions divergent.
class Disponibilites {
  const Disponibilites({required this.vehicules, this.nombreDeJours});

  final List<Vehicule> vehicules;
  final int? nombreDeJours;

  bool get estVide => vehicules.isEmpty;

  factory Disponibilites.depuisJson(Map<String, dynamic> json) {
    final periode = json['periode'];

    return Disponibilites(
      vehicules: Vehicule.listeDepuis(json['vehicules']),
      nombreDeJours: periode is Map<String, dynamic>
          ? periode['nombreDeJours'] as int?
          : null,
    );
  }
}
