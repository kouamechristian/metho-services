import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'package:metho_services_mobile/noyau/api/client_api.dart';
import 'package:metho_services_mobile/client/modeles/paiement.dart';

/// Initiation et suivi des règlements mobile money.
class DepotPaiements {
  const DepotPaiements(this._passerelle);

  final Passerelle _passerelle;

  /// `POST /api/paiements/initier`.
  ///
  /// Rend un règlement **en attente**, porteur d'une `urlPaiement` : c'est la
  /// page de l'opérateur où le client confirme. Rien n'est encaissé tant que
  /// l'opérateur ne l'a pas notifié au serveur.
  Future<Paiement> initier({
    required String pole,
    required int dossierId,
    required int montant,
    required MoyenPaiement moyen,
    required String telephone,
    String type = 'acompte',
  }) async {
    final reponse = await _passerelle.poster('/api/paiements/initier', corps: {
      'pole': pole,
      'dossierId': dossierId,
      'montant': montant,
      'moyen': moyen.code,
      'type': type,
      'telephone': telephone.trim(),
    });

    return Paiement.depuisJson(reponse['paiement'] as Map<String, dynamic>);
  }

  /// `GET /api/paiements/{id}` — état enregistré du règlement.
  ///
  /// Avec [rafraichir], le serveur interroge l'opérateur au lieu de lire ce
  /// qu'il a en base. C'est plus lent et cela consomme un appel chez
  /// l'opérateur : à réserver aux moments où l'on attend vraiment une issue.
  Future<Paiement> statut(int id, {bool rafraichir = false}) async {
    final reponse = await _passerelle.obtenir(
      '/api/paiements/$id',
      parametres: rafraichir ? {'rafraichir': 'true'} : null,
    );

    return Paiement.depuisJson(reponse['paiement'] as Map<String, dynamic>);
  }

  /// `GET /api/paiements/dossier/{pole}/{id}` — solde et règlements passés.
  Future<SituationReglement> situationDuDossier({
    required String pole,
    required int dossierId,
  }) async {
    return SituationReglement.depuisJson(
      await _passerelle.obtenir('/api/paiements/dossier/$pole/$dossierId'),
    );
  }
}

final depotPaiementsProvider = Provider<DepotPaiements>(
  (ref) => DepotPaiements(ref.watch(passerelleProvider)),
);

/// Clé d'un dossier, pour les providers indexés.
class CleDossier {
  const CleDossier(this.pole, this.id);

  final String pole;
  final int id;

  @override
  bool operator ==(Object other) =>
      other is CleDossier && other.pole == pole && other.id == id;

  @override
  int get hashCode => Object.hash(pole, id);
}

final situationReglementProvider =
    FutureProvider.family<SituationReglement, CleDossier>(
  (ref, cle) => ref
      .watch(depotPaiementsProvider)
      .situationDuDossier(pole: cle.pole, dossierId: cle.id),
);

/// Attente de l'issue d'un règlement.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI INTERROGER, ALORS QUE L'OPÉRATEUR NOTIFIE LE SERVEUR
///
///  Le webhook de l'opérateur arrive sur le serveur, pas sur le téléphone.
///  L'application ne peut donc l'apprendre qu'en demandant.
///
///  Les premières secondes sont les plus utiles : un paiement Wave aboutit
///  souvent en moins de dix secondes. L'intervalle s'allonge ensuite, pour ne
///  pas marteler l'API pendant qu'un client cherche son téléphone.
///
///  Au bout de [dureeMaximaleAttente], on cesse : le règlement reste « en
///  attente » côté serveur et le webhook finira par trancher. L'écran le dit
///  plutôt que de tourner indéfiniment.
/// ─────────────────────────────────────────────────────────────────────────
final attenteReglementProvider =
    StreamProvider.autoDispose.family<Paiement, int>((ref, id) async* {
  final depot = ref.watch(depotPaiementsProvider);
  final debut = DateTime.now();

  // Même raison que pour le suivi de commande : le Ref d'un StreamProvider
  // n'expose pas `mounted`. Sans ce drapeau, l'attente survivrait à l'écran.
  var actif = true;
  ref.onDispose(() => actif = false);

  var tour = 0;

  while (true) {
    // Le premier tour interroge l'état enregistré ; les suivants demandent au
    // serveur d'aller voir chez l'opérateur.
    final paiement = await depot.statut(id, rafraichir: tour > 0);
    yield paiement;

    if (paiement.estResolu) return;
    if (DateTime.now().difference(debut) > dureeMaximaleAttente) return;

    await Future<void>.delayed(_intervalle(tour));

    if (!actif) return;

    tour++;
  }
});

/// Court au début, plus espacé ensuite.
Duration _intervalle(int tour) => switch (tour) {
      < 4 => const Duration(seconds: 3),
      < 10 => const Duration(seconds: 6),
      _ => const Duration(seconds: 12),
    };

/// Au-delà, l'application cesse d'attendre et invite à revenir plus tard.
const Duration dureeMaximaleAttente = Duration(minutes: 3);
