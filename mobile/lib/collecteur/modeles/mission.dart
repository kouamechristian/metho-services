import 'package:metho_services_mobile/noyau/modeles/commande.dart';

/// Les transitions qu'un agent peut déclencher depuis le terrain.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI CETTE LISTE EST FERMÉE
///
///  Le serveur rend les transitions **réellement ouvertes** pour le dossier ;
///  cette énumération ne fait que leur donner un libellé et une icône. Une
///  transition inconnue d'ici s'affichera avec son code brut plutôt que de
///  disparaître : mieux vaut un bouton mal nommé qu'une action introuvable.
///
///  Les transitions réservées à l'agence — affecter un collecteur, encaisser,
///  annuler — n'y figurent pas. Le serveur les refuserait de toute façon ;
///  les afficher inviterait l'agent à essayer pour rien.
/// ─────────────────────────────────────────────────────────────────────────
enum ActionMission {
  demarrerCourse('demarrer_course', 'Démarrer la course',
      'Vous partez faire les achats'),
  terminerAchats('terminer_achats', 'Achats terminés',
      'Tous les postes sont achetés et saisis'),
  partirEnLivraison('partir_en_livraison', 'Partir en livraison',
      'Vous vous rendez chez le client'),
  livrer('livrer', 'Confirmer la livraison',
      'Commande remise, monnaie rendue'),

  // Côté chauffeur.
  demarrer('demarrer', 'Départ du véhicule', 'Le client prend le volant'),
  terminer('terminer', 'Retour du véhicule', 'Le véhicule est rentré');

  const ActionMission(this.code, this.libelle, this.explication);

  final String code;
  final String libelle;

  /// Ce que l'action engage. Sur un écran de terrain, une confirmation
  /// s'appuie sur cette phrase : un agent qui déclare « livré » par erreur
  /// clôt une commande que lui seul pouvait faire avancer.
  final String explication;

  static ActionMission? parCode(String code) {
    for (final action in ActionMission.values) {
      if (action.code == code) return action;
    }

    return null;
  }

  /// Libellé d'une transition, connue ou non.
  static String libelleDe(String code) => parCode(code)?.libelle ?? code;
}

/// Une mission telle que la liste de l'agent l'affiche.
///
/// Réunit les trois natures — commande, prestation, course — parce que la
/// liste des missions les mêle : un agent regarde « ce que j'ai à faire »,
/// pas « mes commandes » puis « mes courses ».
class Mission {
  const Mission({
    required this.id,
    required this.nature,
    required this.statut,
    required this.statutLibelle,
    required this.titre,
    this.sousTitre,
    this.lieu,
    this.quand,
    this.montant,
    this.telephone,
    this.client,
  });

  final int id;

  /// `marche`, `prestation` ou `location`.
  final String nature;

  final String statut;
  final String statutLibelle;

  final String titre;
  final String? sousTitre;
  final String? lieu;
  final DateTime? quand;

  /// Budget confié pour une commande, montant pour une course.
  final int? montant;

  final String? telephone;
  final String? client;

  bool get estCommande => nature == 'marche';
  bool get estCourse => nature == 'location';

  /// Une mission dont l'étape est finale n'appelle plus d'action.
  bool get estClose => switch (nature) {
        'marche' => EtapeCommande.parCode(statut).estFinale,
        'location' => statut == 'terminee' || statut == 'annulee',
        _ => statut == 'livree' || statut == 'annulee',
      };

  factory Mission.depuisCommande(Map<String, dynamic> json) {
    final client = json['client'];

    return Mission(
      id: json['id'] as int,
      nature: 'marche',
      statut: json['statut'] as String? ?? '',
      statutLibelle: json['statutLibelle'] as String? ?? '',
      titre: 'Commande n°${json['id']}',
      sousTitre: client is Map<String, dynamic> ? client['nom'] as String? : null,
      lieu: json['lieuLivraison'] as String?,
      quand: _date(json['dateCommande']),
      montant: json['budgetConfie'] as int?,
      telephone: json['telephone'] as String?,
      client: client is Map<String, dynamic> ? client['nom'] as String? : null,
    );
  }

