import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'package:metho_services_mobile/noyau/api/client_api.dart';
import 'package:metho_services_mobile/noyau/api/erreur_api.dart';

/// Enregistrement de l'appareil auprès du serveur, pour les notifications.
///
/// ═════════════════════════════════════════════════════════════════════════
///  LES TROIS MOMENTS OÙ CELA COMPTE
///
///  1. **À la connexion** — le compte doit être joignable sur ce téléphone.
///  2. **Quand Firebase renouvelle le jeton** — il le fait sans prévenir, et
///     l'ancien cesse alors de fonctionner. Sans réenregistrement,
///     l'utilisateur cesse silencieusement de recevoir quoi que ce soit.
///  3. **À la déconnexion** — c'est le plus important. Sans retrait, le
///     prochain utilisateur du même téléphone recevrait les notifications du
///     précédent. Ce n'est pas une gêne : une notification s'affiche sur un
///     écran verrouillé, à la vue de qui passe.
/// ═════════════════════════════════════════════════════════════════════════
class DepotAppareils {
  const DepotAppareils(this._passerelle);

  final Passerelle _passerelle;

  /// `POST /api/moi/appareils`.
  Future<void> enregistrer({
    required String jeton,
    String plateforme = 'android',
    String? modele,
  }) async {
    await _passerelle.poster('/api/moi/appareils', corps: {
      'jeton': jeton,
      'plateforme': plateforme,
      if (modele != null && modele.isNotEmpty) 'modele': modele,
    });
  }

  /// `POST /api/moi/appareils/retrait`.
  ///
  /// Le jeton voyage dans le corps et non dans l'URL : un jeton en clair dans
  /// un chemin se retrouve dans les journaux du serveur web, qui ne sont pas
  /// traités comme des secrets.
  Future<void> retirer(String jeton) async {
    await _passerelle.poster('/api/moi/appareils/retrait', corps: {'jeton': jeton});
  }

  /// Retrait silencieux, pour la déconnexion.
  ///
  /// Une déconnexion ne doit jamais échouer : si le réseau est coupé, on
  /// oublie le jeton localement et le serveur le purgera de lui-même quand
  /// Firebase le déclarera mort. Bloquer l'utilisateur sur un écran de
  /// déconnexion parce qu'un appel a échoué serait absurde.
  Future<void> retirerSansEchouer(String jeton) async {
    try {
      await retirer(jeton);
    } on ErreurApi {
      // Volontairement absorbé.
    }
  }
}

final depotAppareilsProvider = Provider<DepotAppareils>(
  (ref) => DepotAppareils(ref.watch(passerelleProvider)),
);
