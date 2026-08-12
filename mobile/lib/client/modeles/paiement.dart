import 'package:flutter/material.dart';

import 'package:metho_services_mobile/noyau/theme/couleurs.dart';

/// Les trois opérateurs de monnaie électronique ivoiriens.
///
/// Les codes sont ceux de l'API (`wave`, `orange_money`, `mtn_momo`) : les
/// réécrire ici ferait diverger l'application du serveur au premier ajout.
enum MoyenPaiement {
  wave('wave', 'Wave', Color(0xFF1DC8FF)),
  orangeMoney('orange_money', 'Orange Money', Color(0xFFFF7900)),
  mtnMomo('mtn_momo', 'MTN MoMo', Color(0xFFFFCC00)),
  especes('especes', 'Espèces', Couleurs.tertiary);

  const MoyenPaiement(this.code, this.libelle, this.couleur);

  final String code;
  final String libelle;

  /// Couleur de la marque de l'opérateur — le seul endroit de l'application
  /// où l'on sort de la palette Metho Services. Un client reconnaît son
  /// opérateur à sa couleur avant d'en lire le nom.
  final Color couleur;

  /// Les moyens qu'un client peut déclencher depuis l'application.
  ///
  /// Les espèces en sont exclues : elles se remettent en main propre au
  /// collecteur, et c'est l'agence qui les enregistre.
  static const List<MoyenPaiement> mobiles = [wave, orangeMoney, mtnMomo];

  static MoyenPaiement? parCode(String? code) {
    for (final moyen in MoyenPaiement.values) {
      if (moyen.code == code) return moyen;
    }

    return null;
  }
}

/// Où en est un règlement.
enum StatutPaiement {
  enAttente('en_attente'),
  confirme('confirme'),
  echoue('echoue');

  const StatutPaiement(this.code);

  final String code;

  static StatutPaiement? parCode(String? code) {
    for (final statut in StatutPaiement.values) {
      if (statut.code == code) return statut;
    }

    return null;
  }
}

/// Un règlement, tel que le client peut le voir.
///
/// La référence interne qui relie la notification de l'opérateur au règlement
/// n'est pas exposée par l'API : la connaître permettrait d'en forger une.
class Paiement {
  const Paiement({
    required this.id,
    required this.montant,
    this.moyen,
    this.moyenLibelle,
    this.type,
    this.typeLibelle,
    this.statut,
    this.statutLibelle,
    this.reference,
    this.date,
    this.dateResolution,
    this.motifEchec,
    this.urlPaiement,
  });

  final int id;
  final int montant;

  final String? moyen;
  final String? moyenLibelle;
  final String? type;
  final String? typeLibelle;

  final String? statut;
  final String? statutLibelle;

  /// Référence de la transaction chez l'opérateur, à citer en cas de litige.
  final String? reference;

  final DateTime? date;
  final DateTime? dateResolution;
  final String? motifEchec;

  /// Page de l'opérateur où l'utilisateur confirme le paiement.
  ///
  /// Rendue **seulement à l'initiation**. La relire plus tard n'aurait pas de
  /// sens : une session de paiement expire.
  final String? urlPaiement;

  StatutPaiement? get etat => StatutPaiement.parCode(statut);

  bool get estConfirme => etat == StatutPaiement.confirme;
  bool get estEnAttente => etat == StatutPaiement.enAttente;
  bool get aEchoue => etat == StatutPaiement.echoue;

  /// L'issue est-elle connue ? Tant que non, il faut continuer à interroger.
  bool get estResolu => estConfirme || aEchoue;

  MoyenPaiement? get operateur => MoyenPaiement.parCode(moyen);

  factory Paiement.depuisJson(Map<String, dynamic> json) => Paiement(
        id: json['id'] as int,
        montant: json['montant'] as int? ?? 0,
        moyen: json['moyen'] as String?,
        moyenLibelle: json['moyenLibelle'] as String?,
        type: json['type'] as String?,
        typeLibelle: json['typeLibelle'] as String?,
        statut: json['statut'] as String?,
        statutLibelle: json['statutLibelle'] as String?,
        reference: json['reference'] as String?,
        date: _date(json['date']),
        dateResolution: _date(json['dateResolution']),
        motifEchec: json['motifEchec'] as String?,
        urlPaiement: json['urlPaiement'] as String?,
      );

  static List<Paiement> listeDepuis(Object? brut) => brut is List
      ? brut.whereType<Map<String, dynamic>>().map(Paiement.depuisJson).toList()
      : const [];

  static DateTime? _date(Object? valeur) =>
      valeur is String ? DateTime.tryParse(valeur) : null;
}

/// Situation de règlement d'un dossier.
class BilanReglement {
  const BilanReglement({
    this.totalDu = 0,
    this.totalPaye = 0,
    this.totalEnAttente = 0,
    this.soldeRestant = 0,
    this.partConsignee = 0,
    this.estSolde = false,
    this.tauxDeReglement = 0,
  });

  /// Ce que la caisse attend, budget confié et caution compris.
  final int totalDu;

  /// Ce qui a été **confirmé**. Un règlement annoncé mais non confirmé par
  /// l'opérateur ne réduit aucun solde.
  final int totalPaye;

  /// Annoncé, pas encore confirmé.
  final int totalEnAttente;

  final int soldeRestant;

  /// Part du dû qui n'appartient pas à l'agence : budget confié, caution.
  final int partConsignee;

  final bool estSolde;
  final int tauxDeReglement;

  bool get aDesReglementsEnAttente => totalEnAttente > 0;

  factory BilanReglement.depuisJson(Map<String, dynamic> json) => BilanReglement(
        totalDu: json['totalDu'] as int? ?? 0,
        totalPaye: json['totalPaye'] as int? ?? 0,
        totalEnAttente: json['totalEnAttente'] as int? ?? 0,
        soldeRestant: json['soldeRestant'] as int? ?? 0,
        partConsignee: json['partConsignee'] as int? ?? 0,
        estSolde: json['estSolde'] as bool? ?? false,
        tauxDeReglement: json['tauxDeReglement'] as int? ?? 0,
      );
}

/// Règlements et solde d'un dossier, tels que les rend
/// `GET /api/paiements/dossier/{pole}/{id}`.
class SituationReglement {
  const SituationReglement({required this.bilan, required this.reglements});

  final BilanReglement bilan;
  final List<Paiement> reglements;

  factory SituationReglement.depuisJson(Map<String, dynamic> json) =>
      SituationReglement(
        bilan: json['bilan'] is Map<String, dynamic>
            ? BilanReglement.depuisJson(json['bilan'] as Map<String, dynamic>)
            : const BilanReglement(),
        reglements: Paiement.listeDepuis(json['reglements']),
      );
}