  factory Mission.depuisPrestation(Map<String, dynamic> json) {
    final client = json['client'];

    return Mission(
      id: json['id'] as int,
      nature: 'prestation',
      statut: json['statut'] as String? ?? '',
      statutLibelle: json['statutLibelle'] as String? ?? '',
      titre: json['typeLibelle'] as String? ?? 'Prestation n°${json['id']}',
      sousTitre: client is Map<String, dynamic> ? client['nom'] as String? : null,
      lieu: json['lieu'] as String?,
      quand: _date(json['datePrevue']),
      montant: json['montant'] as int?,
      client: client is Map<String, dynamic> ? client['nom'] as String? : null,
    );
  }

  factory Mission.depuisCourse(Map<String, dynamic> json) {
    final vehicule = json['vehicule'];
    final client = json['client'];

    return Mission(
      id: json['id'] as int,
      nature: 'location',
      statut: json['statut'] as String? ?? '',
      statutLibelle: json['statutLibelle'] as String? ?? '',
      titre: vehicule is Map<String, dynamic>
          ? vehicule['designation'] as String? ?? 'Course n°${json['id']}'
          : 'Course n°${json['id']}',
      sousTitre: vehicule is Map<String, dynamic>
          ? vehicule['immatriculation'] as String?
          : null,
      quand: _date(json['dateDebut']),
      montant: json['montant'] as int?,
      telephone: client is Map<String, dynamic>
          ? client['telephone'] as String?
          : null,
      client: client is Map<String, dynamic> ? client['nom'] as String? : null,
    );
  }

  /// Extrait les trois listes de `GET /api/agent/missions`.
  static List<Mission> toutesDe(Map<String, dynamic> reponse) {
    final missions = <Mission>[
      ..._liste(reponse['commandes'], Mission.depuisCommande),
      ..._liste(reponse['prestations'], Mission.depuisPrestation),
      ..._liste(reponse['courses'], Mission.depuisCourse),
    ];

    // La plus ancienne d'abord : sur le terrain, on traite dans l'ordre
    // d'arrivée. C'est l'inverse de l'espace client, où l'on veut voir la
    // dernière demande déposée.
    missions.sort((a, b) {
      final gauche = a.quand;
      final droite = b.quand;

      if (gauche == null || droite == null) return a.id.compareTo(b.id);

      return gauche.compareTo(droite);
    });

    return missions;
  }

  static List<Mission> _liste(
    Object? brut,
    Mission Function(Map<String, dynamic>) fabrique,
  ) {
    if (brut is! List) return const [];

    return brut.whereType<Map<String, dynamic>>().map(fabrique).toList();
  }

  static DateTime? _date(Object? valeur) =>
      valeur is String ? DateTime.tryParse(valeur) : null;
}

/// Détail d'une course, pour le chauffeur.
class CourseDetail {
  const CourseDetail({
    required this.id,
    required this.statut,
    required this.statutLibelle,
    this.vehicule,
    this.immatriculation,
    this.client,
    this.telephoneClient,
    this.dateDebut,
    this.dateFin,
    this.nombreDeJours,
    this.montant,
    this.avecChauffeur = false,
    this.transitions = const [],
  });

  final int id;
  final String statut;
  final String statutLibelle;

  final String? vehicule;
  final String? immatriculation;
  final String? client;
  final String? telephoneClient;

  final DateTime? dateDebut;
  final DateTime? dateFin;
  final int? nombreDeJours;
  final int? montant;
  final bool avecChauffeur;

  /// Transitions ouvertes, telles que le serveur les a évaluées.
  final List<String> transitions;

  factory CourseDetail.depuisJson(
    Map<String, dynamic> json, {
    List<String> transitions = const [],
  }) {
    final vehicule = json['vehicule'];
    final client = json['client'];

    return CourseDetail(
      id: json['id'] as int,
      statut: json['statut'] as String? ?? '',
      statutLibelle: json['statutLibelle'] as String? ?? '',
      vehicule: vehicule is Map<String, dynamic>
          ? vehicule['designation'] as String?
          : null,
      immatriculation: vehicule is Map<String, dynamic>
          ? vehicule['immatriculation'] as String?
          : null,
      client: client is Map<String, dynamic> ? client['nom'] as String? : null,
      telephoneClient:
          client is Map<String, dynamic> ? client['telephone'] as String? : null,
      dateDebut: Mission._date(json['dateDebut']),
      dateFin: Mission._date(json['dateFin']),
      nombreDeJours: json['nombreDeJours'] as int?,
      montant: json['montant'] as int?,
      avecChauffeur: json['avecChauffeur'] as bool? ?? false,
      transitions: transitions,
    );
  }
}
