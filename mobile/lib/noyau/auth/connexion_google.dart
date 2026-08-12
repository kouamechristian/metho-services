import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:google_sign_in/google_sign_in.dart';

import 'package:metho_services_mobile/noyau/config/environnement.dart';

/// Ce que Google atteste d'une personne, tel que le serveur nous le renvoie.
///
/// Ces trois valeurs ne servent qu'à **afficher** — « c'est bien vous ? » sur
/// l'écran de complétion. Elles ne repartent jamais au serveur : lui les relit
/// du jeton signé à chaque appel, et ignore ce que le corps de la requête
/// pourrait en dire.
@immutable
class IdentiteGoogle {
  const IdentiteGoogle({
    required this.email,
    required this.prenom,
    required this.nom,
  });

  final String email;
  final String prenom;
  final String nom;

  String get nomComplet => '$prenom $nom'.trim();

  factory IdentiteGoogle.depuisJson(Map<String, dynamic> json) => IdentiteGoogle(
        email: (json['email'] as String?) ?? '',
        prenom: (json['prenom'] as String?) ?? '',
        nom: (json['nom'] as String?) ?? '',
      );
}

/// Une inscription par Google en cours d'achèvement.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI CE COUPLE VOYAGE ENSEMBLE
///
///  L'écran de complétion affiche l'identité, mais c'est le **jeton** qu'il
///  renvoie au serveur — lequel en relit l'identité et ignore ce que la
///  requête pourrait en dire. Les séparer laisserait croire que ce qui est
///  affiché est ce qui sera enregistré.
///
///  Le couple transite par `extra` de go_router et ne survit pas au
///  redémarrage de l'application. C'est voulu : une inscription abandonnée
///  n'a pas à se reprendre le lendemain sur un appareil partagé — et le jeton
///  Google ne vaut qu'une heure de toute façon.
/// ─────────────────────────────────────────────────────────────────────────
@immutable
class InscriptionGoogleEnAttente {
  const InscriptionGoogleEnAttente({
    required this.jeton,
    required this.identite,
  });

  /// Le jeton d'identité, tel que le SDK l'a rendu.
  final String jeton;

  /// Ce que Google atteste — à afficher, jamais à renvoyer comme vérité.
  final IdentiteGoogle identite;
}

/// Obtention d'un jeton d'identité Google sur l'appareil.
///
/// ═════════════════════════════════════════════════════════════════════════
///  CE QUE CETTE CLASSE FAIT, ET CE QU'ELLE NE DÉCIDE PAS
///
///  Elle ouvre le sélecteur de compte du système et rapporte un `idToken`.
///  Elle ne dit rien de ce qu'il vaut : c'est le serveur qui vérifie la
///  signature, l'émetteur, le destinataire et l'expiration. Un jeton obtenu
///  ici n'ouvre aucune session à lui seul.
///
///  Elle n'a donc **aucune** logique de session, et c'est voulu : le jour où
///  le SDK changera de nom de méthode — il l'a déjà fait —, c'est ce fichier
///  seul qu'il faudra reprendre.
/// ═════════════════════════════════════════════════════════════════════════
///
///  L'ANNULATION N'EST PAS UNE ERREUR
///
///  Fermer le sélecteur de compte est un geste ordinaire, pas un incident.
///  Le SDK le signale par une exception ; on la traduit en `null`, pour que
///  l'écran appelant n'affiche pas une alerte rouge à quelqu'un qui a
///  simplement changé d'avis.
/// ═════════════════════════════════════════════════════════════════════════
class ConnexionGoogleAppareil {
  ConnexionGoogleAppareil();

  bool _initialise = false;

