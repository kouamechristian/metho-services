import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'package:metho_services_mobile/noyau/api/client_api.dart';
import 'package:metho_services_mobile/client/modeles/dossier.dart';

/// Les listes de dossiers, côté client et côté agent.
class DepotDossiers {
  const DepotDossiers(this._passerelle);

  final Passerelle _passerelle;

  /// `GET /api/moi/dossiers` — les dossiers du compte connecté.
  Future<List<Dossier>> mesDossiers() async {
    return Dossier.toutesDe(await _passerelle.obtenir('/api/moi/dossiers'));
  }

  /// `GET /api/agent/missions` — ce qui est affecté à l'agent, en cours.
  Future<List<Dossier>> mesMissions() async {
    return Dossier.toutesDe(await _passerelle.obtenir('/api/agent/missions'));
  }
}

final depotDossiersProvider = Provider<DepotDossiers>(
  (ref) => DepotDossiers(ref.watch(passerelleProvider)),
);

/// Dossiers du client connecté.
///
/// `FutureProvider` porte à lui seul les trois états — chargement, données,
/// erreur — et `ref.invalidate()` suffit à rejouer l'appel : c'est ce qui
/// branche le « tirer pour rafraîchir » sans écrire une ligne d'état.
final mesDossiersProvider = FutureProvider<List<Dossier>>(
  (ref) => ref.watch(depotDossiersProvider).mesDossiers(),
);

final mesMissionsProvider = FutureProvider<List<Dossier>>(
  (ref) => ref.watch(depotDossiersProvider).mesMissions(),
);
