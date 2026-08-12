/// Un dossier, tous pôles confondus.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI UNE SEULE CLASSE POUR TROIS POLES
///
///  Une commande, une prestation et une réservation n'ont pas les mêmes
///  champs. Mais les écrans de **liste** — « mes dossiers », « mes missions »
///  — n'affichent que ce qu'elles ont en commun : un numéro, un pôle, un
///  statut, un montant, une date, une ligne de contexte.
///
///  Trois classes obligeraient chaque liste à faire un `switch` pour extraire
///  ces six mêmes valeurs. Les écrans de **détail**, eux, auront leurs propres
///  modèles : là, les différences comptent.
/// ─────────────────────────────────────────────────────────────────────────
class Dossier {
  const Dossier({
    required this.id,
    required this.pole,
    required this.statut,
    required this.statutLibelle,
    required this.titre,
    this.sousTitre,
    this.montant,
    this.date,
  });

  final int id;

  /// `marche`, `prestation` ou `location` — donne la couleur et l'icône.
  final String pole;

  final String statut;
  final String statutLibelle;

  /// Ce qui identifie le dossier pour l'utilisateur.
  final String titre;

  /// Contexte court : lieu, période, intervenant.
  final String? sousTitre;

  /// En francs CFA. Pour une commande Marché, c'est le **budget confié** —
  /// l'argent du client, pas le revenu de l'agence.
  final int? montant;

  final DateTime? date;

  /// Le montant est-il l'argent du client plutôt que celui de l'agence ?
  ///
  /// Vrai pour le pôle Marché, dont le budget confié transite sans jamais
  /// appartenir à l'agence. L'écran le signale pour que personne ne lise ce
  /// chiffre comme un prix à payer.
  bool get montantEstConsigne => pole == 'marche';

  factory Dossier.depuisCommande(Map<String, dynamic> json) => Dossier(
        id: json['id'] as int,
        pole: 'marche',
        statut: json['statut'] as String? ?? '',
        statutLibelle: json['statutLibelle'] as String? ?? '',
        titre: 'Commande n°${json['id']}',
        sousTitre: json['lieuLivraison'] as String?,
        montant: json['budgetConfie'] as int?,
        date: _date(json['dateCommande']),
      );

  factory Dossier.depuisPrestation(Map<String, dynamic> json) => Dossier(
        id: json['id'] as int,
        pole: 'prestation',
        statut: json['statut'] as String? ?? '',
        statutLibelle: json['statutLibelle'] as String? ?? '',
        titre: json['typeLibelle'] as String? ?? 'Prestation n°${json['id']}',
        sousTitre: json['lieu'] as String?,
        montant: json['montant'] as int?,
        date: _date(json['datePrevue']) ?? _date(json['dateCreation']),
      );

  factory Dossier.depuisReservation(Map<String, dynamic> json) {
    final vehicule = json['vehicule'];

    return Dossier(
      id: json['id'] as int,
      pole: 'location',
      statut: json['statut'] as String? ?? '',
      statutLibelle: json['statutLibelle'] as String? ?? '',
      titre: vehicule is Map<String, dynamic>
          ? vehicule['designation'] as String? ?? 'Location n°${json['id']}'
          : 'Location n°${json['id']}',
      sousTitre: '${json['nombreDeJours'] ?? '?'} jour(s)',
      montant: json['montant'] as int?,
      date: _date(json['dateDebut']),
    );
  }

  /// Extrait les trois listes d'une réponse `{commandes, prestations, ...}`.
  ///
  /// La clé des réservations diffère selon l'espace : `reservations` côté
  /// client, `courses` côté agent — le chauffeur ne « réserve » pas, il
  /// conduit. Les deux sont acceptées ici pour que les deux écrans partagent
  /// ce code.
  static List<Dossier> toutesDe(Map<String, dynamic> reponse) {
    final dossiers = <Dossier>[
      ..._liste(reponse['commandes'], Dossier.depuisCommande),
      ..._liste(reponse['prestations'], Dossier.depuisPrestation),
      ..._liste(
        reponse['reservations'] ?? reponse['courses'],
        Dossier.depuisReservation,
      ),
    ];

    // Le plus récent d'abord : c'est celui sur lequel on agit.
    dossiers.sort((a, b) {
      final gauche = a.date;
      final droite = b.date;

      if (gauche == null || droite == null) return b.id.compareTo(a.id);

      return droite.compareTo(gauche);
    });

    return dossiers;
  }

  static List<Dossier> _liste(
    Object? brut,
    Dossier Function(Map<String, dynamic>) fabrique,
  ) {
    if (brut is! List) return const [];

    return brut.whereType<Map<String, dynamic>>().map(fabrique).toList();
  }

  static DateTime? _date(Object? valeur) =>
      valeur is String ? DateTime.tryParse(valeur) : null;
}
