import 'package:dio/dio.dart';

/// Un refus de l'API, traduit en quelque chose d'affichable.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI CETTE CLASSE
///
///  L'API rend toujours la même forme (voir docs/api.md) :
///
///      { "erreur": "message lisible", "details": [ { "champ", "message" } ] }
///
///  Sans traduction, chaque écran ferait son propre `response.data['erreur']`
///  avec ses propres oublis — et une `DioException` de réseau, qui n'a pas
///  cette forme du tout, afficherait « null » à l'utilisateur.
/// ─────────────────────────────────────────────────────────────────────────
class ErreurApi implements Exception {
  ErreurApi({
    required this.message,
    this.codeHttp,
    this.parChamp = const {},
    this.estReseau = false,
    this.corps = const {},
  });

  /// Message destiné à l'utilisateur. Toujours renseigné.
  final String message;

  /// Code HTTP, quand la requête est arrivée jusqu'au serveur.
  final int? codeHttp;

  /// Violations rendues champ par champ, prêtes à surligner un formulaire.
  final Map<String, String> parChamp;

  /// Vrai quand rien n'est parti : coupure, serveur injoignable, délai
  /// dépassé. À distinguer d'un refus — l'un se réessaie, l'autre non.
  final bool estReseau;

  /// Corps du refus, tel quel.
  ///
  /// [message] et [parChamp] couvrent la forme commune, celle que rend
  /// n'importe quel refus. Certains en disent davantage : `POST /api/auth/google`
  /// rend un 422 qui n'est pas un échec mais une demande — « il me manque le
  /// téléphone » —, avec l'identité à afficher et un drapeau pour la
  /// distinguer d'un vrai refus.
  ///
  /// Plutôt que d'ajouter un champ typé par cas particulier, le corps brut
  /// reste accessible et chaque appelant y lit ce qui le concerne. Les
  /// écrans, eux, continuent de ne lire que [message].
  final Map<String, dynamic> corps;

  /// Le jeton présenté n'est plus valable.
  bool get estNonAuthentifie => codeHttp == 401;

  /// Le compte est connu mais n'a pas le droit.
  ///
  /// À ne pas confondre avec [estNonAuthentifie] : se reconnecter n'y
  /// changerait rien, et proposer de le faire serait trompeur.
  bool get estInterdit => codeHttp == 403;

  /// Données refusées par les règles métier.
  bool get estInvalide => codeHttp == 422;

  /// Conflit métier — créneau déjà pris, adresse déjà inscrite.
  bool get estConflit => codeHttp == 409;

  /// La passerelle de paiement n'est pas configurée sur le serveur (503), ou
  /// l'opérateur est injoignable (502).
  ///
  /// À distinguer d'un refus de paiement : ici rien n'a été tenté, et le
  /// client peut se rabattre sur un autre opérateur ou sur les espèces.
  bool get estOperateurIndisponible => codeHttp == 502 || codeHttp == 503;

  /// Message d'indisponibilité nommant l'opérateur concerné.
  String libelleOperateurIndisponible(String operateur) =>
      '$operateur n\'est pas disponible pour le moment.';

  factory ErreurApi.depuisDio(DioException echec) {
    final reponse = echec.response;

    if (reponse == null) {
      return ErreurApi(
        message: _messageReseau(echec.type),
        estReseau: true,
      );
    }

    final corps = reponse.data;
    final donnees = corps is Map<String, dynamic> ? corps : const <String, dynamic>{};

    return ErreurApi(
      codeHttp: reponse.statusCode,
      message: _message(donnees, reponse.statusCode),
      parChamp: _violations(donnees['details']),
      corps: donnees,
    );
  }

  static String _messageReseau(DioExceptionType type) => switch (type) {
        DioExceptionType.connectionTimeout ||
        DioExceptionType.sendTimeout ||
        DioExceptionType.receiveTimeout =>
          'Le serveur met trop de temps à répondre. Vérifiez votre connexion.',
        DioExceptionType.connectionError =>
          'Serveur injoignable. Vérifiez que vous êtes sur le même réseau '
              "que le poste qui l'héberge.",
        DioExceptionType.cancel => 'Requête annulée.',
        _ => 'La connexion a échoué. Réessayez dans un instant.',
      };

  static String _message(Map<String, dynamic> donnees, int? code) {
    final annonce = donnees['erreur'] ?? donnees['message'];

    if (annonce is String && annonce.isNotEmpty) {
      return annonce;
    }

    // Repli par code : un message vide vaut mieux dit que laissé à « null ».
    return switch (code) {
      401 => 'Votre session a expiré. Reconnectez-vous.',
      403 => "Vous n'avez pas accès à cet élément.",
      404 => 'Élément introuvable.',
      409 => 'Cette opération entre en conflit avec une autre.',
      422 => 'Les données saisies ont été refusées.',
      429 => 'Trop de demandes en peu de temps. Patientez quelques minutes.',
      final int c when c >= 500 =>
        'Le serveur a rencontré une erreur. Réessayez plus tard.',
      _ => 'La demande a échoué.',
    };
  }

  /// `[{champ, message}]` → `{champ: message}`.
  ///
  /// Le premier message l'emporte quand un champ en porte plusieurs :
  /// afficher trois lignes sous un même champ n'aide personne.
  static Map<String, String> _violations(Object? details) {
    if (details is! List) return const {};

    final parChamp = <String, String>{};

    for (final detail in details) {
      if (detail is! Map) continue;

      final champ = detail['champ'];
      final message = detail['message'];

      if (champ is String && message is String) {
        parChamp.putIfAbsent(champ, () => message);
      }
    }

    return parChamp;
  }

  @override
  String toString() => 'ErreurApi(${codeHttp ?? 'réseau'}) : $message';
}
