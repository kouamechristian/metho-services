import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'package:metho_services_mobile/noyau/api/client_api.dart';
import 'package:metho_services_mobile/client/modeles/catalogue.dart';
import 'package:metho_services_mobile/client/modeles/formule.dart';

/// Le catalogue public : formules, natures de prestation, parc.
///
/// Ces endpoints ne demandent pas de jeton (l'intercepteur les traite comme
/// publics). Un visiteur peut donc consulter les tarifs avant de créer un
/// compte — ce qui est le but.
class DepotCatalogue {
  const DepotCatalogue(this._passerelle);

  final Passerelle _passerelle;

  /// `GET /api/catalogue/formules?pole=` — les formules actives d'un pôle.
  Future<List<Formule>> formules(String pole) async {
    final reponse = await _passerelle.obtenir(
      '/api/catalogue/formules',
      parametres: {'pole': pole},
    );

    return Formule.listeDepuis(reponse['formules']);
  }

  /// `GET /api/catalogue/prestations` — natures et formules, en un appel.
  Future<({List<TypePrestation> types, List<Formule> formules})>
      catalogueDesPrestations() async {
    final reponse = await _passerelle.obtenir('/api/catalogue/prestations');

    return (
      types: TypePrestation.listeDepuis(reponse['types']),
      formules: Formule.listeDepuis(reponse['formules']),
    );
  }

  /// `GET /api/catalogue/vehicules?du=&au=` — recherche de disponibilité.
  ///
  /// Sans bornes, l'endpoint rend le parc entier ; avec, il ne rend que les
  /// véhicules libres **sur toute la période**. La question « qu'est-ce qui
  /// est disponible ? » n'a pas de réponse hors d'un créneau.
  Future<Disponibilites> vehiculesLibres({
    required DateTime du,
    required DateTime au,
    String? categorie,
    int? places,
  }) async {
    final reponse = await _passerelle.obtenir(
      '/api/catalogue/vehicules',
      parametres: {
        'du': du.toUtc().toIso8601String(),
        'au': au.toUtc().toIso8601String(),
        'categorie': ?categorie,
        if (places != null && places > 0) 'places': places,
      },
    );

    return Disponibilites.depuisJson(reponse);
  }
}

final depotCatalogueProvider = Provider<DepotCatalogue>(
  (ref) => DepotCatalogue(ref.watch(passerelleProvider)),
);

/// Formules d'un pôle. `family` : une entrée de cache par pôle, et non un
/// seul provider qu'on rechargerait à chaque changement d'écran.
final formulesProvider = FutureProvider.family<List<Formule>, String>(
  (ref, pole) => ref.watch(depotCatalogueProvider).formules(pole),
);

final cataloguePrestationsProvider = FutureProvider<
    ({List<TypePrestation> types, List<Formule> formules})>(
  (ref) => ref.watch(depotCatalogueProvider).catalogueDesPrestations(),
);

/// Critères d'une recherche de véhicules.
class RechercheVehicules {
  const RechercheVehicules({
    required this.du,
    required this.au,
    this.categorie,
    this.places,
  });

  final DateTime du;
  final DateTime au;
  final String? categorie;
  final int? places;

  // Égalité de valeur : sans elle, `family` créerait un provider par instance
  // et relancerait la recherche à chaque reconstruction du widget.
  @override
  bool operator ==(Object other) =>
      other is RechercheVehicules &&
      other.du == du &&
      other.au == au &&
      other.categorie == categorie &&
      other.places == places;

  @override
  int get hashCode => Object.hash(du, au, categorie, places);
}

final vehiculesLibresProvider =
    FutureProvider.family<Disponibilites, RechercheVehicules>(
  (ref, criteres) => ref.watch(depotCatalogueProvider).vehiculesLibres(
        du: criteres.du,
        au: criteres.au,
        categorie: criteres.categorie,
        places: criteres.places,
      ),
);
