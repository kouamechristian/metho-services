/// Ce que rend `GET /api/moi` : qui est connecté, et ce qu'il peut voir.
///
/// C'est le premier appel après connexion. Il dit à l'application quels écrans
/// ouvrir, au lieu de la laisser les essayer pour se voir refuser.
class Profil {
  const Profil({
    required this.utilisateur,
    this.client,
    this.agent,
    this.permissions = const [],
    this.scopes = const [],
  });

  final Utilisateur utilisateur;

  /// Fiche client, si le compte en a une. Elle porte les dossiers.
  final FicheClient? client;

  /// Fiche agent, si le compte en a une. Elle porte les missions.
  final FicheAgent? agent;

  /// Habilitations accordées, telles que le serveur les a évaluées.
  ///
  /// Elles servent à **masquer** ce qui serait refusé, pas à autoriser : le
  /// serveur revérifie à chaque appel. Une application modifiée qui les
  /// ignorerait n'obtiendrait rien de plus.
  final List<String> permissions;

  /// Périmètre du jeton présenté (`client`, `agent`).
  final List<String> scopes;

  bool get estClient => scopes.contains('client');
  bool get estAgent => scopes.contains('agent');

  bool peut(String permission) => permissions.contains(permission);

  factory Profil.depuisJson(Map<String, dynamic> json) => Profil(
        utilisateur:
            Utilisateur.depuisJson(json['utilisateur'] as Map<String, dynamic>),
        client: json['client'] is Map<String, dynamic>
            ? FicheClient.depuisJson(json['client'] as Map<String, dynamic>)
            : null,
        agent: json['agent'] is Map<String, dynamic>
            ? FicheAgent.depuisJson(json['agent'] as Map<String, dynamic>)
            : null,
        permissions: _chaines(json['permissions']),
        scopes: _chaines(json['scopes']),
      );

  static List<String> _chaines(Object? valeur) =>
      valeur is List ? valeur.whereType<String>().toList() : const [];
}

class Utilisateur {
  const Utilisateur({
    required this.id,
    required this.email,
    required this.nomComplet,
    this.nom,
    this.prenom,
    this.telephone,
    this.roles = const [],
  });

  final int id;
  final String email;
  final String nomComplet;
  final String? nom;
  final String? prenom;
  final String? telephone;
  final List<String> roles;

  /// Initiales, pour l'avatar. Deux lettres au plus — au-delà, ça ne tient
  /// plus dans le cercle.
  String get initiales {
    final mots = nomComplet.trim().split(RegExp(r'\s+')).where((m) => m.isNotEmpty);

    if (mots.isEmpty) return '?';

    return mots.take(2).map((m) => m[0].toUpperCase()).join();
  }

  factory Utilisateur.depuisJson(Map<String, dynamic> json) => Utilisateur(
        id: json['id'] as int,
        email: json['email'] as String? ?? '',
        nomComplet: json['nomComplet'] as String? ?? '',
        nom: json['nom'] as String?,
        prenom: json['prenom'] as String?,
        telephone: json['telephone'] as String?,
        roles: json['roles'] is List
            ? (json['roles'] as List).whereType<String>().toList()
            : const [],
      );
}

class FicheClient {
  const FicheClient({
    required this.id,
    required this.nom,
    this.email,
    this.telephone,
    this.lieuHabitation,
  });

  final int id;
  final String nom;
  final String? email;
  final String? telephone;
  final String? lieuHabitation;

  factory FicheClient.depuisJson(Map<String, dynamic> json) => FicheClient(
        id: json['id'] as int,
        nom: json['nom'] as String? ?? '',
        email: json['email'] as String?,
        telephone: json['telephone'] as String?,
        lieuHabitation: json['lieuHabitation'] as String?,
      );
}

class FicheAgent {
  const FicheAgent({required this.id, required this.nomComplet, this.type});

  final int id;
  final String nomComplet;

  /// `collecteur`, `chauffeur`, … — détermine les missions affichées.
  final String? type;

  factory FicheAgent.depuisJson(Map<String, dynamic> json) => FicheAgent(
        id: json['id'] as int,
        nomComplet: json['nomComplet'] as String? ?? '',
        type: json['type'] as String?,
      );
}
