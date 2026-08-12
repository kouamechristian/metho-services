import 'package:cross_file/cross_file.dart';
import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'package:metho_services_mobile/noyau/api/client_api.dart';
import 'package:metho_services_mobile/noyau/api/erreur_api.dart';
import 'package:metho_services_mobile/noyau/modeles/commande.dart';
import 'package:metho_services_mobile/collecteur/modeles/mission.dart';

/// Ce que l'agent peut faire depuis le terrain.
///
/// Toutes les routes sont sous `/api/agent` et exigent que la mission lui soit
/// **affectée** : le serveur le vérifie à chaque appel (`exigerLAffectation`).
/// L'application n'a donc pas à filtrer par prudence — mais elle n'affiche que
/// ce qui est affecté, pour ne pas proposer des actions vouées au 403.
class DepotAgent {
  const DepotAgent(this._passerelle, this._dio);

  final Passerelle _passerelle;

  /// Client brut, pour l'envoi de fichier : la passerelle ne sait poster que
  /// du JSON, et un multipart n'en est pas.
  final Dio _dio;

  /// `GET /api/agent/missions` — commandes, prestations et courses affectées.
  Future<List<Mission>> missions() async {
    return Mission.toutesDe(await _passerelle.obtenir('/api/agent/missions'));
  }

  /// `GET /api/agent/commandes/{id}` — détail et transitions ouvertes.
  Future<({CommandeDetail commande, List<String> transitions})> commande(
    int id,
  ) async {
    final reponse = await _passerelle.obtenir('/api/agent/commandes/$id');

    return (
      commande:
          CommandeDetail.depuisJson(reponse['commande'] as Map<String, dynamic>),
      transitions: _transitions(reponse['transitions']),
    );
  }

  /// `POST /api/agent/commandes/{id}/depenses`.
  ///
  /// Rend la dépense créée **et** le bilan financier recalculé : c'est ce qui
  /// permet à la monnaie à rendre de se mettre à jour sans second appel.
  Future<({DepenseCommande depense, FinancesCommande finances})> saisirDepense({
    required int commandeId,
    required String libelle,
    required int montant,
  }) async {
    final reponse = await _passerelle.poster(
      '/api/agent/commandes/$commandeId/depenses',
      corps: {'libelle': libelle.trim(), 'montant': montant},
    );

    return (
      depense:
          DepenseCommande.depuisJson(reponse['depense'] as Map<String, dynamic>),
      finances: reponse['finances'] is Map<String, dynamic>
          ? FinancesCommande.depuisJson(
              reponse['finances'] as Map<String, dynamic>)
          : const FinancesCommande(),
    );
  }

  /// `POST /api/agent/depenses/{id}/justificatif` — envoi de la photo du reçu.
  ///
  /// Multipart, clé `fichier`. Le serveur vérifie le type **réellement
  /// détecté** et non l'extension : une image renommée en `.jpg` serait
  /// refusée. Il applique aussi un plafond de 8 Mo, d'où la compression à la
  /// prise de vue (voir `ecrans/agent/depenses.dart`).
  ///
  /// La photo est un [XFile] et non un `File` : sur le web il n'y a pas de
  /// système de fichiers à ouvrir par chemin, seulement des octets en mémoire.
  /// Les lire nous-mêmes est le seul geste que les deux plateformes partagent
  /// — et le plafond de 8 Mo garantit que cela reste sans conséquence.
  Future<DepenseCommande> envoyerJustificatif({
    required int depenseId,
    required XFile photo,
  }) async {
    final corps = FormData.fromMap({
      'fichier': MultipartFile.fromBytes(
        await photo.readAsBytes(),
        filename: photo.name,
      ),
    });

    try {
      final reponse = await _dio.post<dynamic>(
        '/api/agent/depenses/$depenseId/justificatif',
        data: corps,
        // Dio pose de lui-même la frontière multipart ; imposer
        // `application/json` par défaut ferait refuser la requête.
        options: Options(contentType: 'multipart/form-data'),
      );

      final donnees = reponse.data;

      if (donnees is! Map<String, dynamic>) {
        throw ErreurApi(message: 'Réponse inattendue du serveur.');
      }

      return DepenseCommande.depuisJson(
          donnees['depense'] as Map<String, dynamic>);
    } on DioException catch (echec) {
      throw ErreurApi.depuisDio(echec);
    }
  }

  /// `POST /api/agent/commandes/{id}/transitions/{transition}`.
  ///
  /// Un 409 signale une transition impossible depuis le statut courant — deux
  /// agents sur le même dossier, ou un écran resté ouvert trop longtemps.
  Future<CommandeDetail> avancerLaCommande({
    required int commandeId,
    required String transition,
  }) async {
    final reponse = await _passerelle.poster(
      '/api/agent/commandes/$commandeId/transitions/$transition',
    );

    return CommandeDetail.depuisJson(
        reponse['commande'] as Map<String, dynamic>);
  }

  /// `POST /api/agent/courses/{id}/transitions/{transition}`.
  Future<CourseDetail> avancerLaCourse({
    required int courseId,
    required String transition,
  }) async {
    final reponse = await _passerelle.poster(
      '/api/agent/courses/$courseId/transitions/$transition',
    );

    return CourseDetail.depuisJson(
        reponse['reservation'] as Map<String, dynamic>);
  }

  static List<String> _transitions(Object? brut) =>
      brut is List ? brut.whereType<String>().toList() : const [];
}

final depotAgentProvider = Provider<DepotAgent>(
  (ref) => DepotAgent(ref.watch(passerelleProvider), ref.watch(dioProvider)),
);

final missionsProvider = FutureProvider<List<Mission>>(
  (ref) => ref.watch(depotAgentProvider).missions(),
);

final missionMarcheProvider = FutureProvider.family<
    ({CommandeDetail commande, List<String> transitions}), int>(
  (ref, id) => ref.watch(depotAgentProvider).commande(id),
);
