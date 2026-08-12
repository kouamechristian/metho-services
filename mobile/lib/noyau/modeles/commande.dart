/// Le cycle de vie d'une commande Marché.
///
/// Les codes sont ceux de `App\Enum\StatutCommandeMarche`. L'ordre de
/// déclaration **est** l'ordre d'avancement : c'est lui qui permet de dessiner
/// la frise de suivi sans que le serveur ait à la décrire.
enum EtapeCommande {
  nouvelle('nouvelle', 'Nouvelle', 'Commande reçue, en attente de règlement'),
  payee('payee', 'Payée', 'Règlement confirmé'),
  affectee('affectee', 'Agent affecté', 'Un collecteur prend la commande'),
  enCourse('en_course', 'En course', 'Le collecteur fait vos achats'),
  achatsTermines('achats_termines', 'Achats terminés', 'Les achats sont faits'),
  enLivraison('en_livraison', 'En livraison', 'Le collecteur est en route'),
  livree('livree', 'Livrée', 'Commande remise, comptes rendus'),
  annulee('annulee', 'Annulée', 'Commande annulée');

  const EtapeCommande(this.code, this.libelle, this.explication);

  final String code;
  final String libelle;

  /// Ce que l'étape veut dire pour le client. « Affectée » ne dit rien à qui
  /// n'a pas le vocabulaire de l'agence.
  final String explication;

  /// La suite normale, dans l'ordre. L'annulation en est exclue : elle peut
  /// survenir à tout moment et n'a pas sa place sur une frise.
  static const List<EtapeCommande> parcours = [
    nouvelle,
    payee,
    affectee,
    enCourse,
    achatsTermines,
    enLivraison,
    livree,
  ];

  bool get estFinale => this == livree || this == annulee;

  /// Rang dans le parcours, ou -1 pour une annulation.
  int get rang => parcours.indexOf(this);

  /// Cette étape est-elle derrière nous ?
  bool estAtteinteDepuis(EtapeCommande courante) {
    if (courante == annulee) return false;

    return rang >= 0 && rang <= courante.rang;
  }

  static EtapeCommande parCode(String? code) {
    for (final etape in EtapeCommande.values) {
      if (etape.code == code) return etape;
    }

    return nouvelle;
  }
}

/// Une commande Marché, dans le détail.
///
/// Distincte de `Dossier`, qui n'en garde que ce qu'une liste affiche. Ici on
/// a le compte des dépenses, la monnaie à rendre, le collecteur affecté — tout
/// ce que l'écran de suivi montre.
class CommandeDetail {
  const CommandeDetail({
    required this.id,
    required this.etape,
    required this.statutLibelle,
    required this.listeCourses,
    required this.budgetConfie,
    required this.fraisService,
    this.lieuLivraison,
    this.telephone,
    this.dateCommande,
    this.dateLivraison,
    this.collecteur,
    this.finances,
    this.depenses = const [],
  });

  final int id;
  final EtapeCommande etape;
  final String statutLibelle;

  final String listeCourses;

  /// L'argent du client, confié pour les achats. **Jamais un revenu.**
  final int budgetConfie;

  /// Ce que facture l'agence — le travail du collecteur.
  final int fraisService;

  final String? lieuLivraison;
  final String? telephone;
  final DateTime? dateCommande;
  final DateTime? dateLivraison;

  /// Nom du collecteur, une fois affecté.
  final String? collecteur;

  final FinancesCommande? finances;
  final List<DepenseCommande> depenses;

  bool get estAnnulee => etape == EtapeCommande.annulee;

  /// Le règlement est-il encore attendu ?
  ///
  /// Une commande annulée ne se règle plus, et une commande déjà avancée a
  /// été réglée pour l'être.
  bool get attendUnReglement =>
      etape == EtapeCommande.nouvelle && !estAnnulee;

  factory CommandeDetail.depuisJson(Map<String, dynamic> json) {
    final collecteur = json['collecteur'];
    final finances = json['finances'];

    return CommandeDetail(
      id: json['id'] as int,
      etape: EtapeCommande.parCode(json['statut'] as String?),
      statutLibelle: json['statutLibelle'] as String? ?? '',
      listeCourses: json['listeCourses'] as String? ?? '',
      budgetConfie: json['budgetConfie'] as int? ?? 0,
      fraisService: json['fraisService'] as int? ?? 0,
      lieuLivraison: json['lieuLivraison'] as String?,
      telephone: json['telephone'] as String?,
      dateCommande: _date(json['dateCommande']),
      dateLivraison: _date(json['dateLivraison']),
      collecteur: collecteur is Map<String, dynamic>
          ? collecteur['nomComplet'] as String?
          : null,
      finances: finances is Map<String, dynamic>
          ? FinancesCommande.depuisJson(finances)
          : null,
      depenses: json['depenses'] is List
          ? (json['depenses'] as List)
              .whereType<Map<String, dynamic>>()
              .map(DepenseCommande.depuisJson)
              .toList()
          : const [],
    );
  }

  static DateTime? _date(Object? valeur) =>
      valeur is String ? DateTime.tryParse(valeur) : null;
}

/// Le compte de l'argent, recalculé par le serveur à chaque affichage.
///
/// Aucune clé n'additionne le budget confié et les frais de service : ce sont
/// deux natures d'argent, et les mélanger serait la faute que tout le reste du
/// projet s'emploie à éviter.
class FinancesCommande {
  const FinancesCommande({
    this.budgetConfie = 0,
    this.totalDepenses = 0,
    this.monnaieARendre = 0,
    this.depassement = 0,
    this.fraisService = 0,
    this.coutTotalPourClient = 0,
  });

  final int budgetConfie;
  final int totalDepenses;

  /// Ce qui revient au client sur son budget.
  final int monnaieARendre;

  /// Ce que le collecteur a avancé au-delà du budget, et qui lui est dû.
  final int depassement;

  final int fraisService;

  /// Dépenses justifiées + frais de service. Ce que la course aura coûté.
  final int coutTotalPourClient;

  bool get budgetDepasse => depassement > 0;

  factory FinancesCommande.depuisJson(Map<String, dynamic> json) =>
      FinancesCommande(
        budgetConfie: json['budgetConfie'] as int? ?? 0,
        totalDepenses: json['totalDepenses'] as int? ?? 0,
        monnaieARendre: json['monnaieARendre'] as int? ?? 0,
        depassement: json['depassement'] as int? ?? 0,
        fraisService: json['fraisService'] as int? ?? 0,
        coutTotalPourClient: json['coutTotalPourClient'] as int? ?? 0,
      );
}

class DepenseCommande {
  const DepenseCommande({
    required this.id,
    required this.libelle,
    required this.montant,
    this.justificatif = false,
  });

  final int id;
  final String libelle;
  final int montant;

  /// Un reçu a-t-il été photographié ? C'est ce qui distingue une dépense
  /// justifiée d'une dépense annoncée.
  final bool justificatif;

  factory DepenseCommande.depuisJson(Map<String, dynamic> json) =>
      DepenseCommande(
        id: json['id'] as int,
        libelle: json['libelle'] as String? ?? '',
        montant: json['montant'] as int? ?? 0,
        justificatif: json['justificatif'] as bool? ?? false,
      );
}