  /// La connexion par Google est-elle proposable ?
  ///
  /// Deux conditions. La première est la configuration : sans identifiant
  /// client, il n'y a rien à proposer.
  ///
  /// La seconde tient à la plateforme. Sur le web, le SDK de Google refuse
  /// qu'une application déclenche l'authentification elle-même : il impose son
  /// propre bouton, rendu par lui, et `supportsAuthenticate()` rend alors
  /// faux. La version web de cette application garde donc la connexion par
  /// mot de passe — et le site Symfony, lui, propose bien Google.
  bool get estDisponible =>
      Environnement.googleEstConfigure &&
      GoogleSignIn.instance.supportsAuthenticate();

  /// Ouvre le sélecteur de compte et rend le jeton d'identité.
  ///
  /// Rend `null` si la personne a renoncé. Lève [ConnexionGoogleIndisponible]
  /// si le SDK est mal configuré — cas de développement, jamais de terrain :
  /// il vaut mieux un message explicite qu'un bouton qui ne fait rien.
  Future<String?> obtenirJeton() async {
    if (!estDisponible) {
      throw const ConnexionGoogleIndisponible(
        'La connexion avec Google n\'est pas disponible sur cet appareil.',
      );
    }

    await _initialiser();

    final GoogleSignInAccount compte;

    try {
      compte = await GoogleSignIn.instance.authenticate();
    } on GoogleSignInException catch (echec) {
      if (_estUnRenoncement(echec.code)) return null;

      throw ConnexionGoogleIndisponible(_message(echec));
    }

    final jeton = compte.authentication.idToken;

    if (jeton == null || jeton.isEmpty) {
      // Sans jeton d'identité, il n'y a rien à présenter au serveur. Le cas
      // vient toujours d'une configuration incomplète — `serverClientId`
      // absent, ou empreinte SHA-1 non déclarée dans la console Google.
      throw const ConnexionGoogleIndisponible(
        'Google n\'a pas fourni de jeton d\'identité. Vérifiez la configuration '
        'du projet Google (identifiant client et empreinte de signature).',
      );
    }

    return jeton;
  }

  /// Referme la session Google locale.
  ///
  /// Sans cela, le sélecteur de compte réenchaînerait sur le dernier compte
  /// utilisé — ce qui, sur un téléphone partagé, reconnecterait la mauvaise
  /// personne au prochain essai.
  Future<void> oublierLeCompte() async {
    if (!estDisponible) return;

    try {
      await GoogleSignIn.instance.signOut();
    } on GoogleSignInException {
      // Se déconnecter de Google est un confort, pas une obligation : nos
      // propres jetons sont déjà effacés, la session applicative est close.
    }
  }

  /// `initialize()` ne doit être appelé qu'une fois par lancement.
  Future<void> _initialiser() async {
    if (_initialise) return;

    await GoogleSignIn.instance.initialize(
      serverClientId: Environnement.identifiantClientGoogle,
    );
    _initialise = true;
  }

  /// Renoncer, être interrompu, ou ne pas obtenir d'interface : trois façons
  /// de ne pas aboutir sans que rien ne soit cassé.
  static bool _estUnRenoncement(GoogleSignInExceptionCode code) =>
      code == GoogleSignInExceptionCode.canceled ||
      code == GoogleSignInExceptionCode.interrupted ||
      code == GoogleSignInExceptionCode.uiUnavailable;

  static String _message(GoogleSignInException echec) => switch (echec.code) {
        GoogleSignInExceptionCode.clientConfigurationError ||
        GoogleSignInExceptionCode.providerConfigurationError =>
          'La connexion avec Google est mal configurée sur cette application.',
        _ => 'La connexion avec Google a échoué. Réessayez, ou utilisez votre '
            'mot de passe.',
      };
}

/// Le SDK Google n'a pas pu rendre de jeton.
///
/// Distincte d'`ErreurApi` : rien n'est parti sur le réseau, et le serveur
/// n'a rien refusé.
@immutable
class ConnexionGoogleIndisponible implements Exception {
  const ConnexionGoogleIndisponible(this.message);

  final String message;

  @override
  String toString() => message;
}

final connexionGoogleProvider = Provider<ConnexionGoogleAppareil>(
  (ref) => ConnexionGoogleAppareil(),
);
