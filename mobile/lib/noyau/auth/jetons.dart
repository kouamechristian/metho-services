import 'dart:convert';

/// Le couple de jetons délivré par l'API.
///
/// Les deux ne jouent pas le même rôle et n'ont pas la même durée (voir
/// docs/api.md) : le jeton d'accès vit 15 minutes et ne se révoque pas, le
/// jeton de renouvellement vit 30 jours et se révoque — c'est lui qu'on
/// supprime quand un appareil est perdu.
class Jetons {
  const Jetons({required this.acces, required this.renouvellement});

  final String acces;
  final String renouvellement;

  factory Jetons.depuisJson(Map<String, dynamic> json) => Jetons(
        acces: json['token'] as String,
        renouvellement: json['refresh_token'] as String,
      );

  /// Périmètres portés par le jeton d'accès (`client`, `agent`).
  ///
  /// Lus dans la charge utile plutôt que demandés au serveur : `/api/moi` les
  /// rend aussi, mais l'application doit pouvoir décider quel écran ouvrir
  /// **avant** d'avoir fait le moindre appel.
  List<String> get scopes {
    final valeur = chargeUtile['scopes'];

    return valeur is List ? valeur.whereType<String>().toList() : const [];
  }

  String? get nomComplet => chargeUtile['nomComplet'] as String?;

  /// Instant d'expiration, d'après la revendication `exp`.
  DateTime? get expireLe {
    final exp = chargeUtile['exp'];

    return exp is int
        ? DateTime.fromMillisecondsSinceEpoch(exp * 1000, isUtc: true)
        : null;
  }

  /// Le jeton est-il expiré, ou sur le point de l'être ?
  ///
  /// La marge évite le cas pénible où un jeton valide au moment du test arrive
  /// expiré au serveur : autant le renouveler une seconde trop tôt qu'essuyer
  /// un 401 évitable.
  bool expireDans(Duration marge) {
    final echeance = expireLe;

    if (echeance == null) return false;

    return DateTime.now().toUtc().add(marge).isAfter(echeance);
  }

  /// Charge utile décodée du JWT.
  ///
  /// ATTENTION — un JWT est **signé, pas chiffré** : ce décodage ne vérifie
  /// rien du tout. Il ne sert qu'à l'affichage et à l'aiguillage. Toute
  /// décision qui protège une donnée reste prise par le serveur, qui seul
  /// vérifie la signature.
  Map<String, dynamic> get chargeUtile {
    try {
      final parties = acces.split('.');

      if (parties.length != 3) return const {};

      final decode = utf8.decode(base64Url.decode(base64Url.normalize(parties[1])));
      final json = jsonDecode(decode);

      return json is Map<String, dynamic> ? json : const {};
    } catch (_) {
      // Un jeton illisible n'est pas une raison de faire tomber l'application :
      // il sera refusé au premier appel, et l'utilisateur reconnecté.
      return const {};
    }
  }
}
