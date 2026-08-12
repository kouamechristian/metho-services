import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'package:metho_services_mobile/noyau/api/client_api.dart';
import 'package:metho_services_mobile/noyau/api/erreur_api.dart';
import 'package:metho_services_mobile/noyau/modeles/profil.dart';
import 'package:metho_services_mobile/noyau/auth/connexion_google.dart';
import 'package:metho_services_mobile/noyau/auth/jetons.dart';

/// Les appels d'authentification, et eux seuls.
///
/// Ce dépôt ne conserve rien : il traduit des appels HTTP en objets. L'état de
/// session vit dans `ControleurSession`. Séparer les deux permet de tester les
/// appels sans monter de conteneur d'état, et l'état sans réseau.
class DepotAuthentification {
  const DepotAuthentification(this._passerelle);

  final Passerelle _passerelle;

  /// `POST /api/auth/connexion` — `{ email, motDePasse }`.
  ///
  /// Le nom du champ mot de passe est imposé par le pare-feu Symfony
  /// (`password_path: motDePasse`) : le renommer côté mobile ferait échouer
  /// toutes les connexions avec un 401 dont la cause est invisible.
  Future<Jetons> connecter({
    required String email,
    required String motDePasse,
  }) async {
    final reponse = await _passerelle.poster(
      '/api/auth/connexion',
      corps: {'email': email.trim(), 'motDePasse': motDePasse},
    );

    return Jetons.depuisJson(reponse);
  }

  /// `POST /api/auth/inscription`.
  ///
  /// Rend directement un couple de jetons : l'API délivre les mêmes qu'à la
  /// connexion, pour que l'application n'ait pas à distinguer les deux chemins.
  Future<Jetons> inscrire({
    required String email,
    required String motDePasse,
    required String nom,
    required String prenom,
    required String telephone,
    required String lieuHabitation,
  }) async {
    final reponse = await _passerelle.poster(
      '/api/auth/inscription',
      corps: {
        'email': email.trim(),
        'motDePasse': motDePasse,
        'nom': nom.trim(),
        'prenom': prenom.trim(),
        'telephone': telephone.trim(),
        'lieuHabitation': lieuHabitation.trim(),
      },
    );

    return Jetons.depuisJson(reponse);
  }

  /// `POST /api/auth/google` — connexion ou inscription par compte Google.
  ///
  /// ───────────────────────────────────────────────────────────────────────
  ///  UN SEUL APPEL POUR DEUX ISSUES
  ///
  ///  L'endpoint est sans état : on lui présente le jeton d'identité obtenu
  ///  sur l'appareil, et il répond l'une de deux choses.
  ///
  ///  • Le compte existe — ou son adresse est déjà connue : jetons délivrés,
  ///    c'est fini.
  ///  • Le compte n'existe pas : un 422 portant `completerLeProfil`. Ce n'est
  ///    pas un échec, c'est la première moitié d'une inscription — Google
  ///    n'atteste ni du téléphone ni du lieu de livraison, que la fiche
  ///    client exige. On rappelle alors le **même** endpoint avec le **même**
  ///    jeton, augmenté des deux réponses.
  ///
  ///  Le jeton Google vaut une heure : très large pour remplir deux champs.
  ///  Rien n'est mémorisé entre les deux appels, ni ici ni sur le serveur, qui
  ///  relit l'identité du jeton signé à chaque fois.
  /// ───────────────────────────────────────────────────────────────────────
  Future<ResultatGoogle> presenterLeJetonGoogle({
    required String jetonGoogle,
    String? telephone,
    String? lieuHabitation,
    String? nomClient,
  }) async {
    try {
      final reponse = await _passerelle.poster(
        '/api/auth/google',
        corps: {
          'jeton': jetonGoogle,
          if (telephone != null) 'telephone': telephone.trim(),
          if (lieuHabitation != null) 'lieuHabitation': lieuHabitation.trim(),
          if (nomClient != null && nomClient.trim().isNotEmpty)
            'nomClient': nomClient.trim(),
        },
      );

      return SessionGoogleOuverte(Jetons.depuisJson(reponse));
    } on ErreurApi catch (echec) {
      // Le drapeau distingue « il me manque deux champs » d'un vrai refus.
      // Sans lui, les deux arriveraient sous la forme d'un 422 et l'écran
      // afficherait une erreur là où il faut poser une question.
      if (echec.corps['completerLeProfil'] != true) rethrow;

      final identite = echec.corps['identite'];

      return ProfilGoogleACompleter(
        IdentiteGoogle.depuisJson(
          identite is Map<String, dynamic> ? identite : const {},
        ),
      );
    }
  }

  /// `GET /api/moi` — profil, fiches et habilitations.
  Future<Profil> profil() async {
    return Profil.depuisJson(await _passerelle.obtenir('/api/moi'));
  }
}

/// Ce que l'API répond à la présentation d'un jeton Google.
sealed class ResultatGoogle {
  const ResultatGoogle();
}

/// Compte reconnu — ou créé : les jetons sont délivrés.
final class SessionGoogleOuverte extends ResultatGoogle {
  const SessionGoogleOuverte(this.jetons);

  final Jetons jetons;
}

/// Compte inconnu : il manque ce que Google ne sait pas dire.
final class ProfilGoogleACompleter extends ResultatGoogle {
  const ProfilGoogleACompleter(this.identite);

  /// Ce que Google atteste, à afficher sans le rendre modifiable.
  final IdentiteGoogle identite;
}

final depotAuthentificationProvider = Provider<DepotAuthentification>(
  (ref) => DepotAuthentification(ref.watch(passerelleProvider)),
);
