import 'package:flutter/material.dart';

import 'package:metho_services_mobile/noyau/modeles/profil.dart';

/// Chemins que les deux applications possèdent l'une comme l'autre.
class CheminsCommuns {
  const CheminsCommuns._();

  static const demarrage = '/';
  static const connexion = '/connexion';

  /// Compte valide, mais qui n'a rien à faire dans cette application-ci.
  static const mauvaisEspace = '/acces-refuse';
}

/// Ce qui distingue une application de l'autre.
///
/// ═════════════════════════════════════════════════════════════════════════
///  POURQUOI CETTE DESCRIPTION PLUTÔT QUE DEUX ROUTEURS ÉCRITS EN ENTIER
///
///  Les règles d'aiguillage — session indéterminée, session absente, compte
///  du mauvais périmètre — sont rigoureusement identiques des deux côtés. Les
///  écrire deux fois, c'est garantir qu'elles divergeront : un correctif de
///  sécurité appliqué au client et oublié chez le collecteur ne se voit pas,
///  il ne casse aucun test, et il ouvre un écran à qui ne devrait pas l'avoir.
///
///  Chaque application déclare donc seulement ce qui lui est propre — ses
///  routes, son accueil, le périmètre qu'elle accepte — et [construireLeRouteur]
///  applique les règles communes par-dessus.
/// ═════════════════════════════════════════════════════════════════════════
@immutable
class EspaceApplication {
  const EspaceApplication({
    required this.titre,
    required this.intitule,
    required this.accueil,
    required this.accepte,
    required this.accroche,
    required this.refus,
    required this.degrade,
    required this.lueur,
    required this.accent,
    this.inscription,
    this.completionGoogle,
    this.mention,
  });

  /// Nom de l'application : onglet du navigateur, liste des tâches Android.
  final String titre;

  /// Où atterrit un compte accepté, une fois connecté.
  final String accueil;

  /// Ce compte a-t-il sa place ici ?
  ///
  /// Un compte peut porter les deux périmètres — un collaborateur qui est
  /// aussi client. Il est alors accepté par les deux applications, et c'est
  /// bien : il en installe deux et choisit selon ce qu'il vient faire.
  final bool Function(Profil profil) accepte;

  /// Le nom de l'espace, en surtitre de la connexion : « Espace Client ».
  ///
  /// Un collecteur qui a ouvert la mauvaise application doit s'en apercevoir
  /// avant de saisir son mot de passe, pas après.
  final String intitule;

  /// Le grand titre de l'en-tête de connexion. Deux lignes courtes, coupées
  /// par un `\n` : la maquette les veut empilées, et laisser le retour à la
  /// ligne au hasard de la largeur donnerait un pavé sur les grands écrans.
  final String accroche;

  /// Dégradé de marque de l'espace : vert pour le client, ardoise pour le
  /// collecteur.
  final LinearGradient degrade;

  /// Teinte du halo posé sur les en-têtes, et du surtitre.
  final Color lueur;

  /// Couleur des liens et du champ actif. Se distingue du dégradé : c'est la
  /// couleur pleine, celle qui doit rester lisible sur blanc.
  final Color accent;

  /// Ce qu'on affiche à la place du bouton d'inscription quand il n'y en a
  /// pas. Sans cette phrase, l'absence du bouton passerait pour un oubli.
  final String? mention;

  /// Ce qu'on explique à un compte valide mais hors périmètre. Doit nommer
  /// l'application qu'il lui faut : « vous n'avez pas accès » sans dire où
  /// aller ne fait qu'ajouter à la confusion.
  final String refus;

  /// Route de création de compte, si l'application en propose une.
  ///
  /// Nulle côté collecteur : un agent est créé par l'administration, jamais
  /// par lui-même. Le bouton d'inscription disparaît alors de la connexion.
  final String? inscription;

  /// Route de l'écran qui achève une inscription par Google.
  ///
  /// ───────────────────────────────────────────────────────────────────────
  ///  ELLE COMMANDE AUSSI L'AFFICHAGE DU BOUTON GOOGLE
  ///
  ///  Nulle côté collecteur, et pour la même raison que [inscription] : un
  ///  agent ne s'inscrit pas. Proposer « Continuer avec Google » là-bas
  ///  laisserait espérer une porte qui n'existe pas — un agent dont le compte
  ///  n'est pas créé par l'administration ne rentrera pas davantage par
  ///  Google.
  ///
  ///  Le rattachement, lui, reste possible côté serveur : un collaborateur
  ///  dont l'adresse est un compte Google peut être relié. Simplement, il
  ///  passe par le site, pas par l'application des missions.
  /// ───────────────────────────────────────────────────────────────────────
  final String? completionGoogle;
}
