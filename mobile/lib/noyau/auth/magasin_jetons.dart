import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import 'package:metho_services_mobile/noyau/auth/jetons.dart';

/// Conservation des jetons entre deux lancements.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI LE STOCKAGE SÉCURISÉ, ET NON `SharedPreferences`
///
///  `SharedPreferences` écrit un XML en clair dans le bac de l'application.
///  Sur un téléphone rooté — ou simplement via une sauvegarde ADB —, le jeton
///  de renouvellement s'y lit tel quel, et il vaut trente jours d'accès au
///  compte.
///
///  `flutter_secure_storage` s'appuie sur le **Keystore Android** : la clé qui
///  chiffre les valeurs ne quitte jamais le matériel, et une sauvegarde ne la
///  contient pas.
/// ─────────────────────────────────────────────────────────────────────────
class MagasinJetons {
  MagasinJetons(this._coffre);

  final FlutterSecureStorage _coffre;

  static const _cleAcces = 'jeton_acces';
  static const _cleRenouvellement = 'jeton_renouvellement';

  Future<Jetons?> lire() async {
    final acces = await _coffre.read(key: _cleAcces);
    final renouvellement = await _coffre.read(key: _cleRenouvellement);

    // Un seul des deux ne sert à rien : sans jeton de renouvellement, la
    // session mourra dans un quart d'heure sans possibilité de la prolonger.
    if (acces == null || renouvellement == null) return null;

    return Jetons(acces: acces, renouvellement: renouvellement);
  }

  Future<void> ecrire(Jetons jetons) async {
    await _coffre.write(key: _cleAcces, value: jetons.acces);
    await _coffre.write(key: _cleRenouvellement, value: jetons.renouvellement);
  }

  Future<void> effacer() async {
    await _coffre.delete(key: _cleAcces);
    await _coffre.delete(key: _cleRenouvellement);
  }
}

/// Le coffre, monté sur les protections matérielles d'Android.
///
/// Les options par défaut de la version 10 conviennent telles quelles :
///
///  • la clé de chiffrement est scellée dans le **Keystore** par
///    `RSA_ECB_OAEPwithSHA_256andMGF1Padding` ;
///  • les valeurs sont chiffrées en **AES-GCM**, qui authentifie en plus de
///    chiffrer — un octet modifié dans le stockage est détecté, là où
///    l'AES-CBC des versions antérieures se laissait altérer en silence.
///
/// `encryptedSharedPreferences: true` n'est plus posé : le paramètre est
/// déprécié depuis que Google a abandonné Jetpack Security, et il est
/// désormais ignoré. Les données déjà écrites migrent seules au premier accès.
final coffreProvider = Provider<FlutterSecureStorage>((ref) {
  return const FlutterSecureStorage(
    aOptions: AndroidOptions(
      // Une clé Keystore devenue illisible — restauration sur un autre
      // appareil, réinitialisation du verrouillage d'écran — rend le coffre
      // définitivement muet. Mieux vaut repartir d'un coffre vide, donc d'une
      // reconnexion, que d'une application qui refuse de démarrer.
      resetOnError: true,
    ),
  );
});

final magasinJetonsProvider = Provider<MagasinJetons>(
  (ref) => MagasinJetons(ref.watch(coffreProvider)),
);
