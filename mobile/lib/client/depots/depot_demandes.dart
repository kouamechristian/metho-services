import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'package:metho_services_mobile/noyau/api/client_api.dart';
import 'package:metho_services_mobile/client/depots/depot_dossiers.dart';
import 'package:metho_services_mobile/client/modeles/dossier.dart';

/// Dépôt d'une demande, pour les trois pôles.
///
/// ─────────────────────────────────────────────────────────────────────────
///  CE QUE L'APPLICATION N'ENVOIE PAS
///
///  Aucun montant. Ni pour la commande, ni pour le devis, ni pour la
///  location. Le serveur fige le tarif à partir de la formule choisie, et un
///  montant transmis ne serait pas lu.
///
///  Aucun statut non plus : un dossier naît au premier statut de son cycle,
///  et c'est l'agence qui le fait avancer. Une application qui pourrait
///  s'octroyer un véhicule confirmé n'aurait plus rien d'un client.
/// ─────────────────────────────────────────────────────────────────────────
class DepotDemandes {
  const DepotDemandes(this._passerelle);

  final Passerelle _passerelle;

  /// `POST /api/marche/commandes`.
  Future<Dossier> deposerUneCommande({
    required String listeCourses,
    required int budgetConfie,
    required String lieuLivraison,
    required String telephone,
    required int formuleId,
  }) async {
    final reponse = await _passerelle.poster('/api/marche/commandes', corps: {
      'listeCourses': listeCourses.trim(),
      'budgetConfie': budgetConfie,
      'lieuLivraison': lieuLivraison.trim(),
      'telephone': telephone.trim(),
      'formuleId': formuleId,
    });

    return Dossier.depuisCommande(reponse['commande'] as Map<String, dynamic>);
  }

  /// `POST /api/prestations`.
  Future<Dossier> demanderUnePrestation({
    required String type,
    required int formuleId,
    int? dureeSecondes,
    String? lieu,
    DateTime? datePrevue,
  }) async {
    final reponse = await _passerelle.poster('/api/prestations', corps: {
      'type': type,
      'formuleId': formuleId,
      if (dureeSecondes != null && dureeSecondes > 0)
        'dureeSecondes': dureeSecondes,
      if (lieu != null && lieu.trim().isNotEmpty) 'lieu': lieu.trim(),
      if (datePrevue != null) 'datePrevue': datePrevue.toUtc().toIso8601String(),
    });

    return Dossier.depuisPrestation(
        reponse['prestation'] as Map<String, dynamic>);
  }

  /// `POST /api/location/reservations`.
  ///
  /// Peut échouer en **409** si le créneau a été pris entre la recherche et
  /// l'envoi. C'est un cas normal, pas une anomalie : l'écran propose alors
  /// de relancer la recherche.
  Future<Dossier> reserverUnVehicule({
    required int vehiculeId,
    required DateTime du,
    required DateTime au,
    required int formuleId,
    bool avecChauffeur = false,
  }) async {
    final reponse =
        await _passerelle.poster('/api/location/reservations', corps: {
      'vehiculeId': vehiculeId,
      'du': du.toUtc().toIso8601String(),
      'au': au.toUtc().toIso8601String(),
      'formuleId': formuleId,
      'avecChauffeur': avecChauffeur,
    });

    return Dossier.depuisReservation(
        reponse['reservation'] as Map<String, dynamic>);
  }
}

final depotDemandesProvider = Provider<DepotDemandes>(
  (ref) => DepotDemandes(ref.watch(passerelleProvider)),
);

/// À appeler après un dépôt réussi : la liste des dossiers vient de changer,
/// et l'afficher périmée ferait croire que la demande n'est pas passée.
void rafraichirLesDossiers(WidgetRef ref) {
  ref.invalidate(mesDossiersProvider);
}
